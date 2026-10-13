<?php

declare(strict_types=1);

use OCA\NdDownloaderQbit\AppInfo\Application;
use OCA\NdDownloaderQbit\Service\TaskOwnershipService;
use OCP\IUserManager;

// Run only inside the disposable integration stack. No credentials leave this process.
if (PHP_SAPI !== 'cli' || !is_file('/var/www/html/lib/base.php')) {
    throw new RuntimeException('Run inside the integration Nextcloud container');
}
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, '[FAIL] ' . $error->getMessage() . "\n");
    exit(1);
});
$app = new Application();
$records = $app->getContainer()->get(TaskOwnershipService::class);
$adminTasks = $records->getUserTasks(getenv('SMOKE_USER_ID') ?: 'integration-admin');
if ($adminTasks === []) {
    throw new RuntimeException('Run the downloader smoke first to create an owned task');
}
$foreignId = $adminTasks[0]['task_id'];
$manager = \OC::$server->get(IUserManager::class);
$uid = 'nd-http-smoke-' . bin2hex(random_bytes(6));
$password = bin2hex(random_bytes(24));
$user = $manager->createUser($uid, $password);
if ($user === false) {
    throw new RuntimeException('Unable to create the temporary non-admin user');
}
$http = curl_init();
curl_setopt_array($http, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '',
    CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30]);
$request = static function (string $method, string $path, ?array $data = null, string $token = '') use ($http): array {
    $headers = ['Origin: http://localhost',
        str_contains($path, '/api/') ? 'Accept: application/json' : 'Accept: text/html'];
    if ($token !== '') {
        $headers[] = 'requesttoken: ' . $token;
    }
    curl_setopt($http, CURLOPT_POSTFIELDS, null);
    if ($data !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        curl_setopt($http, CURLOPT_POSTFIELDS, http_build_query($data));
    }
    curl_setopt_array($http, [CURLOPT_URL => 'http://localhost' . $path,
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]);
    $body = curl_exec($http);
    if ($body === false) {
        throw new RuntimeException('HTTP smoke request failed');
    }
    return [(int)curl_getinfo($http, CURLINFO_HTTP_CODE), $body,
        parse_url((string)curl_getinfo($http, CURLINFO_REDIRECT_URL), PHP_URL_PATH)];
};
$tokenFromHtml = static function (string $html): string {
    if (!preg_match('/data-requesttoken="([^"]+)"/', $html, $match)) {
        throw new RuntimeException('Page did not include a CSRF token');
    }
    return html_entity_decode($match[1], ENT_QUOTES);
};
$expectStatus = static function (array $response, int $expected, string $label): void {
    if ($response[0] !== $expected) {
        throw new RuntimeException($label . ' returned HTTP ' . $response[0] . ', expected ' . $expected
            . ($response[2] ? '; redirect to ' . $response[2] : ''));
    }
};
try {
    $login = $request('GET', '/login');
    $expectStatus($login, 200, 'Login form');
    $response = $request('POST', '/login', ['user' => $uid, 'password' => $password,
        'requesttoken' => $tokenFromHtml($login[1])]);
    if (!in_array($response[0], [302, 303], true)) {
        throw new RuntimeException('Temporary user login failed');
    }
    $page = $request('GET', '/apps/nddownloader_qbit_qbit/');
    $expectStatus($page, 200, 'Downloads page');
    $token = $tokenFromHtml($page[1]);
    $settings = $request('GET', '/apps/nddownloader_qbit_qbit/api/settings', null, $token);
    $expectStatus($settings, 200, 'Non-admin settings');
    $data = json_decode($settings[1], true, 512, JSON_THROW_ON_ERROR);
    if (($data['isAdmin'] ?? true) !== false || count($data['downloaders'] ?? []) !== 2) {
        throw new RuntimeException('Non-admin settings contract failed');
    }
    foreach ($data['downloaders'] as $backend) {
        foreach (['endpoint', 'username', 'password', 'secret', 'localDir', 'downloadDir'] as $field) {
            if (array_key_exists($field, $backend)) {
                throw new RuntimeException('Non-admin HTTP response exposed ' . $field);
            }
        }
    }
    $listing = $request('GET', '/apps/nddownloader_qbit_qbit/api/tasks', null, $token);
    $expectStatus($listing, 200, 'Non-admin task list');
    if ((json_decode($listing[1], true, 512, JSON_THROW_ON_ERROR)['tasks'] ?? null) !== []) {
        throw new RuntimeException('New user can see other users task records');
    }
    $base = '/apps/nddownloader_qbit_qbit/api/tasks/' . $foreignId;
    $expectStatus($request('GET', $base, null, $token), 404, 'Cross-user lookup');
    foreach (['pause', 'resume', 'sync', 'delete'] as $action) {
        $expectStatus($request('POST', $base . '/' . $action, [], $token), 404, 'Cross-user ' . $action);
    }
    $expectStatus($request('POST', '/apps/nddownloader_qbit_qbit/api/settings',
        ['domainDenylist' => 'non-admin-change.invalid'], $token), 403, 'Non-admin settings save');
    $expectStatus($request('POST', '/apps/nddownloader_qbit_qbit/api/settings/test',
        ['downloader' => 'aria2'], $token), 403, 'Non-admin connection test');
    fwrite(STDOUT, "[PASS] Real non-admin HTTP session: redacted settings, isolated list, cross-user actions rejected, administrator settings protected.\n");
} finally {
    $user->delete();
    fwrite(STDOUT, "Temporary HTTP test user removed.\n");
}
