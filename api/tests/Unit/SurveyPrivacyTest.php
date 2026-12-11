<?php

declare(strict_types=1);

namespace Cpdc\Tests\Unit;

use Cpdc\Survey\SurveyPrivacy;
use PHPUnit\Framework\TestCase;

/** Part C: a group of fewer than five who sent a response shows as "Small group". */
final class SurveyPrivacyTest extends TestCase
{
    /** @return list<array{programme: string|null, semester: int|null}> */
    private static function group(string $programme, ?int $semester, int $size): array
    {
        return array_fill(0, $size, ['programme' => $programme, 'semester' => $semester]);
    }

    public function testAGroupOfFiveStaysVisibleAndAGroupOfFourIsHidden(): void
    {
        $rows = [...self::group('Bachelor of Fake Studies', 3, 5), ...self::group('Diploma of Tiny', 1, 4)];
        $masked = SurveyPrivacy::mask($rows);

        foreach (array_slice($masked, 0, 5) as $row) {
            $this->assertSame(
                ['Bachelor of Fake Studies', 3, false],
                [$row['programme'], $row['semester'], $row['small']]
            );
        }
        foreach (array_slice($masked, 5) as $row) {
            $this->assertSame(['Small group', null, true], [$row['programme'], $row['semester'], $row['small']]);
        }
    }

    public function testTheGroupIsProgrammeAndSemesterTogether(): void
    {
        // Eight in one programme, but split four and four across two semesters: each half is small.
        $masked = SurveyPrivacy::mask([
            ...self::group('Bachelor of Fake Studies', 1, 4), ...self::group('Bachelor of Fake Studies', 2, 4),
        ]);
        $this->assertSame(array_fill(0, 8, true), array_column($masked, 'small'));
    }

    public function testCaseAndSpacesDoNotSplitAGroup(): void
    {
        $masked = SurveyPrivacy::mask([
            ['programme' => 'Fake Studies', 'semester' => 2], ['programme' => ' fake studies ', 'semester' => 2],
            ['programme' => 'FAKE STUDIES', 'semester' => 2], ['programme' => 'Fake Studies', 'semester' => 2],
            ['programme' => 'fake studies', 'semester' => 2],
        ]);
        $this->assertSame(array_fill(0, 5, false), array_column($masked, 'small'));
    }

    public function testTheGroupIncludesTheFacultySoAFacultyBOutlierIsMasked(): void
    {
        $in = static fn (string $faculty, int $n): array => array_fill(
            0,
            $n,
            ['faculty' => $faculty, 'programme' => 'X', 'semester' => 3]
        );
        $masked = SurveyPrivacy::mask([...$in('Faculty A', 4), ...$in('Faculty B', 1)]);

        $b = $masked[4];
        $this->assertSame(['Small group', null, true], [$b['programme'], $b['semester'], $b['small']]);
        $this->assertSame(array_fill(0, 5, true), array_column($masked, 'small'));
    }

    public function testTwoPlusThreeHiddenRowsInOneFacultyKeepTheFacultyVisible(): void
    {
        $rows = [];
        foreach ([['Tiny One', 2], ['Tiny Two', 3]] as [$programme, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $rows[] = ['faculty' => 'Faculty A', 'programme' => $programme, 'semester' => 1];
            }
        }
        $masked = SurveyPrivacy::mask($rows);

        $this->assertSame(array_fill(0, 5, 'Faculty A'), array_column($masked, 'faculty'));
        $this->assertSame(array_fill(0, 5, 'Small group'), array_column($masked, 'programme'));
    }

    public function testNothingToMaskAndOtherFieldsSurvive(): void
    {
        $this->assertSame([], SurveyPrivacy::mask([]));
        $one = SurveyPrivacy::mask([['programme' => 'X', 'semester' => 1, 'text' => 'kept']]);
        $this->assertSame('kept', $one[0]['text']);
    }
}
