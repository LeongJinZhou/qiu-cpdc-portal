<?php

declare(strict_types=1);

namespace Cpdc\Survey;

/**
 * Small groups stay anonymous. A group is the people who sent a response with the same programme and semester in one
 * round. When fewer than MIN_GROUP sent one, CPDC sees "Small group" in place of the programme and semester, so a
 * comment or a CSV row cannot point to a few people. Pure logic.
 */
final class SurveyPrivacy
{
    public const MIN_GROUP = 5;
    public const SMALL = 'Small group';

    /**
     * @template T of array{programme: string|null, semester: int|null, ...}
     * @param list<T> $rows sent responses of one round
     * @return list<array<string, mixed>> the rows, with programme set to "Small group" and semester to null in a
     *     small group; `small` is true on those rows
     */
    public static function mask(array $rows): array
    {
        $sizes = [];
        foreach ($rows as $row) {
            $key = self::key($row['programme'], $row['semester']);
            $sizes[$key] = ($sizes[$key] ?? 0) + 1;
        }

        return array_map(static function (array $row) use ($sizes): array {
            $small = $sizes[self::key($row['programme'], $row['semester'])] < self::MIN_GROUP;
            if ($small) {
                $row['programme'] = self::SMALL;
                $row['semester'] = null;
            }
            $row['small'] = $small;

            return $row;
        }, $rows);
    }

    private static function key(?string $programme, ?int $semester): string
    {
        return mb_strtolower(trim((string) $programme)) . '|' . ($semester ?? '');
    }
}
