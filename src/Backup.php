<?php
declare(strict_types=1);

namespace QslMail;

/** Backup and restore of all application data. Errors carry a code that matches a backup.error.* text. */
final class BackupError extends \RuntimeException
{
}

final class Backup
{
    public const FORMAT = 'qsl-mail-backup';
    public const VERSION = 1;
    public const WORK_DIR = 'sicherung-tmp';
    public const STAGED_SECONDS = 3600;
    private const MANIFEST = 'manifest.json';
    private const DIRS = ['cards', 'uploads', 'designs', 'logos'];
    private const SHARED = 'shared-cards';
    private const SEGMENT = '[A-Za-z0-9_-][A-Za-z0-9._-]{0,254}';
    private const SHARED_NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(png|jpe?g|webp)$/iD';

    private string $root;
    private string $work;

    public function __construct(private Store $store)
    {
        $this->root = rtrim($store->dataDir, '/');
        $this->work = $this->root . '/' . self::WORK_DIR;
    }

    /** Writes an archive into the work folder. The caller deletes it. */
    public function create(): string
    {
        $this->cleanUp();
        $dir = $this->newDir();
        try {
            $this->store->snapshotDatabase($dir . '/qslmail.db');
            $files = ['data/qslmail.db' => $dir . '/qslmail.db'];
            foreach (self::DIRS as $sub) {
                foreach ($this->filesIn($this->root . '/' . $sub, 'data/' . $sub) as $name => $path) {
                    $files[$name] = $path;
                }
            }
            foreach ($this->store->listBlankCards() as $design) {
                $file = basename((string) $design['file_name']);
                $path = $this->store->cardsDir . '/' . $file;
                if (preg_match(self::SHARED_NAME, $file) === 1 && is_file($path) && !is_link($path)) {
                    $files[self::SHARED . '/' . $file] = $path;
                }
            }
            $now = time();
            $target = $this->work . '/download-' . bin2hex(random_bytes(8)) . '.zip';
            try {
                ZipFile::write($target, $files, static fn(array $done): array => [self::MANIFEST, json_encode([
                    'format' => self::FORMAT,
                    'version' => self::VERSION,
                    'created_at' => gmdate('c', $now),
                    'files' => $done,
                ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)], $now);
            } catch (\Throwable $exc) {
                @unlink($target);
                throw $exc;
            }
            return $target;
        } catch (\Throwable $exc) {
            throw new BackupError('create', 0, $exc);
        } finally {
            self::remove($dir);
        }
    }

    /** @return array<string, string> */
    private function filesIn(string $dir, string $prefix): array
    {
        $files = [];
        if (!is_dir($dir)) {
            return $files;
        }
        $entries = scandir($dir);
        if ($entries === false) {
            throw new \RuntimeException('scan');
        }
        foreach ($entries as $entry) {
            $path = $dir . '/' . $entry;
            $name = $prefix . '/' . $entry;
            if ($entry[0] === '.' || is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                $files += $this->filesIn($path, $name);
            } elseif (is_file($path) && self::allowed($name)) {
                $files[$name] = $path;
            }
        }
        return $files;
    }

    private static function allowed(string $name): bool
    {
        if ($name === 'data/qslmail.db') {
            return true;
        }
        if (str_starts_with($name, self::SHARED . '/')) {
            return preg_match(self::SHARED_NAME, substr($name, strlen(self::SHARED) + 1)) === 1;
        }
        return preg_match('#^data/(?:' . implode('|', self::DIRS) . ')(?:/' . self::SEGMENT . '){1,4}$#D', $name) === 1;
    }

    /** Appends one piece of an upload sent in parts. */
    public function appendChunk(string $id, int $offset, string $source): void
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $id) !== 1 || $offset < 0) {
            throw new BackupError('upload');
        }
        if ($offset === 0) {
            $this->cleanUp();
            $this->ensureWork();
        }
        $path = $this->work . '/upload-' . $id . '.part';
        clearstatcache(true, $path);
        if ((is_file($path) ? (int) filesize($path) : 0) !== $offset) {
            throw new BackupError('upload');
        }
        $in = @fopen($source, 'rb');
        $out = @fopen($path, 'ab');
        if ($in === false || $out === false) {
            throw new BackupError('storage');
        }
        $copied = stream_copy_to_stream($in, $out);
        $flushed = fflush($out);
        fclose($in);
        fclose($out);
        if ($copied !== filesize($source) || !$flushed) {
            @unlink($path);
            throw new BackupError('storage');
        }
    }

    public function chunkedUpload(string $id): string
    {
        $path = $this->work . '/upload-' . $id . '.part';
        if (preg_match('/^[0-9a-f]{32}$/D', $id) !== 1 || !is_file($path)) {
            throw new BackupError('upload');
        }
        return $path;
    }

    /** Checks an archive and keeps its content ready. Returns the id for restore(). Changes no data. */
    public function stage(string $archive, string $owner, bool $needLocalAdmin): string
    {
        $this->cleanUp();
        $dir = $this->newDir();
        try {
            $entries = ZipFile::entries($archive);
            $manifestEntry = $entries[self::MANIFEST] ?? null;
            if ($manifestEntry === null) {
                throw new BackupError(isset($entries['data/qslmail.db']) ? 'incomplete' : 'format');
            }
            if ($manifestEntry['size'] > 64 * 1048576) {
                throw new BackupError('incomplete');
            }
            $in = fopen($archive, 'rb');
            ZipFile::extract($in, $manifestEntry, $dir . '/manifest.json');
            $manifest = json_decode((string) file_get_contents($dir . '/manifest.json'), true);
            if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT) {
                throw new BackupError('format');
            }
            $version = $manifest['version'] ?? null;
            if (is_int($version) && $version > self::VERSION) {
                throw new BackupError('newer');
            }
            $listed = $manifest['files'] ?? null;
            $created = is_string($manifest['created_at'] ?? null) ? strtotime($manifest['created_at']) : false;
            unset($entries[self::MANIFEST]);
            if ($version !== self::VERSION || !is_array($listed) || $created === false
                || !isset($listed['data/qslmail.db']) || count($listed) !== count($entries)) {
                throw new BackupError('incomplete');
            }
            $bytes = 0;
            foreach ($listed as $name => $meta) {
                $name = (string) $name;
                $entry = $entries[$name] ?? null;
                if ($entry === null || !self::allowed($name) || !is_array($meta)
                    || ($meta['size'] ?? null) !== $entry['size'] || !is_string($meta['sha256'] ?? null)) {
                    throw new BackupError('incomplete');
                }
                $target = $name === 'data/qslmail.db' ? $dir . '/source.db' : $dir . '/' . $name;
                self::makeDir(dirname($target));
                if (!hash_equals($meta['sha256'], ZipFile::extract($in, $entry, $target))) {
                    throw new BackupError('incomplete');
                }
                $bytes += $entry['size'];
            }
            fclose($in);

            $prepared = new Store($dir . '/data', $dir . '/no-cards');
            $prepared->importDatabase($dir . '/source.db');
            unlink($dir . '/source.db');
            if ($needLocalAdmin && !$prepared->hasActiveLocalAdmin()) {
                throw new BackupError('no_admin');
            }
            // Shared cards that are gone come back through the folder the store adopts them from.
            foreach ($prepared->listBlankCards() as $design) {
                $file = basename((string) $design['file_name']);
                $saved = $dir . '/' . self::SHARED . '/' . $file;
                $legacy = $prepared->designDir . '/blanko/' . $file;
                if ($file !== '' && is_file($saved) && !is_file($legacy) && !is_file($this->store->cardsDir . '/' . $file)
                    && @getimagesize($saved) !== false) {
                    self::makeDir(dirname($legacy));
                    rename($saved, $legacy);
                }
            }
            $info = ['owner' => $owner, 'created' => $created, 'staged' => time(), 'files' => count($listed) - 1, 'bytes' => $bytes, 'counts' => $prepared->dataCounts()];
            $prepared = null;
            self::remove($dir . '/' . self::SHARED);
            if (file_put_contents($dir . '/info.json', json_encode($info, JSON_THROW_ON_ERROR)) === false) {
                throw new BackupError('storage');
            }
            return basename($dir);
        } catch (BackupError $exc) {
            self::remove($dir);
            throw $exc;
        } catch (\UnexpectedValueException $exc) {
            self::remove($dir);
            throw new BackupError($exc->getMessage(), 0, $exc);
        } catch (\Throwable $exc) {
            self::remove($dir);
            throw new BackupError('storage', 0, $exc);
        }
    }

    /** @return array{owner:string,created:int,staged:int,files:int,bytes:int,counts:array<string,int>}|null */
    public function staged(string $id, string $owner): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $id) !== 1 || !is_file($this->work . '/' . $id . '/info.json')) {
            return null;
        }
        $info = json_decode((string) file_get_contents($this->work . '/' . $id . '/info.json'), true);
        if (!is_array($info) || ($info['owner'] ?? null) !== $owner || time() - (int) $info['staged'] > self::STAGED_SECONDS) {
            return null;
        }
        return $info;
    }

    public function discard(string $id, string $owner): void
    {
        if ($this->staged($id, $owner) !== null) {
            self::remove($this->work . '/' . $id);
        }
    }

    /** Replaces the current data. On failure the previous data stays in place. */
    public function restore(string $id, string $owner): void
    {
        if ($this->staged($id, $owner) === null) {
            throw new BackupError('expired');
        }
        $locks = [];
        try {
            foreach (['posteingang.lock', 'adressen.lock', self::WORK_DIR . '/restore.lock'] as $name) {
                $path = $this->root . '/' . $name;
                $lock = @fopen($path, 'c') ?: @fopen($path, 'r');
                if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                    throw new BackupError('busy');
                }
                $locks[] = $lock;
            }
            if ($this->staged($id, $owner) === null) {
                throw new BackupError('expired');
            }
            $dir = $this->work . '/' . $id;
            $old = $dir . '/previous';
            self::makeDir($old);
            $moved = [];
            try {
                foreach (self::DIRS as $sub) {
                    $live = $this->root . '/' . $sub;
                    $new = $dir . '/data/' . $sub;
                    if (is_dir($live)) {
                        if (!@rename($live, $old . '/' . $sub)) {
                            throw new \RuntimeException('move');
                        }
                        $moved[$sub] = true;
                    } else {
                        $moved[$sub] = false;
                    }
                    if (is_dir($new) && !@rename($new, $live)) {
                        throw new \RuntimeException('move');
                    }
                }
                $this->store->restoreDatabase($dir . '/data/qslmail.db');
            } catch (\Throwable $exc) {
                foreach ($moved as $sub => $hadOld) {
                    self::remove($this->root . '/' . $sub);
                    if ($hadOld && !@rename($old . '/' . $sub, $this->root . '/' . $sub)) {
                        // Keep the previous files rather than deleting them with the work folder.
                        @rename($old, $this->root . '/vor-wiederherstellung-' . gmdate('Ymd-His'));
                        break;
                    }
                }
                self::remove($dir);
                throw new BackupError('restore', 0, $exc);
            }
            self::remove($dir);
        } finally {
            foreach ($locks as $lock) {
                fclose($lock);
            }
        }
    }

    public function cleanUp(): void
    {
        foreach (glob($this->work . '/*') ?: [] as $path) {
            if (basename($path) !== 'restore.lock' && time() - (int) @filemtime($path) > self::STAGED_SECONDS) {
                self::remove($path);
            }
        }
    }

    private function ensureWork(): void
    {
        if (!is_dir($this->work) && !@mkdir($this->work, 0700) && !is_dir($this->work)) {
            throw new BackupError('storage');
        }
    }

    private function newDir(): string
    {
        $this->ensureWork();
        $dir = $this->work . '/' . bin2hex(random_bytes(16));
        self::makeDir($dir);
        return $dir;
    }

    private static function makeDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new BackupError('storage');
        }
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }
}
