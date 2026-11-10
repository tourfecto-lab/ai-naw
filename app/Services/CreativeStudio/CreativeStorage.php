<?php
/**
 * Where Creative Studio private files live.
 * Default behaviour is unchanged: ROOT_PATH/storage/private/creative-media.
 * Optional: env CREATIVE_STORAGE_PATH points to a shared absolute directory (one disk for all domains);
 * optional: a CreativeObjectStore adapter that mirrors every write and can restore a file that is missing locally.
 * Nothing is moved or deleted: the old default directory stays a read fallback.
 */
class CreativeStorage
{
    public const ENV_PATH = 'CREATIVE_STORAGE_PATH';

    /** @var string|null test/runtime override of the configured shared path */
    public static ?string $pathOverride = null;
    private static ?CreativeObjectStore $store = null;

    public static function useObjectStore(?CreativeObjectStore $store): void
    {
        self::$store = $store;
    }

    public static function objectStore(): ?CreativeObjectStore
    {
        return self::$store;
    }

    /** bare names only: blocks traversal, separators and hidden files */
    public static function safeName(string $name): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,120}$/D', $name) && strpos($name, '..') === false;
    }

    public static function defaultDirectory(): string
    {
        return ROOT_PATH . '/storage/private/creative-media';
    }

    private static function configuredPath(): string
    {
        if (self::$pathOverride !== null) {
            return trim(self::$pathOverride);
        }
        $v = function_exists('env') ? env(self::ENV_PATH, '') : getenv(self::ENV_PATH);
        return is_string($v) ? trim($v) : '';
    }

    /** absolute, no ".." segments, no NUL */
    public static function validBasePath(string $p): bool
    {
        if ($p === '' || strpos($p, "\0") !== false) {
            return false;
        }
        if (!preg_match('#^(/|[A-Za-z]:[\\\\/])#', $p)) {
            return false;
        }
        foreach (preg_split('#[\\\\/]+#', $p) as $seg) {
            if ($seg === '..') {
                return false;
            }
        }
        return true;
    }

    /** the usable shared directory, or null when not configured / not usable (falls back to the default) */
    public static function sharedDirectory(): ?string
    {
        $p = self::configuredPath();
        if ($p === '') {
            return null;
        }
        if (!self::validBasePath($p)) {
            Logger::warning('CREATIVE_STORAGE_PATH rejected (must be an absolute path without ..)');
            return null;
        }
        $p = rtrim($p, '/\\');
        if (is_link($p)) {
            Logger::warning('CREATIVE_STORAGE_PATH rejected (symlink)');
            return null;
        }
        if (!is_dir($p) && !@mkdir($p, 0700, true) && !is_dir($p)) {
            Logger::warning('CREATIVE_STORAGE_PATH not creatable');
            return null;
        }
        return is_writable($p) ? $p : null;
    }

    /** every directory a file may live in, best first */
    public static function readDirectories(): array
    {
        $dirs = [];
        $shared = self::sharedDirectory();
        if ($shared !== null) {
            $dirs[] = $shared;
        }
        $dirs[] = self::defaultDirectory();
        return $dirs;
    }

    public static function mode(): string
    {
        return (self::sharedDirectory() !== null ? 'shared' : 'local') . (self::$store ? '+object' : '');
    }

    /** write-through to the object store; never breaks the generation */
    public static function mirror(string $name, string $data): void
    {
        if (!self::$store || !self::safeName($name)) {
            return;
        }
        try {
            if (!self::$store->put($name, $data)) {
                Logger::warning('Creative object store put failed', ['name' => $name]);
            }
        } catch (Throwable $e) {
            Logger::warning('Creative object store put error', ['name' => $name, 'message' => substr($e->getMessage(), 0, 200)]);
        }
    }

    /** restore a locally missing file from the object store; returns the real local path or null */
    public static function hydrate(string $name): ?string
    {
        if (!self::$store || !self::safeName($name) || !preg_match('/\.(png|jpg|jpeg|webp|mp4)$/iD', $name)) {
            return null;
        }
        try {
            $data = self::$store->get($name);
            if (!is_string($data) || $data === '') {
                return null;
            }
            $dir = PrivateMedia::directory();
            $tmp = $dir . '/' . $name . '.part';
            if (file_put_contents($tmp, $data, LOCK_EX) !== strlen($data) || !rename($tmp, $dir . '/' . $name)) {
                @unlink($tmp);
                return null;
            }
            $real = realpath($dir . '/' . $name);
            return $real ?: null;
        } catch (Throwable $e) {
            Logger::warning('Creative object store hydrate error', ['name' => $name]);
            return null;
        }
    }
}
