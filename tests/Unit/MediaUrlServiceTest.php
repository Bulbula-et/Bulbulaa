<?php
declare(strict_types=1);

use Bulbula\Core\Config;
use Bulbula\Services\MediaUrlService;
use PHPUnit\Framework\TestCase;

final class MediaUrlServiceTest extends TestCase
{
    private const KEY = 'branches/8/9f2c1ab3d4e5f60718293a4b5c6d7e8f.jpg';

    protected function setUp(): void
    {
        // Config::load() in the test bootstrap guarantees a non-empty development secret.
        self::assertNotSame('', (string) Config::get('app.secret_key'));
    }

    public function testUnsignedUrlIsTheStableImmutablePath(): void
    {
        self::assertSame('/media/' . self::KEY, MediaUrlService::url('m:' . self::KEY));
        self::assertSame('/media/' . self::KEY, MediaUrlService::url('/media/' . self::KEY));
    }

    public function testSignedUrlRoundTrips(): void
    {
        $url = MediaUrlService::url('m:' . self::KEY, true);
        self::assertMatchesRegularExpression(
            '#^/media/branches/8/9f2c1ab3d4e5f60718293a4b5c6d7e8f\.jpg\?e=(\d+)&s=([A-Za-z0-9_-]{43})$#',
            $url
        );
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertArrayHasKey('e', $query);
        self::assertArrayHasKey('s', $query);
        self::assertTrue(MediaUrlService::verify(self::KEY, (int) $query['e'], (string) $query['s']));
    }

    public function testTamperedSignatureIsRejected(): void
    {
        $url = MediaUrlService::url('m:' . self::KEY, true);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $forged = strrev((string) $query['s']);
        self::assertFalse(MediaUrlService::verify(self::KEY, (int) $query['e'], $forged));
        // Right signature, wrong object key.
        self::assertFalse(
            MediaUrlService::verify('branches/9/' . str_repeat('9', 32) . '.jpg', (int) $query['e'], (string) $query['s'])
        );
    }

    public function testExpiredSignatureIsRejected(): void
    {
        $past = time() - 3600;
        $signature = MediaUrlService::signature(self::KEY, $past);
        $encoded = rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
        self::assertFalse(MediaUrlService::verify(self::KEY, $past, $encoded));
    }

    public function testMalformedInputIsRejected(): void
    {
        self::assertFalse(MediaUrlService::verify('../etc/passwd', time() + 60, 'abc'));
        self::assertFalse(MediaUrlService::verify(self::KEY, 0, 'abc'));
        self::assertFalse(MediaUrlService::verify(self::KEY, time() + 60, ''));
        self::assertFalse(MediaUrlService::verify(self::KEY, time() + 60, '!!!not-base64!!!'));
        self::assertFalse(MediaUrlService::verify(self::KEY, time() + 31536000 + 3600, str_repeat('a', 43)));
    }

    public function testExpiryIsQuantisedAndInTheFuture(): void
    {
        $ttl = MediaUrlService::ttl();
        $url = MediaUrlService::url('m:' . self::KEY, true);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $exp = (int) $query['e'];
        self::assertSame(0, $exp % 300, 'expiry must be quantised to 5-minute buckets');
        self::assertGreaterThanOrEqual(time() + $ttl - 300, $exp);
        self::assertLessThanOrEqual(time() + $ttl + 300, $exp);
    }

    public function testExternalAndUnknownReferencesPassThrough(): void
    {
        self::assertSame('https://cdn.example.com/x.jpg', MediaUrlService::url('https://cdn.example.com/x.jpg', true));
        self::assertSame('/irgendwas.jpg', MediaUrlService::url('/irgendwas.jpg', true));
        self::assertSame('', MediaUrlService::url('', true));
        self::assertSame('', MediaUrlService::url(null, true));
    }

    public function testTwoCallsInTheSameWindowProduceStableUrls(): void
    {
        self::assertSame(
            MediaUrlService::url('m:' . self::KEY, true),
            MediaUrlService::url('m:' . self::KEY, true)
        );
    }
}
