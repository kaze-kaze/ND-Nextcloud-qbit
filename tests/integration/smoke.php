<?php

declare(strict_types=1);

use OCA\NdDownloaderQbit\Downloader\DownloaderInterface;
use OCA\NdDownloaderQbit\BackgroundJob\ImportTaskJob;
use OCA\NdDownloaderQbit\Service\DownloaderConfig;
use OCA\NdDownloaderQbit\Service\DownloaderRegistry;
use OCA\NdDownloaderQbit\Service\TaskException;
use OCA\NdDownloaderQbit\Service\TaskOwnershipService;
use OCA\NdDownloaderQbit\Service\TaskService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClientService;

const NC_ROOT = '/var/www/html';
const FIXTURE_URL = 'http://nextcloud/robots.txt';

function failSmoke(string $message): never {
	fwrite(STDERR, "[FAIL] {$message}\n");
	exit(1);
}

function checkSmoke(bool $condition, string $message): void {
	if (!$condition) {
		failSmoke($message);
	}
}

function bencode(mixed $value): string {
	if (is_int($value)) {
		return 'i' . $value . 'e';
	}
	if (is_string($value)) {
		return strlen($value) . ':' . $value;
	}
	if (!is_array($value)) {
		failSmoke('Unsupported value in generated torrent');
	}
	if (array_is_list($value)) {
		return 'l' . implode('', array_map('bencode', $value)) . 'e';
	}
	ksort($value, SORT_STRING);
	$result = 'd';
	foreach ($value as $key => $item) {
		$result .= bencode((string)$key) . bencode($item);
	}
	return $result . 'e';
}

function waitForTask(TaskService $tasks, string $userId, string $id, callable $ready, string $label): array {
	$deadline = time() + 120;
	do {
		$task = $tasks->get($userId, $id);
		if (in_array($task['status'], ['error', 'offline', 'missing'], true)) {
			failSmoke($label . ' entered status ' . $task['status'] . ': ' . ($task['error'] ?? ''));
		}
		if ($ready($task)) {
			return $task;
		}
		usleep(500000);
	} while (time() < $deadline);
	failSmoke($label . ' did not finish within 120 seconds');
}

function checkImported(TaskService $tasks, TaskOwnershipService $records, IRootFolder $root, string $uid, string $id,
	string $folder, string $name, string $expected, string $sourcePath): array {
	$task = $tasks->get($uid, $id);
	checkSmoke($task['importState'] === 'imported', 'Task import state is ' . ($task['importState'] ?? 'missing')
		. ' (status ' . ($task['status'] ?? 'missing') . ', error ' . ($task['importError'] ?? 'none') . ')');
	checkSmoke($task['destination'] === $folder . '/' . $name, 'Task destination does not match the requested folder');
	checkSmoke($records->getTask($id) !== null, 'Task ownership record is missing');
	checkSmoke(is_file($sourcePath), 'Downloader source file was not retained');
	$file = $root->getUserFolder($uid)->get($folder . '/' . $name);
	checkSmoke($file instanceof File, 'Imported file is missing from Nextcloud VFS');
	$stream = $file->fopen('r');
	checkSmoke(is_resource($stream), 'Unable to open imported VFS file');
	try {
		$actual = stream_get_contents($stream);
	} finally {
		if (is_resource($stream)) {
			fclose($stream);
		}
	}
	checkSmoke($actual === $expected, 'Imported VFS bytes do not match the HTTP fixture');
	return $task;
}

checkSmoke(PHP_SAPI === 'cli' && is_file(NC_ROOT . '/lib/base.php'), 'Run this script inside the Nextcloud container');
$uid = getenv('SMOKE_USER_ID') ?: 'integration-admin';
$ariaSecret = getenv('ARIA2_RPC_SECRET') ?: '';
$qbtUser = getenv('QBT_USERNAME') ?: 'admin';
$qbtPassword = getenv('QBT_PASSWORD') ?: '';
checkSmoke($ariaSecret !== '' && $qbtPassword !== '', 'Downloader credentials were not passed to the smoke process');

define('OC_CONSOLE', true);
require_once NC_ROOT . '/lib/base.php';

set_exception_handler(static function (Throwable $error) use ($ariaSecret, $qbtPassword): never {
	$details = [];
	for ($current = $error; $current !== null; $current = $current->getPrevious()) {
		$message = str_replace([$ariaSecret, $qbtPassword], '[redacted]', $current->getMessage());
		$details[] = get_class($current) . ': ' . $message;
	}
	fwrite(STDERR, '[FAIL] ' . implode(' <- ', $details) . "\n");
	exit(1);
});
$application = new \OCA\NdDownloaderQbit\AppInfo\Application();
$app = $application->getContainer();
$config = $app->get(DownloaderConfig::class);
$config->save([
	'aria2' => [
		'enabled' => true,
		'endpoint' => 'http://aria2:6800/jsonrpc',
		'secret' => $ariaSecret,
		'downloadDir' => '/downloads/aria2',
		'localDir' => '/downloads/aria2',
	],
	'qbittorrent' => [
		'enabled' => true,
		'endpoint' => 'http://qbittorrent:8080',
		'clearSecret' => true,
		'username' => $qbtUser,
		'password' => $qbtPassword,
		'downloadDir' => '/downloads/qbittorrent',
		'localDir' => '/downloads/qbittorrent',
	],
], 'aria2', [
	'domainAllowlist' => '',
	'domainDenylist' => '',
	'allowPrivateNetwork' => true,
	'maxActiveTasksPerUser' => 5,
]);

foreach (['aria2', 'qbittorrent'] as $id) {
	$backend = $config->getBackend($id);
	checkSmoke($backend['enabled'] && $backend['configured'], $id . ' settings are not enabled and configured');
	checkSmoke($backend['downloadDir'] === '/downloads/' . ($id === 'aria2' ? 'aria2' : 'qbittorrent'), $id . ' download directory is incorrect');
	$client = $app->get(DownloaderRegistry::class)->get($id);
	checkSmoke($client instanceof DownloaderInterface, $id . ' client was not resolved');
	checkSmoke(($client->testConnection()['success'] ?? false) === true, $id . ' connection test failed');
}
$publicSettings = $config->getSettings(false);
$publicSettingsJson = json_encode($publicSettings, JSON_THROW_ON_ERROR);
foreach ($publicSettings['downloaders'] as $backend) {
	foreach (['endpoint', 'downloadDir', 'localDir', 'username', 'hasSecret', 'hasPassword'] as $adminField) {
		checkSmoke(!array_key_exists($adminField, $backend), 'Non-admin settings expose administrator field ' . $adminField);
	}
}
checkSmoke(!str_contains($publicSettingsJson, $ariaSecret) && !str_contains($publicSettingsJson, $qbtPassword),
	'Non-admin settings expose downloader credentials');

// The fixture lives on the stack's private network; allow it for this test request only.
$response = \OC::$server->get(IClientService::class)->newClient()->get(FIXTURE_URL, [
	'timeout' => 15, 'connect_timeout' => 5, 'allow_redirects' => false,
	'nextcloud' => ['allow_local_address' => true],
]);
checkSmoke($response->getStatusCode() === 200, 'Nextcloud robots.txt fixture did not return HTTP 200');
$body = $response->getBody();
$payload = is_resource($body) ? stream_get_contents($body) : (string)$body;
checkSmoke(is_string($payload) && strlen($payload) === 26, 'Nextcloud robots.txt fixture must contain 26 bytes');

$tasks = $app->get(TaskService::class);
$records = $app->get(TaskOwnershipService::class);
$root = \OC::$server->get(IRootFolder::class);
$jobList = \OC::$server->get(IJobList::class);
$runImportJob = static function (string $id) use ($tasks, $jobList): void {
	$job = new ImportTaskJob(\OC::$server->get(ITimeFactory::class), $tasks);
	$job->setArgument(['taskId' => $id]);
	$job->start($jobList);
};
$waitForImport = static function (string $id) use ($tasks, $uid): void {
	$deadline = time() + 30;
	do {
		$task = $tasks->get($uid, $id);
		if (($task['importState'] ?? '') === 'imported') {
			return;
		}
		if (($task['importState'] ?? '') === 'failed') {
			failSmoke('Background import failed: ' . ($task['importError'] ?? 'unknown error'));
		}
		usleep(250000);
	} while (time() < $deadline);
	failSmoke('Background import job did not finish within 30 seconds');
};
$suffix = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
$taskRoot = 'ND-Smoke-' . $suffix;
$userHash = substr(hash('sha256', $uid), 0, 20);

$ariaFolder = $taskRoot . '/aria2';
$aria = $tasks->create($uid, ['kind' => 'url', 'url' => FIXTURE_URL, 'filename' => 'aria2-http.txt'], 'aria2', $ariaFolder);
waitForTask($tasks, $uid, $aria['id'], static fn (array $task): bool => $task['downloadComplete'], 'aria2 HTTP download');
$runImportJob($aria['id']);
$waitForImport($aria['id']);
$ariaSource = '/downloads/aria2/nddownloader_qbit/' . $userHash . '/' . $aria['id'] . '/aria2-http.txt';
checkImported($tasks, $records, $root, $uid, $aria['id'], $ariaFolder, 'aria2-http.txt', $payload, $ariaSource);

try {
	$tasks->get('smoke-other-user-' . bin2hex(random_bytes(4)), $aria['id']);
	failSmoke('A different user could read another user\'s task');
} catch (TaskException $error) {
	checkSmoke($error->httpStatus === 404, 'Cross-user task access did not return not found');
}

$torrentName = 'qbit-webseed-' . $suffix . '.txt';
$torrentBytes = bencode([
	'info' => [
		'length' => strlen($payload),
		'name' => $torrentName,
		'piece length' => 16384,
		'pieces' => sha1($payload, true),
	],
	'url-list' => [FIXTURE_URL],
]);
$qbtFolder = $taskRoot . '/qbittorrent';
$qbt = $tasks->create($uid, [
	'kind' => 'torrent', 'torrent' => base64_encode($torrentBytes), 'filename' => 'qbit-webseed.torrent',
], 'qbittorrent', $qbtFolder);
$qbtDone = waitForTask($tasks, $uid, $qbt['id'],
	static fn (array $task): bool => $task['downloadComplete'] && $task['seeding'], 'qBittorrent webseed download and seeding');
checkSmoke($qbtDone['bytesDone'] === 26, 'qBittorrent webseed download was not exactly 26 bytes');
$runImportJob($qbt['id']);
$waitForImport($qbt['id']);
$qbtSource = '/downloads/qbittorrent/nddownloader_qbit/' . $userHash . '/' . $qbt['id'] . '/' . $torrentName;
$qbtImported = checkImported($tasks, $records, $root, $uid, $qbt['id'], $qbtFolder, $torrentName, $payload, $qbtSource);
checkSmoke($qbtImported['seeding'] === true, 'qBittorrent did not continue seeding after import');

fwrite(STDOUT, "[PASS] aria2 HTTP download, Nextcloud VFS import, and source retention.\n");
fwrite(STDOUT, "[PASS] qBittorrent .torrent webseed download, 26-byte VFS import, source retention, and continued seeding.\n");
fwrite(STDOUT, "[PASS] ImportTaskJob execution, cross-user task isolation, and non-admin settings redaction.\n");
fwrite(STDOUT, 'Test artifacts remain in Nextcloud folder ' . $taskRoot . ".\n");
