<?php

declare(strict_types=1);

namespace {
    spl_autoload_register(function (string $class) {
        $prefix = 'OCA\\NdDownloaderQbit\\';
        $baseDir = __DIR__ . '/../lib/';

        $len = strlen($prefix);
        if (strncmp($prefix, $class, $len) !== 0) {
            return;
        }

        $relativeClass = substr($class, $len);
        $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';

        if (file_exists($file)) {
            require_once $file;
        }
    });
}

namespace OCP {
    if (!interface_exists(IConfig::class)) {
        interface IConfig {
            public function getAppValue(string $app, string $key, $default = null);
            public function setAppValue(string $app, string $key, $value);
            public function deleteAppValue(string $app, string $key);
            public function getSystemValue(string $key, $default = null);
        }
    }
}

namespace OCP {
    if (!interface_exists(ITempManager::class)) {
        interface ITempManager {
            public function getTemporaryFile(string $postFix = ''): string|false;
        }
    }
}

namespace OCP\DB\QueryBuilder {
    if (!interface_exists(IQueryBuilder::class)) {
        interface IQueryBuilder {
            public const PARAM_BOOL = \PDO::PARAM_BOOL;
            public const PARAM_INT = \PDO::PARAM_INT;
            public const PARAM_NULL = \PDO::PARAM_NULL;
            public const PARAM_STR = \PDO::PARAM_STR;
        }
    }
}

namespace OCP {
    if (!interface_exists(IDBConnection::class)) {
        interface IDBConnection {
            public function getQueryBuilder();
        }
    }
}

namespace OCP\Security {
    if (!interface_exists(IRemoteHostValidator::class)) {
        interface IRemoteHostValidator {
            public function isValid(string $host): bool;
        }
    }

    if (!interface_exists(ICrypto::class)) {
        interface ICrypto {
            public function encrypt(string $plainText, string $passphrase = ''): string;
            public function decrypt(string $cipherText, string $passphrase = ''): string;
        }
    }
}

namespace OCP\Files {
    if (!interface_exists(IRootFolder::class)) {
        interface IRootFolder {
            public function getUserFolder(string $userId): Folder;
        }
    }

    if (!class_exists(Node::class)) {
        class Node {
            private static int $nextId = 1;
            protected int $id;
            protected string $path = '/';
            protected string $internalPath = '';
            protected ?Folder $parent = null;
            /** Storage shared by every node of a test; null means a storage without local files. */
            public static ?object $storage = null;

            public function __construct(string $path = '/', string $internalPath = '', ?Folder $parent = null) {
                $this->id = self::$nextId++;
                $this->path = $path;
                $this->internalPath = $internalPath;
                $this->parent = $parent;
            }

            public function getId(): int { return $this->id; }
            public function getPath(): string { return $this->path; }
            public function getInternalPath(): string { return $this->internalPath; }
            public function getParent(): ?Folder { return $this->parent; }
            public function getStorage() {
                return self::$storage ?? new class {
                    public function isLocal(): bool { return false; }
                    public function getScanner() {
                        return new class {
                            public function scan(string $path): void {}
                        };
                    }
                };
            }
        }
    }

    if (!class_exists(Folder::class)) {
        class Folder extends Node {
            /** @var array<string, Node> */
            protected array $children = [];
            /** Nextcloud reports -3 when neither a quota nor a known limit applies. */
            public static int|float $freeSpace = -3;
            /** Called once after the next file has been created. */
            public static mixed $afterNewFile = null;

            public function getFreeSpace(): int|float {
                return self::$freeSpace;
            }

            public function nodeExists(string $path): bool {
                return isset($this->children[$path]);
            }

            public function get(string $path): Node {
                if (!isset($this->children[$path])) {
                    throw new \RuntimeException("Node not found: {$path}");
                }
                return $this->children[$path];
            }

            public function newFolder(string $path): Folder {
                if ($this->nodeExists($path)) {
                    throw new \RuntimeException("Node already exists: {$path}");
                }
                $folder = new Folder($this->childPath($path), $this->childInternalPath($path), $this);
                $this->children[$path] = $folder;
                return $folder;
            }

            public function newFile(string $path): File {
                if ($this->nodeExists($path)) {
                    throw new \RuntimeException("Node already exists: {$path}");
                }
                $file = new File($this->childPath($path), $this->childInternalPath($path), $this);
                if (self::$storage !== null) {
                    touch(self::$storage->getLocalFile($file->getInternalPath()));
                }
                $this->children[$path] = $file;
                if (self::$afterNewFile !== null) {
                    [$callback, self::$afterNewFile] = [self::$afterNewFile, null];
                    $callback();
                }
                return $file;
            }

            public function getById(int|string $id): Node {
                foreach ($this->children as $child) {
                    if ((string)$child->getId() === (string)$id) {
                        return $child;
                    }
                    if ($child instanceof Folder) {
                        try {
                            return $child->getById($id);
                        } catch (\RuntimeException) {
                            // Continue searching the remaining children.
                        }
                    }
                }
                throw new \RuntimeException("Node not found by id: {$id}");
            }

            /** Nextcloud 29+ API used by the app in production. */
            public function getFirstNodeById(int $id): ?Node {
                try {
                    return $this->getById($id);
                } catch (\RuntimeException) {
                    return null;
                }
            }

            public function getChildren(): array {
                return $this->children;
            }

            public function findFolderByPath(string $path): ?Folder {
                if ($this->path === $path) {
                    return $this;
                }
                foreach ($this->children as $child) {
                    if ($child instanceof Folder) {
                        $found = $child->findFolderByPath($path);
                        if ($found !== null) {
                            return $found;
                        }
                    }
                }
                return null;
            }

            public function removeChild(string $name): void {
                unset($this->children[$name]);
            }

            public function addChild(string $name, Node $node): void {
                if ($this->nodeExists($name)) {
                    throw new \RuntimeException("Node already exists: {$name}");
                }
                $node->parent = $this;
                $node->path = $this->childPath($name);
                $node->internalPath = $this->childInternalPath($name);
                $this->children[$name] = $node;
            }

            private function childPath(string $name): string {
                return rtrim($this->path, '/') . '/' . $name;
            }

            private function childInternalPath(string $name): string {
                return trim($this->internalPath . '/' . $name, '/');
            }
        }
    }

    if (!class_exists(File::class)) {
        class File extends Node {
            public static bool $updateable = true;
            protected string $content = '';
            public static bool $simulatePartialWriteFailure = false;
            /** Called once in the middle of the next write. */
            public static mixed $duringWrite = null;

            public bool $lastPutContentReceivedResource = false;

            /** With a test storage set, content lives in a real file like on Nextcloud's local storage. */
            private function diskPath(): ?string {
                return self::$storage?->getLocalFile($this->internalPath);
            }

            private function read(): string {
                return $this->diskPath() === null ? $this->content : (string)file_get_contents($this->diskPath());
            }

            private function write(string $content): void {
                $this->content = $content;
                if ($this->diskPath() !== null) {
                    file_put_contents($this->diskPath(), $content);
                }
            }

            public function isUpdateable(): bool {
                return self::$updateable;
            }

            public function putContent($content): void {
                $this->lastPutContentReceivedResource = is_resource($content);
                if (!$this->lastPutContentReceivedResource) {
                    throw new \InvalidArgumentException('File::putContent expects a stream resource in this test fake');
                }
                $bytes = stream_get_contents($content);
                if ($bytes === false) {
                    throw new \RuntimeException('Unable to read supplied content stream');
                }
                if (self::$duringWrite !== null) {
                    [$callback, self::$duringWrite] = [self::$duringWrite, null];
                    $callback();
                }
                if (self::$simulatePartialWriteFailure) {
                    self::$simulatePartialWriteFailure = false;
                    $this->write(substr($bytes, 0, max(1, intdiv(strlen($bytes), 2))));
                    throw new \RuntimeException('Simulated interruption during VFS write');
                }
                $this->write($bytes);
            }

            public function fopen(string $mode) {
                $stream = fopen('php://temp', 'w+b');
                if ($stream === false) {
                    return false;
                }
                fwrite($stream, $this->read());
                rewind($stream);
                return $stream;
            }

            public function getSize(): int {
                return strlen($this->read());
            }

            public function move(string $target): Node {
                if ($this->parent === null) {
                    throw new \RuntimeException('Cannot move a root file');
                }
                $newParentPath = dirname($target);
                $root = $this->parent;
                while ($root->getParent() !== null) {
                    $root = $root->getParent();
                }
                $newParent = $root->findFolderByPath($newParentPath);
                if ($newParent === null) {
                    throw new \RuntimeException('Move target folder does not exist');
                }
                $name = basename($target);
                $oldParent = $this->parent;
                $oldName = basename($this->path);
                $oldDiskPath = $this->diskPath();
                $oldParent->removeChild($oldName);
                $newParent->addChild($name, $this);
                if ($oldDiskPath !== null) {
                    rename($oldDiskPath, $this->diskPath());
                }
                return $this;
            }

            public function delete(): void {
                if ($this->diskPath() !== null) {
                    unlink($this->diskPath());
                }
                if ($this->parent !== null) {
                    $this->parent->removeChild(basename($this->path));
                    $this->parent = null;
                }
            }

            public function getContent(): string {
                return $this->read();
            }
        }
    }
}

namespace OCP\Lock {
    if (!interface_exists(ILockingProvider::class)) {
        interface ILockingProvider {
            public const LOCK_SHARED = 1;
            public const LOCK_EXCLUSIVE = 2;
            public function acquireLock(string $path, int $type): void;
            public function releaseLock(string $path, int $type): void;
            public function changeLock(string $path, int $targetType): void;
        }
    }

    if (!class_exists(LockedException::class)) {
        class LockedException extends \RuntimeException {
        }
    }
}

namespace OCP\BackgroundJob {
    if (!interface_exists(IJobList::class)) {
        interface IJobList {
            public function add(string $class, array $arguments = []): void;
        }
    }
}

namespace OCP\Http\Client {
    if (!interface_exists(IClientService::class)) {
        interface IClientService {
            public function newClient();
        }
    }
}

namespace Psr\Log {
    if (!interface_exists(LoggerInterface::class)) {
        interface LoggerInterface {
            public function emergency($message, array $context = []): void;
            public function alert($message, array $context = []): void;
            public function critical($message, array $context = []): void;
            public function error($message, array $context = []): void;
            public function warning($message, array $context = []): void;
            public function notice($message, array $context = []): void;
            public function info($message, array $context = []): void;
            public function debug($message, array $context = []): void;
            public function log($level, $message, array $context = []): void;
        }
    }
}

namespace OCA\NdDownloaderQbit\Tests\Support {
    use OCA\NdDownloaderQbit\Service\TaskOwnershipService;
    use OCP\IConfig;
    use OCP\ITempManager;
    use OCP\Security\ICrypto;
    use Psr\Log\LoggerInterface;

    class InMemoryConfig implements IConfig {
        private array $appValues = [];

        public function getAppValue(string $app, string $key, $default = null) {
            return $this->appValues[$app . ':' . $key] ?? $default;
        }

        public function setAppValue(string $app, string $key, $value) {
            $this->appValues[$app . ':' . $key] = $value;
        }

        public function deleteAppValue(string $app, string $key) {
            unset($this->appValues[$app . ':' . $key]);
        }

        public function getSystemValue(string $key, $default = null) {
            return $default;
        }
    }

    class InMemoryCrypto implements ICrypto {
        public function encrypt(string $plainText, string $passphrase = ''): string {
            return 'test:' . base64_encode($plainText);
        }

        public function decrypt(string $cipherText, string $passphrase = ''): string {
            if (!str_starts_with($cipherText, 'test:')) {
                throw new \RuntimeException('Invalid test ciphertext');
            }
            $plainText = base64_decode(substr($cipherText, 5), true);
            if ($plainText === false) {
                throw new \RuntimeException('Invalid test ciphertext');
            }
            return $plainText;
        }
    }

    class InMemoryTaskOwnershipService extends TaskOwnershipService {
        /** @var array<string, array> */
        public array $records = [];
        /** @var list<array{taskId: string, fields: array}> */
        public array $updates = [];
        public mixed $onUpdate = null;

        public function __construct() {
        }

        public function seedTask(array $task): void {
            $this->records[(string)$task['task_id']] = $task;
        }

        public function createTask(array $task): void {
            $this->seedTask($task);
        }

        public function getTask(string $taskId): ?array {
            return $this->records[$taskId] ?? null;
        }

        public function updateTask(string $taskId, array $fields): void {
            $this->updates[] = ['taskId' => $taskId, 'fields' => $fields];
            if (isset($this->records[$taskId])) {
                $this->records[$taskId] = array_replace($this->records[$taskId], $fields);
            }
            if (is_callable($this->onUpdate)) {
                ($this->onUpdate)($taskId, $fields, $this);
            }
        }

        public function deleteTask(string $taskId): void {
            unset($this->records[$taskId]);
        }

        public function markTaskSynced(string $taskId): void {
            $this->updateTask($taskId, ['synced' => true]);
        }
    }

    class TestLogger implements LoggerInterface {
        public array $records = [];

        public function emergency($message, array $context = []): void { $this->write('emergency', $message, $context); }
        public function alert($message, array $context = []): void { $this->write('alert', $message, $context); }
        public function critical($message, array $context = []): void { $this->write('critical', $message, $context); }
        public function error($message, array $context = []): void { $this->write('error', $message, $context); }
        public function warning($message, array $context = []): void { $this->write('warning', $message, $context); }
        public function notice($message, array $context = []): void { $this->write('notice', $message, $context); }
        public function info($message, array $context = []): void { $this->write('info', $message, $context); }
        public function debug($message, array $context = []): void { $this->write('debug', $message, $context); }
        public function log($level, $message, array $context = []): void { $this->write((string)$level, $message, $context); }

        private function write(string $level, mixed $message, array $context): void {
            $this->records[] = ['level' => $level, 'message' => (string)$message, 'context' => $context];
        }
    }

    /** Local Nextcloud storage backed by a real directory. */
    final class TestLocalStorage {
        /** @var list<string> Internal paths whose file cache entry was refreshed. */
        public array $updated = [];
        /** Quota of the user; null means a storage without quota support, -3 an unlimited quota. */
        public int|float|null $quota = null;

        public function __construct(private string $root, private array $wrappers = []) {
        }

        public function isLocal(): bool {
            return true;
        }

        public function instanceOfStorage(string $class): bool {
            return in_array(ltrim($class, '\\'), $this->wrappers, true)
                || ($this->quota !== null && ltrim($class, '\\') === 'OC\\Files\\Storage\\Wrapper\\Quota');
        }

        public function getQuota(): int|float {
            return $this->quota;
        }

        public function getLocalFile(string $internalPath): string {
            return $this->root . '/' . str_replace('/', '__', $internalPath);
        }

        public function getUpdater(): object {
            return new class($this) {
                public function __construct(private TestLocalStorage $storage) {
                }

                public function update(string $path, ?int $time = null): void {
                    $this->storage->updated[] = $path;
                }
            };
        }
    }

    final class TestRemoteHostValidator implements \OCP\Security\IRemoteHostValidator {
        public array $hosts = [];

        public function __construct(private array $blockedHosts = []) {
        }

        public function isValid(string $host): bool {
            $this->hosts[] = $host;
            return !in_array($host, $this->blockedHosts, true);
        }
    }

    final class TestTempManager implements ITempManager {
        public array $paths = [];
        private string $directory;

        public function __construct() {
            $this->directory = sys_get_temp_dir() . '/nddownloader-test-' . bin2hex(random_bytes(8));
            if (!mkdir($this->directory, 0700) && !is_dir($this->directory)) {
                throw new \RuntimeException('Unable to create test temporary directory');
            }
        }

        public function getTemporaryFile(string $postFix = ''): string|false {
            $path = @tempnam($this->directory, 'nd-');
            if ($path === false) {
                return false;
            }
            if ($postFix !== '') {
                $withPostFix = $path . $postFix;
                if (!@rename($path, $withPostFix)) {
                    @unlink($path);
                    return false;
                }
                $path = $withPostFix;
            }
            $this->paths[] = $path;
            return $path;
        }

        public function cleanup(): void {
            foreach ($this->paths as $path) {
                @unlink($path);
            }
            $this->paths = [];
            @rmdir($this->directory);
        }

        public function __destruct() {
            $this->cleanup();
        }
    }
}
