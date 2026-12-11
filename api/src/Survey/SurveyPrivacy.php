<?php

declare(strict_types=1);

namespace Cpdc\Survey;

/**
 * Small groups stay anonymous. A group is the people who sent a response with the same faculty, programme and
 * semester in one round. When fewer than MIN_GROUP sent one, CPDC sees "Small group" in place of the programme and
 * semester, and of the faculty too when the hidden rows of that faculty are fewer than MIN_GROUP, so a comment or a
 * CSV row cannot point to a few people. Callers also leave out ids and exact times and shuffle the order. Pure logic.
 */
final class SurveyPrivacy
{
    public const MIN_GROUP = 5;
    public const SMALL = 'Small group';

    /**
     * @template T of array{faculty?: string|null, programme: string|null, semester: int|null, ...}
     * @param list<T> $rows sent responses of one round
     * @return list<array<string, mixed>> the rows, with programme set to "Small group" and semester to null in a
     *     small group; `small` is true on those rows
     */
    public static function mask(array $rows): array
    {
        $sizes = [];
        foreach ($rows as $row) {
            $key = self::key($row['faculty'] ?? null, $row['programme'], $row['semester']);
            $sizes[$key] = ($sizes[$key] ?? 0) + 1;
        }

        $masked = array_map(static function (array $row) use ($sizes): array {
            $small = $sizes[self::key($row['faculty'] ?? null, $row['programme'], $row['semester'])] < self::MIN_GROUP;
            if ($small) {
                $row['programme'] = self::SMALL;
                $row['semester'] = null;
            }
            $row['small'] = $small;

            return $row;
        }, $rows);

        // The hidden rows of one faculty are everyone in it outside the big groups: when they are fewer than
        // MIN_GROUP, the faculty would still point to them, so it is hidden too.
        $hiddenPerFaculty = [];
        foreach ($masked as $row) {
            if ($row['small']) {
                $faculty = self::facultyKey($row['faculty'] ?? null);
                $hiddenPerFaculty[$faculty] = ($hiddenPerFaculty[$faculty] ?? 0) + 1;
            }
        }

        return array_map(static function (array $row) use ($hiddenPerFaculty): array {
            if ($row['small'] && $hiddenPerFaculty[self::facultyKey($row['faculty'] ?? null)] < self::MIN_GROUP) {
                $row['faculty'] = self::SMALL;
            }

            return $row;
        }, $masked);
    }

    private static function facultyKey(?string $faculty): string
    {
        return mb_strtolower(trim((string) $faculty));
    }

    private static function key(?string $faculty, ?string $programme, ?int $semester): string
    {
        return self::facultyKey($faculty) . '|' . mb_strtolower(trim((string) $programme)) . '|' . ($semester ?? '');
    }
}
