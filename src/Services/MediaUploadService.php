<?php
declare(strict_types=1);

namespace Bulbula\Services;

/**
 * Native-PHP/GD image pipeline for cheap shared hosting.
 * Validates actual bytes, decodes and re-encodes to JPEG (stripping metadata),
 * bounds dimensions/pixels, resizes, and writes with a random server filename.
 */
final class MediaUploadService
{
    private const MAX_BYTES = 8_388_608; // 8 MiB
    private const MAX_PIXELS = 30_000_000;
    private const MAX_WIDTH = 1600;
    private const MAX_HEIGHT = 1200;
    private const ALLOWED_MIME = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(private readonly bool $requireHttpUpload = true) {}

    /**
     * PHP reports a multi-file input as parallel arrays; flatten it into one
     * standard file array per upload so the pipeline can loop over them.
     *
     * @return array<int, array{name:string,type:string,tmp_name:string,error:int,size:int}>
     */
    public static function normaliseUploads(string $field): array
    {
        if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) return [];
        $raw = $_FILES[$field];
        if (!isset($raw['name']) || !is_array($raw['name'])) {
            return is_string($raw['name'] ?? null) ? [$raw] : [];
        }

        $files = [];
        foreach (array_keys($raw['name']) as $index) {
            $files[] = [
                'name' => (string) ($raw['name'][$index] ?? ''),
                'type' => (string) ($raw['type'][$index] ?? ''),
                'tmp_name' => (string) ($raw['tmp_name'][$index] ?? ''),
                'error' => (int) ($raw['error'][$index] ?? UPLOAD_ERR_NO_FILE),
                'size' => (int) ($raw['size'][$index] ?? 0),
            ];
        }
        return $files;
    }

    /** Human-readable ceiling for the UI: PHP's per-file and per-request limits. */
    public static function limits(): array
    {
        $bytes = static function (string $value): int {
            $value = trim($value);
            if ($value === '') return 0;
            $unit = strtolower(substr($value, -1));
            $number = (float) $value;
            return (int) match ($unit) {
                'g' => $number * 1024 ** 3,
                'm' => $number * 1024 ** 2,
                'k' => $number * 1024,
                default => $number,
            };
        };
        return [
            'file' => $bytes((string) ini_get('upload_max_filesize')),
            'request' => $bytes((string) ini_get('post_max_size')),
            'max_files' => (int) ini_get('max_file_uploads'),
            'gd' => extension_loaded('gd') && class_exists(\finfo::class),
        ];
    }

    /** @return array{ok: bool, error?: string, file_path?: string, width?: int, height?: int, size?: int, mime?: string} */
    public function process(array $file, int $ownerId, string $folder = 'branches'): array
    {
        if (!extension_loaded('gd') || !class_exists(\finfo::class)) {
            return ['ok' => false, 'error' => 'Server image processing requires PHP GD and Fileinfo.'];
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => $this->uploadError($error)];

        $tmp = (string) ($file['tmp_name'] ?? '');
        $declaredSize = (int) ($file['size'] ?? 0);
        if ($tmp === '' || !is_file($tmp) || ($this->requireHttpUpload && !is_uploaded_file($tmp))) {
            return ['ok' => false, 'error' => 'The uploaded file could not be verified.'];
        }
        $actualSize = filesize($tmp);
        if ($actualSize === false || $actualSize < 1 || $actualSize > self::MAX_BYTES || $declaredSize > self::MAX_BYTES) {
            return ['ok' => false, 'error' => 'Image must be between 1 byte and 8 MiB.'];
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!is_string($mime) || !in_array($mime, self::ALLOWED_MIME, true)) {
            return ['ok' => false, 'error' => 'Only genuine JPEG, PNG, or WebP images are accepted.'];
        }
        $info = @getimagesize($tmp);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            return ['ok' => false, 'error' => 'Image dimensions could not be validated.'];
        }
        $sourceWidth = (int) $info[0];
        $sourceHeight = (int) $info[1];
        if ($sourceWidth < 320 || $sourceHeight < 240 || ($sourceWidth * $sourceHeight) > self::MAX_PIXELS) {
            return ['ok' => false, 'error' => 'Image must be at least 320×240 and no more than 30 megapixels.'];
        }

        $bytes = file_get_contents($tmp);
        if ($bytes === false) return ['ok' => false, 'error' => 'Image could not be read.'];
        $source = @imagecreatefromstring($bytes);
        unset($bytes);
        if (!$source instanceof \GdImage) return ['ok' => false, 'error' => 'Image decoder rejected the file.'];

        $scale = min(1, self::MAX_WIDTH / $sourceWidth, self::MAX_HEIGHT / $sourceHeight);
        $width = max(1, (int) floor($sourceWidth * $scale));
        $height = max(1, (int) floor($sourceHeight * $scale));
        $target = imagecreatetruecolor($width, $height);
        if (!$target instanceof \GdImage) {
            imagedestroy($source);
            return ['ok' => false, 'error' => 'Image workspace could not be allocated.'];
        }
        $white = imagecolorallocate($target, 255, 255, 255);
        imagefill($target, 0, 0, $white);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);
        imagedestroy($source);

        $folder = preg_replace('/[^a-z]/', '', strtolower($folder)) ?: 'branches';
        $relativeDir = 'media/' . $folder . '/' . $ownerId;
        $absoluteDir = (defined('BULBULA_PUBLIC') ? BULBULA_PUBLIC : dirname(__DIR__, 2) . '/public_html') . '/' . $relativeDir;
        if (!is_dir($absoluteDir) && !@mkdir($absoluteDir, 0755, true) && !is_dir($absoluteDir)) {
            imagedestroy($target);
            return ['ok' => false, 'error' => 'Media storage directory is unavailable.'];
        }
        $filename = bin2hex(random_bytes(16)) . '.jpg';
        $final = $absoluteDir . '/' . $filename;
        $temp = $final . '.tmp';
        $written = imagejpeg($target, $temp, 86);
        imagedestroy($target);
        if (!$written || !is_file($temp)) {
            @unlink($temp);
            return ['ok' => false, 'error' => 'Processed image could not be written.'];
        }
        @chmod($temp, 0644);
        if (!rename($temp, $final)) {
            @unlink($temp);
            return ['ok' => false, 'error' => 'Processed image could not be activated.'];
        }
        $size = filesize($final);
        return [
            'ok' => true,
            'file_path' => '/' . $relativeDir . '/' . $filename,
            'width' => $width,
            'height' => $height,
            'size' => $size === false ? 0 : $size,
            'mime' => 'image/jpeg',
        ];
    }

    public function deleteProcessed(string $publicPath): bool
    {
        $absolute=$this->absolutePath($publicPath);
        if ($absolute===null || !is_file($absolute)) return $absolute!==null;
        return @unlink($absolute);
    }

    /** Move public media outside the webroot before its database record is disabled. */
    public function quarantine(string $publicPath): ?array
    {
        $original=$this->absolutePath($publicPath);
        if ($original===null || !is_file($original)) return null;
        $dir=dirname(__DIR__,2).'/storage/media_quarantine';
        if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) return null;
        $quarantined=$dir.'/'.bin2hex(random_bytes(20)).'.jpg';
        if (!@rename($original,$quarantined)) return null;
        return ['original'=>$original,'quarantined'=>$quarantined];
    }

    public function restoreQuarantine(array $token): bool
    {
        $from=(string)($token['quarantined']??'');$to=(string)($token['original']??'');
        return $from!=='' && $to!=='' && is_file($from) && @rename($from,$to);
    }

    public function purgeQuarantine(array $token): bool
    {
        $path=(string)($token['quarantined']??'');
        return $path!=='' && (!is_file($path) || @unlink($path));
    }

    private function absolutePath(string $publicPath): ?string
    {
        if (!preg_match('#^/media/branches/[0-9]+/[a-f0-9]{32}\.jpg$#',$publicPath)) return null;
        $root=defined('BULBULA_PUBLIC')?BULBULA_PUBLIC:dirname(__DIR__,2).'/public_html';
        return $root.$publicPath;
    }

    private function uploadError(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The image is larger than this server accepts (' . trim((string) ini_get('upload_max_filesize')) . ' per file).',
            UPLOAD_ERR_PARTIAL => 'The image upload was incomplete.',
            UPLOAD_ERR_NO_FILE => 'Choose an image to upload.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'The server could not securely receive the image.',
            default => 'Unknown image upload error.',
        };
    }
}
