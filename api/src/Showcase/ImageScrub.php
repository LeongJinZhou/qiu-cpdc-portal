<?php

declare(strict_types=1);

namespace Cpdc\Showcase;

use Cpdc\Http\ApiError;

/**
 * Writes an uploaded project picture again with GD, so the stored file holds the pixels and nothing else: no EXIF, no
 * GPS location, no embedded thumbnail or comment. A JPEG's EXIF orientation is applied to the pixels first, so a photo
 * taken sideways still shows upright. The type is the one ImageCheck found from the bytes.
 */
final class ImageScrub
{
    /**
     * @param int $type IMAGETYPE_PNG, IMAGETYPE_JPEG or IMAGETYPE_WEBP
     * @throws ApiError 415 when the bytes cannot be decoded as a picture
     */
    public static function write(string $source, int $type, string $dest): void
    {
        $image = match ($type) {
            IMAGETYPE_PNG => @imagecreatefrompng($source),
            IMAGETYPE_JPEG => @imagecreatefromjpeg($source),
            IMAGETYPE_WEBP => @imagecreatefromwebp($source),
            default => false,
        };
        if ($image === false) {
            throw new ApiError(415, 'UNSUPPORTED_IMAGE', 'Use a PNG, JPEG or WebP image.');
        }
        if ($type === IMAGETYPE_JPEG) {
            $image = self::upright($image, self::jpegOrientation($source));
        }
        if ($type !== IMAGETYPE_JPEG) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }
        $saved = match ($type) {
            IMAGETYPE_PNG => imagepng($image, $dest, 6),
            IMAGETYPE_JPEG => imagejpeg($image, $dest, 90),
            default => imagewebp($image, $dest, 90),
        };
        imagedestroy($image);
        if (!$saved) {
            @unlink($dest);
            throw new \RuntimeException('showcase image cannot be stored');
        }
    }

    /** The EXIF orientation (1-8) of a JPEG file; 1 when there is none or it cannot be read. */
    public static function jpegOrientation(string $path): int
    {
        $head = (string) @file_get_contents($path, false, null, 0, 65536);
        if (!str_starts_with($head, "\xFF\xD8")) {
            return 1;
        }
        $at = 2;
        while ($at + 4 <= strlen($head) && $head[$at] === "\xFF") {
            $marker = ord($head[$at + 1]);
            $length = self::number('n', substr($head, $at + 2, 2));
            if ($marker === 0xE1 && substr($head, $at + 4, 6) === "Exif\0\0") {
                return self::tiffOrientation(substr($head, $at + 10, max(0, $length - 8)));
            }
            if ($marker === 0xDA || $length < 2) {
                break; // start of the picture data: no EXIF before it
            }
            $at += 2 + $length;
        }

        return 1;
    }

    private static function tiffOrientation(string $tiff): int
    {
        $order = substr($tiff, 0, 2);
        if (strlen($tiff) < 8 || ($order !== 'II' && $order !== 'MM')) {
            return 1;
        }
        $short = $order === 'II' ? 'v' : 'n';
        $long = $order === 'II' ? 'V' : 'N';
        $ifd = self::number($long, substr($tiff, 4, 4));
        if ($ifd < 8 || $ifd + 2 > strlen($tiff)) {
            return 1;
        }
        $count = self::number($short, substr($tiff, $ifd, 2));
        for ($i = 0; $i < $count && $ifd + 2 + ($i + 1) * 12 <= strlen($tiff); $i++) {
            $entry = $ifd + 2 + $i * 12;
            if (self::number($short, substr($tiff, $entry, 2)) === 0x0112) {
                $value = self::number($short, substr($tiff, $entry + 8, 2));

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /** One unsigned number from the start of $bytes ('n' or 'v': 16 bits, 'N' or 'V': 32 bits); 0 when too short. */
    private static function number(string $format, string $bytes): int
    {
        $parts = @unpack($format, $bytes);

        return $parts === false ? 0 : (int) $parts[1];
    }

    private static function upright(\GdImage $image, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        if ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $degrees = match ($orientation) {
            3 => 180,
            6, 7 => -90,
            5, 8 => 90,
            default => 0,
        };
        if ($degrees === 0) {
            return $image;
        }
        $turned = imagerotate($image, $degrees, 0);
        if ($turned === false) {
            return $image;
        }
        imagedestroy($image); // two decoded copies at once would double the memory

        return $turned;
    }
}
