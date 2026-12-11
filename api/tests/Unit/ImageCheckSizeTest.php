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

    /** @return array<string, array{string, int|null}> */
    public static function limits(): array
    {
        return [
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
