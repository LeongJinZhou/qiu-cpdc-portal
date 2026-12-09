<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

use PDO;

/**
 * One internship with the people around it: the student (name, matric, faculty, programme), the industry supervisor
 * on record and the university supervisor CPDC assigned. Shared by the report duty form, the visit and the emails.
 *
 * @phpstan-type Internship array{id: int, organisation_id: int, student_id: int, company: string,
 *     company_address_1: string|null, company_address_2: string|null, company_address_3: string|null,
 *     company_postcode: string|null, company_state: string|null, company_country: string|null, start_date: string,
 *     end_date: string, roles_responsibilities: string|null, supervisor_name: string, supervisor_email: string,
 *     supervisor_phone: string|null, uni_supervisor_id: int|null, placement_submitted_at: string|null,
 *     student_name: string, student_email: string|null, matric_no: string|null, faculty: string|null,
 *     programme: string|null, uni_supervisor_name: string|null, uni_supervisor_email: string|null}
 */
final class Internships
{
    public const COLUMNS = 'i.id, i.organisation_id, i.student_id, i.company, i.company_address_1,'
        . ' i.company_address_2, i.company_address_3, i.company_postcode, i.company_state, i.company_country,'
        . ' i.start_date, i.end_date, i.roles_responsibilities, i.supervisor_name, i.supervisor_email,'
        . ' i.supervisor_phone, i.uni_supervisor_id, i.placement_submitted_at, u.display_name AS student_name,'
        . ' u.email AS student_email, u.matric_no, COALESCE(p.faculty, u.department) AS faculty, p.programme,'
        . ' s.display_name AS uni_supervisor_name, s.email AS uni_supervisor_email';
    public const FROM = ' FROM internship i JOIN `user` u ON u.id = i.student_id'
        . ' LEFT JOIN career_profile p ON p.user_id = u.id LEFT JOIN `user` s ON s.id = i.uni_supervisor_id';
    public const SELECT = 'SELECT ' . self::COLUMNS . self::FROM;

    /** @return Internship|null */
    public static function find(PDO $pdo, int $org, int $id, bool $lock = false): ?array
    {
        $lockSql = $lock ? ' FOR UPDATE' : '';
        $stmt = $pdo->prepare(self::SELECT . ' WHERE i.id = ? AND i.organisation_id = ?' . $lockSql);
        $stmt->execute([$id, $org]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::shape($row) : null;
    }

    /**
     * @param array<string, mixed> $row a row of SELECT (extra columns are kept)
     * @return Internship
     */
    public static function shape(array $row): array
    {
        foreach (['id', 'organisation_id', 'student_id'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        $row['uni_supervisor_id'] = $row['uni_supervisor_id'] === null ? null : (int) $row['uni_supervisor_id'];

        /** @var Internship $row */
        return $row;
    }

    /**
     * The company address on one line: address lines, postcode with state, country.
     *
     * @param array<string, mixed> $i
     */
    public static function address(array $i): string
    {
        $place = trim(((string) ($i['company_postcode'] ?? '')) . ' ' . ((string) ($i['company_state'] ?? '')));
        $parts = [$i['company_address_1'] ?? null, $i['company_address_2'] ?? null, $i['company_address_3'] ?? null,
            $place, $i['company_country'] ?? null];

        return implode(', ', array_filter(
            array_map(static fn (mixed $p): string => trim((string) $p), $parts),
            static fn (string $p): bool => $p !== ''
        ));
    }

    /** A Y-m-d date moved by whole days (negative = earlier). */
    public static function addDays(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date . ' 00:00:00', new \DateTimeZone('UTC')))
            ->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    /** "4 Jan 2027" */
    public static function dateText(string $date): string
    {
        return gmdate('j M Y', (int) strtotime(substr($date, 0, 10) . ' UTC'));
    }
}
