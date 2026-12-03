<?php
declare(strict_types=1);

namespace Bulbula\Services;

use Bulbula\Core\Config;

/**
 * Object storage for user-uploaded media.
 *
 * Unlike the original design — which wrote into public_html/media and let the
 * web server serve those files directly — media now lives OUTSIDE the webroot,
 * under BULBULA_ROOT/storage/media (configurable via the `media.storage_dir`
 * config key or the BULBULA_MEDIA_STORAGE_DIR environment variable, including
 * absolute paths). Nothing in the webroot is a user-uploaded byte, so a
 * docroot/cache/permissions mismatch can never turn an image into a 404, and
 * an accidental git clean of deployment data cannot delete photos that the
 * database still references... but see docs/MEDIA_ARCHITECTURE.md: even an
 * out-of-webroot storage directory must be backed up, and `git clean -fdx`
 * must never be run on a server holding uploads.
 *
 * Database rows reference objects with an opaque key, never a URL:
 *   'm:<folder>/<ownerId>/<32 hex chars>.jpg'   e.g. 'm:branches/8/9f2c….jpg'
 *
 * Legacy records used '/media/<folder>/<ownerId>/<hex>.jpg' (public_html
 * relative). keyFromPath() accepts both schemes so a server can migrate its
 * data with tools/media_migrate.php at its own pace; every read path prefers
 * the configured storage root.
 */
final class MediaStore
{
    private const PREFIX = 'm:';
    private const KEY_PATTERN = '#^(branches|categories|businesses)/[0-9]+/[a-f0-9]{32}\.jpg$#';

    public static function prefix(): string
    {
        return self::PREFIX;
    }

    /** Absolute path of the storage root; creates nothing, never throws. */
    public static function root(): string
    {
        $configured = trim((string) Config::get('media.storage_dir', 'storage/media'));
        $configured = $configured === '' ? 'storage/media' : $configured;
        $configured = rtrim(str_replace('\\', '/', $configured), '/');
        if (str_starts_with($configured, '/')) {
            return $configured; // Explicitly configured absolute storage location.
        }
        $root = defined('BULBULA_ROOT') ? (string) BULBULA_ROOT : dirname(__DIR__, 2);
        return rtrim(str_replace('\\', '/', $root), '/') . '/' . $configured;
    }

    public static function quarantineDir(): string
    {
        // Always inside the storage root so the rename never crosses filesystems.
        return self::root() . '/.quarantine';
    }

    public static function isKey(string $key): bool
    {
        return preg_match(self::KEY_PATTERN, $key) === 1;
    }

    /**
     * Extract the object key from any stored reference.
     * Returns null for anything unrecognised — callers must fail closed.
     */
    public static function keyFromPath(?string $filePath): ?string
    {
        $path = trim((string) $filePath);
        if ($path === '') return null;

        if (str_starts_with($path, self::PREFIX)) {
            $key = substr($path, strlen(self::PREFIX));
        } elseif (str_starts_with($path, '/media/')) {
            $key = substr($path, strlen('/media/')); // Legacy webroot-relative rows.
        } else {
            return null;
        }

        return self::isKey($key) ? $key : null;
    }

    /**
     * Lexical resolution to an absolute path (no filesystem existence checks).
     * Used by tooling; serving code uses absolute() instead.
     */
    public static function lexical(?string $filePath): ?string
    {
        $key = self::keyFromPath($filePath);
        return $key === null ? null : self::root() . '/' . $key;
    }

    /**
     * Secure resolution for reading: the path must exist and stay inside the
     * storage root even if symlinks or `..` trick the filesystem.
     */
    public static function absolute(?string $filePath): ?string
    {
        $key = self::keyFromPath($filePath);
        if ($key === null) return null;

        $root = realpath(self::root());
        if ($root === false) return null;

        $target = realpath($root . '/' . $key);
        if ($target === false) return null;

        // Must live strictly inside the storage root.
        if (!str_starts_with($target, $root . DIRECTORY_SEPARATOR)) return null;

        return $target;
    }

    public static function makeKey(string $folder, int $ownerId, string $filename): string
    {
        $folder = preg_replace('/[^a-z]/', '', strtolower($folder)) ?: 'branches';
        if (!in_array($folder, ['branches', 'categories', 'businesses'], true)) {
            $folder = 'branches';
        }
        $ownerId = max(1, $ownerId);
        $base = pathinfo($filename, PATHINFO_FILENAME);
        if (preg_match('/^[a-f0-9]{32}$/', $base) !== 1) {
            $base = bin2hex(random_bytes(16));
        }
        return $folder . '/' . $ownerId . '/' . $base . '.jpg';
    }

    /** @return string the stored object reference (m:...) for a freshly written key */
    public static function reference(string $key): string
    {
        return self::PREFIX . $key;
    }

    /** Delete a stored object. Missing objects count as already removed. */
    public static function delete(?string $filePath): bool
    {
        $target = self::absolute($filePath);
        if ($target === null) {
            // Distinguish "already gone" from "not ours": unknown schemes fail.
            return self::keyFromPath($filePath) === null ? false : true;
        }
        if (!is_file($target)) return true;
        return @unlink($target);
    }

    /** Move an object into the hidden quarantine area inside the storage root. */
    public static function quarantine(?string $filePath): ?array
    {
        $target = self::absolute($filePath);
        if ($target === null || !is_file($target)) return null;

        $dir = self::quarantineDir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return null;

        $quarantined = $dir . '/' . bin2hex(random_bytes(20)) . '.jpg';
        if (!@rename($target, $quarantined)) return null;

        return ['original' => $target, 'quarantined' => $quarantined];
    }

    public static function restoreQuarantine(array $token): bool
    {
        $from = (string) ($token['quarantined'] ?? '');
        $to = (string) ($token['original'] ?? '');
        if ($from === '' || $to === '') return false;
        // Never restore outside the storage root.
        $root = realpath(self::root());
        $parent = realpath(dirname($to));
        if ($root === false || $parent === false) return false;
        if ($parent !== $root && !str_starts_with($parent, $root . DIRECTORY_SEPARATOR)) return false;
        if (is_file($to)) return false; // Do not clobber a file that arrived meanwhile.
        return is_file($from) && @rename($from, $to);
    }

    public static function purgeQuarantine(array $token): bool
    {
        $path = (string) ($token['quarantined'] ?? '');
        if ($path === '') return true;
        // Unlink only quarantine artefacts inside our hidden directory.
        $dir = self::quarantineDir();
        if (!str_starts_with($path, $dir . '/')) return false;
        return !is_file($path) || @unlink($path);
    }
}
