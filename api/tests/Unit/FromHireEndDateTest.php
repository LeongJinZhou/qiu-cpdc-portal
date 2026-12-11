<?php

declare(strict_types=1);

namespace Cpdc\Tests\Unit;

use Cpdc\Placement\FromHire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The end date of a draft placement made from a hire: months run on, never spill into the next month. */
final class FromHireEndDateTest extends TestCase
{
    /** @return array<string, array{string, int, string}> */
    public static function cases(): array
    {
        return [
            'a normal day: the day before the same date' => ['2027-01-04', 3, '2027-04-03'],
            'month overflow clamps to the last day of February' => ['2026-08-31', 6, '2027-02-28'],
            'month overflow in a leap year' => ['2027-08-31', 6, '2028-02-29'],
            'month overflow to a 30-day month' => ['2027-01-31', 3, '2027-04-30'],
            'the first of a month' => ['2027-03-01', 1, '2027-03-31'],
            'zero months counts as one month' => ['2027-01-04', 0, '2027-02-03'],
            'negative months count as one month' => ['2027-01-04', -3, '2027-02-03'],
            'a year' => ['2027-02-28', 12, '2028-02-27'],
        ];
    }

    #[DataProvider('cases')]
    public function testEndDate(string $start, int $months, string $expected): void
    {
        $end = FromHire::endDate(new \DateTimeImmutable($start, new \DateTimeZone('UTC')), $months);
        $this->assertSame($expected, $end->format('Y-m-d'));
    }
}
