<?php

declare(strict_types=1);

namespace Cpdc\Showcase;

use Cpdc\Http\ApiError;
use Cpdc\Http\UploadedFile;

/**
 * Accepts a project image only when its bytes are a PNG, JPEG or WebP picture of sane size. The client's file name
 * and content type are never trusted: the type comes from the file itself, and the stored name is made here.
 */
final class ImageCheck
{
    public const TYPES = [
        IMAGETYPE_PNG => ['mime' => 'image/png', 'ext' => 'png'],
        IMAGETYPE_JPEG => ['mime' => 'image/jpeg', 'ext' => 'jpg'],
        IMAGETYPE_WEBP => ['mime' => 'image/webp', 'ext' => 'webp'],
    ];
    private const MAX_SIDE = 6000;
    private const MAX_PIXELS = 12_000_000;
    private const BYTES_PER_PIXEL = 5;
    /** Memory left for the rest of the request (the response, the database) while GD holds the picture. */
    private const HEADROOM = 16 * 1048576;

    /** @return array{mime: string, ext: string, path: string, type: int} */
    public static function check(?UploadedFile $file, int $maxBytes): array
    {
        if ($file === null) {
            throw ApiError::validation('file', 'Choose an image.');
        }
        $mb = intdiv($maxBytes, 1048576);
        if ($file->error === UPLOAD_ERR_INI_SIZE || $file->error === UPLOAD_ERR_FORM_SIZE || $file->size > $maxBytes) {
            throw new ApiError(413, 'FILE_TOO_LARGE', "The image must be $mb MB or smaller.");
        }
        if ($file->error !== UPLOAD_ERR_OK || $file->size === 0 || !is_file($file->path)) {
            throw ApiError::validation('file', 'The image did not arrive. Try again.');
        }
        $info = @getimagesize($file->path);
        if ($info === false || !isset(self::TYPES[$info[2]])) {
            throw new ApiError(415, 'UNSUPPORTED_IMAGE', 'Use a PNG, JPEG or WebP image.');
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE) {
            throw new ApiError(415, 'UNSUPPORTED_IMAGE', 'The image must be at most 6000 pixels on each side.');
        }

        // GD holds the picture decoded (about 5 bytes a pixel) while it writes it again without EXIF.
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new ApiError(413, 'IMAGE_TOO_LARGE', 'The image must be at most 12 megapixels.');
        }
        // A JPEG that must be turned upright (ImageScrub) holds two decoded copies for a moment in imagerotate.
        self::assertFitsMemory(
            $info[0],
            $info[1],
            self::availableMemory(),
            self::copiesNeeded($info[2], $file->path)
        );

        return self::TYPES[$info[2]] + ['path' => $file->path, 'type' => $info[2]];
    }

    /**
     * Refuses a picture GD could not decode inside the memory it has left, instead of letting PHP die with a fatal
     * error half way.
     *
     * @param int|null $available bytes left, null when there is no limit
     * @param int $copies decoded copies held at once (2 while a JPEG is turned upright)
     * @throws ApiError 413
     */
    public static function assertFitsMemory(int $width, int $height, ?int $available, int $copies = 1): void
    {
        if ($available !== null && $width * $height * self::BYTES_PER_PIXEL * $copies > $available) {
            throw new ApiError(413, 'IMAGE_TOO_LARGE', 'The image is too large to process. Use a smaller one.');
        }
    }

    /** The memory_limit setting in bytes ("128M", "1g", "512K", "1048576"); null for none (-1 or empty). */
    public static function memoryLimitBytes(string $value): ?int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1' || preg_match('/^(\d+)\s*([kmg]?)$/i', $value, $m) !== 1) {
            return null;
        }
        $factor = match (strtolower($m[2])) {
            'k' => 1024,
            'm' => 1048576,
            'g' => 1073741824,
            default => 1,
        };

        $digits = ltrim($m[1], '0');
        // Zero is no usable limit, and a number that does not fit an int would wrap: both count as none.
        if ($digits === '' || strlen($digits) > 18 || (int) $digits > intdiv(PHP_INT_MAX, $factor)) {
            return null;
        }

        return (int) $digits * $factor;
    }

    /** Decoded copies GD holds at once: a JPEG that must be turned upright (EXIF orientation not 1) holds two. */
    public static function copiesNeeded(int $type, string $path): int
    {
        return $type === IMAGETYPE_JPEG && ImageScrub::jpegOrientation($path) !== 1 ? 2 : 1;
    }

    private static function availableMemory(): ?int
    {
        $limit = self::memoryLimitBytes((string) ini_get('memory_limit'));

        return $limit === null ? null : max(0, $limit - memory_get_usage(true) - self::HEADROOM);
    }

    /** A new random stored name: 32 hex characters and the extension of the checked type. */
    public static function storedName(string $ext): string
    {
        return bin2hex(random_bytes(16)) . '.' . $ext;
    }

    /** Only names this class makes are ever turned into a path. */
    public static function isStoredName(string $name): bool
    {
        return preg_match('/^[0-9a-f]{32}\.(png|jpg|webp)$/D', $name) === 1;
    }
}
