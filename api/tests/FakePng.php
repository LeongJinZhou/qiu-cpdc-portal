<?php

declare(strict_types=1);

namespace Cpdc\Tests;

/** A minimal PNG of a given size (header only, enough for getimagesizefromstring), as bytes or a data URL. */
final class FakePng
{
    public static function bytes(int $width = 600, int $height = 200): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data
            . pack('N', crc32($type . $data));

        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress(str_repeat("\0", 16))) . $chunk('IEND', '');
    }

    public static function dataUrl(int $width = 600, int $height = 200): string
    {
        return 'data:image/png;base64,' . base64_encode(self::bytes($width, $height));
    }
}
