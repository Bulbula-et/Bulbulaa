<?php
declare(strict_types=1);

namespace Bulbula\Controllers\Public;

use Bulbula\Core\Config;
use Bulbula\Core\Database;
use Bulbula\Core\Request;
use Bulbula\Core\Response;
use Bulbula\Services\MediaStore;
use Bulbula\Services\MediaUrlService;
use Throwable;

/**
 * Streams user-uploaded media to the browser.
 *
 * The web root carries no user-uploaded bytes, which is what makes this the
 * only way media can be served. Every request is authorised here:
 *
 *  1. The object key must match the canonical `<folder>/<id>/<32hex>.jpg`
 *     shape (no traversal, no dot segments, no other folders).
 *  2. EITHER the request carries a valid HMAC signature with an unexpired
 *     timestamp (minted server-side by views, 1h lifetime by default),
 *  3. OR the object belongs to publicly visible inventory — an active photo of
 *     a PUBLISHED listing, or the cover of an existing category. Anything
 *     else answers 404, so the endpoint cannot be used to probe which private
 *     objects exist.
 *
 * Responses carry nosniff, an inline content disposition and a sandboxed
 * default CSP; public reads are immutable and cacheable for a year (the key
 * is unguessable and content-unique), signed reads are private and never
 * stored by any cache.
 */
final class MediaController
{
    public function show(Request $request): Response
    {
        $folder = (string) $request->param('folder', '');
        $owner  = (string) $request->param('owner', '');
        $file   = (string) $request->param('file', '');
        $key    = $folder . '/' . $owner . '/' . $file;

        if (!MediaStore::isKey($key)) {
            return $this->notFound();
        }

        $exp = (int) $request->query('e', '0');
        $sig = (string) $request->query('s', '');
        $signed = $exp > 0 && $sig !== '' && MediaUrlService::verify($key, $exp, $sig);

        if (!$signed && !$this->isPubliclyVisible($key)) {
            return $this->notFound();
        }

        $absolute = MediaStore::absolute('m:' . $key);
        if ($absolute === null || !is_file($absolute)) {
            // Pre-migration safety net: an unmigrated deployment still has its
            // bytes in public_html/media. Serve them through this same route
            // (with the same authorisation) until tools/media_migrate.php --apply
            // has been run on the server.
            $publicRoot = defined('BULBULA_PUBLIC') ? BULBULA_PUBLIC : dirname(__DIR__, 3) . '/public_html';
            $legacy = $publicRoot . '/media/' . $key;
            if (is_file($legacy)) {
                $absolute = $legacy;
            }
        }
        if ($absolute === null || !is_file($absolute)) {
            return $this->notFound();
        }

        $bytes = @file_get_contents($absolute);
        if ($bytes === false) {
            return $this->notFound();
        }

        return new Response($bytes, 200, [
            'Content-Type'           => 'image/jpeg',
            'Content-Length'         => (string) strlen($bytes),
            'Cache-Control'          => $signed
                ? 'private, no-store, max-age=0'
                : 'public, max-age=31536000, immutable',
            'Content-Disposition'    => 'inline; filename="photo.jpg"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /**
     * Unsigned reads are allowed only for media that is publicly discoverable
     * anyway. 'businesses/' storage has no public semantics yet and fails
     * closed.
     */
    private function isPubliclyVisible(string $key): bool
    {
        try {
            $current = 'm:' . $key;
            $legacy  = '/media/' . $key; // Honour rows not yet migrated.

            if (str_starts_with($key, 'branches/')) {
                // Same predicate as the site's "live inventory" definition:
                // PUBLISHED or TEMPORARILY_CLOSED, regardless of availability.
                // SOLD/RESERVED stay PUBLISHED, so their direct-link tombstones
                // keep their photos.
                $row = Database::fetchOne(
                    "SELECT 1 AS ok
                       FROM media_assets m
                       JOIN branches b ON b.id = m.branch_id
                      WHERE m.file_path IN (:current, :legacy)
                        AND m.is_active = 1
                        AND b.publication_status IN ('PUBLISHED', 'TEMPORARILY_CLOSED')
                      LIMIT 1",
                    [':current' => $current, ':legacy' => $legacy]
                );
                return $row !== null;
            }

            if (str_starts_with($key, 'categories/')) {
                $row = Database::fetchOne(
                    'SELECT 1 AS ok FROM categories WHERE image_path IN (:current, :legacy) LIMIT 1',
                    [':current' => $current, ':legacy' => $legacy]
                );
                return $row !== null;
            }

            return false;
        } catch (Throwable $e) {
            error_log('Media visibility check failed: ' . $e->getMessage());
            return false; // Fail closed.
        }
    }

    private function notFound(): Response
    {
        // Uniform 404: whether an object exists is not revealed to the caller.
        return new Response('Not Found', 404, [
            'Content-Type'  => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store, max-age=0',
        ]);
    }
}
