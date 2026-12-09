<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

use Cpdc\Http\ApiError;

/**
 * The drawn signature as the browser sends it: a PNG data URL from the signature pad. Checked by its bytes (PNG
 * signature and getimagesizefromstring), by size and by pixel size, never trusted by its prefix alone.
 */
final class Signature
{
    public const MAX_BYTES = 200_000;
    private const PREFIX = 'data:image/png;base64,';
    private const MIN_WIDTH = 120;
    private const MAX_WIDTH = 2400;
    private const MIN_HEIGHT = 40;
    private const MAX_HEIGHT = 1000;

    /** @return string the PNG bytes */
    public static function fromDataUrl(string $dataUrl): string
    {
        if (!str_starts_with($dataUrl, self::PREFIX)) {
            throw self::invalid();
        }
        $bytes = base64_decode(substr($dataUrl, strlen(self::PREFIX)), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw self::invalid();
        }
        if (!str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            throw self::invalid();
        }
        $size = @getimagesizefromstring($bytes);
        if (!is_array($size) || $size[2] !== IMAGETYPE_PNG) {
            throw self::invalid();
        }
        [$width, $height] = $size;
        $widthOk = $width >= self::MIN_WIDTH && $width <= self::MAX_WIDTH;
        if (!$widthOk || $height < self::MIN_HEIGHT || $height > self::MAX_HEIGHT) {
            throw self::invalid();
        }

        return $bytes;
    }

    public static function toDataUrl(string $bytes): string
    {
        return self::PREFIX . base64_encode($bytes);
    }

    private static function invalid(): ApiError
    {
        return ApiError::validation('signature', 'Sign in the box with your finger, pen or mouse.');
    }
}
