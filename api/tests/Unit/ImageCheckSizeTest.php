<?php

declare(strict_types=1);

namespace Cpdc\Tests\Unit;

use Cpdc\Http\ApiError;
use Cpdc\Http\UploadedFile;
use Cpdc\Showcase\ImageCheck;
use Cpdc\Tests\FakePng;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The size limits of a project image: pixels, and the memory GD needs to decode it. */
final class ImageCheckSizeTest extends TestCase
{
    private function png(int $width, int $height): UploadedFile
    {
        $bytes = FakePng::bytes($width, $height);
        $path = (string) tempnam(sys_get_temp_dir(), 'cpdc-img');
        file_put_contents($path, $bytes);

        return new UploadedFile('photo.png', $path, strlen($bytes), UPLOAD_ERR_OK);
    }

    public function testTwelveMegapixelsPassAndOneMoreRowIsRefusedWith413(): void
    {
        $this->assertSame('png', ImageCheck::check($this->png(4000, 3000), 1_000_000)['ext']);
        try {
            ImageCheck::check($this->png(4000, 3001), 1_000_000);
            $this->fail('12,004,000 pixels accepted');
        } catch (ApiError $e) {
            $this->assertSame(413, $e->status);
            $this->assertSame('IMAGE_TOO_LARGE', $e->errorCode);
        }
    }

    public function testASideOverSixThousandPixelsIsStillRefused(): void
    {
        $this->expectException(ApiError::class);
        ImageCheck::check($this->png(6001, 100), 1_000_000);
    }

    public function testAPictureThatCannotFitTheMemoryLimitIsRefusedWith413NotAFatalError(): void
    {
        ImageCheck::assertFitsMemory(4000, 3000, 60_000_000); // 5 bytes a pixel: exactly enough
        $this->expectException(ApiError::class);
        try {
            ImageCheck::assertFitsMemory(4000, 3000, 59_999_999);
        } catch (ApiError $e) {
            $this->assertSame(413, $e->status);
            throw $e;
        }
    }

    public function testAJpegThatMustBeTurnedNeedsRoomForTwoCopies(): void
    {
        ImageCheck::assertFitsMemory(4000, 3000, 120_000_000, 2); // two decoded copies: exactly enough
        $this->expectException(ApiError::class);
        ImageCheck::assertFitsMemory(4000, 3000, 119_999_999, 2); // enough for one copy, not for the turn
    }

    public function testNoLimitMeansNoMemoryRefusal(): void
    {
        ImageCheck::assertFitsMemory(6000, 6000, null);
        $this->addToAssertionCount(1);
    }

    /** A small JPEG made with GD; orientation 1 writes no EXIF, others get a minimal EXIF APP1 with that value. */
    private function jpeg(int $orientation): UploadedFile
    {
        $image = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($image);
        $bytes = (string) ob_get_clean();
        if ($orientation !== 1) {
            $tiff = 'II' . pack('v', 42) . pack('V', 8) . pack('v', 1) . pack('v', 0x0112) . pack('v', 3)
                . pack('V', 1) . pack('v', $orientation) . "\0\0" . pack('V', 0);
            $app1 = "Exif\0\0" . $tiff;
            $bytes = substr($bytes, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($bytes, 2);
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'cpdc-img');
        file_put_contents($path, $bytes);

        return new UploadedFile('photo.jpg', $path, strlen($bytes), UPLOAD_ERR_OK);
    }

    public function testASmallUprightJpegPassesTheCheck(): void
    {
        $this->assertSame('jpg', ImageCheck::check($this->jpeg(1), 1_000_000)['ext']);
        $this->assertSame('jpg', ImageCheck::check($this->jpeg(6), 1_000_000)['ext']);
    }

    public function testTheTwoCopyRuleAppliesOnlyToAJpegThatNeedsTurning(): void
    {
        $this->assertSame(1, ImageCheck::copiesNeeded(IMAGETYPE_JPEG, $this->jpeg(1)->path), 'upright');
        $this->assertSame(2, ImageCheck::copiesNeeded(IMAGETYPE_JPEG, $this->jpeg(6)->path), 'orientation 6');
        $this->assertSame(1, ImageCheck::copiesNeeded(IMAGETYPE_PNG, $this->jpeg(6)->path), 'not a JPEG');
    }

    /** @return array<string, array{string, int|null}> */
    public static function limits(): array
    {
        return [
            'zero is no usable limit' => ['0', null],
            'malformed' => ['12MB', null],
            'overflows an int' => ['99999999999999999999', null],
            'overflows with a unit' => ['9999999999999g', null],
            'bytes' => ['134217728', 134217728],
            'kilobytes' => ['512K', 524288],
            'megabytes' => ['128M', 134217728],
            'lower case gigabytes' => ['1g', 1073741824],
            'unlimited' => ['-1', null],
            'empty is unlimited' => ['', null],
        ];
    }

    #[DataProvider('limits')]
    public function testTheMemoryLimitIsParsed(string $value, ?int $bytes): void
    {
        $this->assertSame($bytes, ImageCheck::memoryLimitBytes($value));
    }
}
