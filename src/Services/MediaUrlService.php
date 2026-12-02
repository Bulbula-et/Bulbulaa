<?php
declare(strict_types=1);

namespace Bulbula\Services;

use Bulbula\Core\Config;
use RuntimeException;

/**
 * HMAC-signed, expiring URLs for user-uploaded media.
 *
 * Two delivery modes, chosen at the view site:
 *
 *  - **Public, stable URLs** (`View::media($path)`): '/media/<key>' with no
 *    signature. Serving such a URL is only allowed for media that belongs to
 *    published inventory (see MediaController::isPubliclyVisible()), and the
 *    response is immutable so browsers cache it forever. This keeps public
 *    pages cacheable and CDN-friendly — the right trade for content that is,
 *    by design, already public.
 *
 *  - **Signed URLs** (`View::media($path, true)`): '/media/<key>?e=<exp>&s=<sig>'.
 *    The signature is an HMAC of the object key and expiry, minted server-side
 *    only, so it cannot be forged or extended by a visitor. Used for staff
 *    previews of unpublished/draft media and wherever a URL must stop working.
 *    Expiry is quantised (5 minutes) so the same page renders stable URLs and
 *    browser caches stay useful within the lifetime of a signature.
 *
 * A signed URL is a bearer credential: it proves the holder received it from a
 * page we rendered, nothing more. Expiry — not revocation — bounds its use.
 * Do not put signed URLs in logs, analytics or analytics events; the serving
 * side logs the object key, never the signature.
 */
final class MediaUrlService
{
    private const TTL_DEFAULT = 3600;
    private const TTL_MIN = 60;
    private const TTL_MAX = 86400;
    private const GRANULARITY = 300; // 5-minute buckets keep URLs stable within a window.

    public static function ttl(): int
    {
        $ttl = (int) Config::get('media.url_ttl_seconds', self::TTL_DEFAULT);
        if ($ttl <= 0) $ttl = self::TTL_DEFAULT;
        return max(self::TTL_MIN, min(self::TTL_MAX, $ttl));
    }

    /** Build the URL for a stored reference. */
    public static function url(?string $filePath, bool $signed = false): string
    {
        $path = trim((string) $filePath);
        if ($path === '') return '';
        if (preg_match('#^https?://#i', $path) === 1) return $path; // External URLs pass through untouched.

        $key = MediaStore::keyFromPath($path);
        if ($key === null) return $path; // Unknown scheme: emit unchanged, never silently rewrite.

        $base = '/media/' . $key;
        if (!$signed) return $base;

        $exp = intdiv(time() + self::ttl(), self::GRANULARITY) * self::GRANULARITY;
        return $base . '?e=' . $exp . '&s=' . self::encode(self::signature($key, $exp));
    }

    public static function signature(string $key, int $exp): string
    {
        $secret = (string) Config::get('app.secret_key', '');
        if ($secret === '') {
            throw new RuntimeException('app.secret_key is not configured; refusing to mint media URLs.');
        }
        return hash_hmac('sha256', self::payload($key, $exp), $secret, true);
    }

    public static function verify(string $key, int $exp, string $signature): bool
    {
        if (!MediaStore::isKey($key)) return false;
        if ($exp <= 0) return false;
        if ($exp < time() - 60) return false;               // Expired (60s clock skew grace).
        if ($exp > time() + self::TTL_MAX + self::GRANULARITY) return false; // Forged far-future expiry.

        $given = self::decode($signature);
        if ($given === false) return false;

        return hash_equals(self::signature($key, $exp), $given);
    }

    private static function payload(string $key, int $exp): string
    {
        return 'media-url:v1:' . $key . ':' . $exp;
    }

    private static function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    /** @return string|false */
    private static function decode(string $value): string|false
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) return false;
        $padded = strtr($value, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder !== 0) $padded .= str_repeat('=', 4 - $remainder);
        return base64_decode($padded, true);
    }
}
