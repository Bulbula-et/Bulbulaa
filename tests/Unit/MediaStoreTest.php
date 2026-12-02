<?php
declare(strict_types=1);

use Bulbula\Core\Config;
use Bulbula\Services\MediaStore;
use PHPUnit\Framework\TestCase;

final class MediaStoreTest extends TestCase
{
    private string $root;
    private mixed $previousStorageDir;

    protected function setUp(): void
    {
        $this->previousStorageDir = Config::get('media.storage_dir', 'storage/media');
        $this->root = sys_get_temp_dir() . '/bulbula-media-test-' . bin2hex(random_bytes(8));
        Config::setRuntime('media.storage_dir', $this->root);
    }

    protected function tearDown(): void
    {
        Config::setRuntime('media.storage_dir', $this->previousStorageDir);
        $this->removeTree($this->root);
    }

    public function testKeyValidationAcceptsOnlyCanonicalKeys(): void
    {
        self::assertTrue(MediaStore::isKey('branches/8/' . str_repeat('a', 32) . '.jpg'));
        self::assertTrue(MediaStore::isKey('categories/1/' . str_repeat('0', 32) . '.jpg'));
        self::assertFalse(MediaStore::isKey('branch/8/' . str_repeat('a', 32) . '.jpg'));
        self::assertTrue(MediaStore::isKey('branches/0/' . str_repeat('a', 32) . '.jpg')); // shape is valid; existence is checked at read time
        self::assertFalse(MediaStore::isKey('../branches/8/' . str_repeat('a', 32) . '.jpg'));
        self::assertFalse(MediaStore::isKey('branches/8/../../x' . str_repeat('0', 5) . '.jpg'));
        self::assertFalse(MediaStore::isKey('branches/8/' . str_repeat('A', 32) . '.jpg'));
        self::assertFalse(MediaStore::isKey('branches/8/' . str_repeat('a', 31) . '.jpg'));
        self::assertFalse(MediaStore::isKey(''));
    }

    public function testKeyFromPathSupportsCurrentAndLegacySchemes(): void
    {
        $key = 'branches/8/' . str_repeat('b', 32) . '.jpg';
        self::assertSame($key, MediaStore::keyFromPath('m:' . $key));
        self::assertSame($key, MediaStore::keyFromPath('/media/' . $key));
        self::assertNull(MediaStore::keyFromPath('/etc/passwd'));
        self::assertNull(MediaStore::keyFromPath('https://example.com/' . $key));
        self::assertNull(MediaStore::keyFromPath('m:'));
        self::assertNull(MediaStore::keyFromPath(null));
        self::assertNull(MediaStore::keyFromPath(''));
    }

    public function testReferenceAndLexicalRoundTrip(): void
    {
        $key = 'categories/12/' . str_repeat('c', 32) . '.jpg';
        $reference = MediaStore::reference($key);
        self::assertSame('m:' . $key, $reference);
        self::assertSame($this->root . '/' . $key, MediaStore::lexical($reference));
        self::assertSame($key, MediaStore::keyFromPath($reference));
    }

    public function testQuarantineRestoreAndPurgeRoundTrip(): void
    {
        $folder = $this->root . '/branches/7';
        self::mkdir($folder, 0755, true);
        $name = str_repeat('d', 32) . '.jpg';
        file_put_contents($folder . '/' . $name, 'jpeg-bytes');

        $reference = 'm:branches/7/' . $name;
        $token = MediaStore::quarantine($reference);
        self::assertIsArray($token);
        self::assertFileDoesNotExist($folder . '/' . $name);

        self::assertTrue(MediaStore::restoreQuarantine($token));
        self::assertFileExists($folder . '/' . $name);

        $token = MediaStore::quarantine($reference);
        self::assertIsArray($token);
        self::assertTrue(MediaStore::purgeQuarantine($token));
        self::assertFileDoesNotExist($token['quarantined']);

        // Purging a foreign path must refuse, not delete arbitrary files.
        self::assertFalse(MediaStore::purgeQuarantine(['quarantined' => $this->root . '/branches/7/' . $name]));
    }

    public function testDeleteIsIdempotentAndScoped(): void
    {
        $folder = $this->root . '/branches/9';
        self::mkdir($folder, 0755, true);
        $name = str_repeat('e', 32) . '.jpg';
        file_put_contents($folder . '/' . $name, 'data');

        self::assertTrue(MediaStore::delete('m:branches/9/' . $name));
        self::assertFileDoesNotExist($folder . '/' . $name);
        // Second delete: object already gone counts as success.
        self::assertTrue(MediaStore::delete('m:branches/9/' . $name));
        // Garbage never touches the filesystem.
        self::assertFalse(MediaStore::delete('../../etc/passwd'));
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) return;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($path);
    }
}
