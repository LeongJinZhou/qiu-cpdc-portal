<?php

declare(strict_types=1);

namespace Cpdc\Placement;

use PDO;

/**
 * A student hired into an internship job gets a draft placement, so the form is half done: the company is the
 * employer, the dates run from today for the job's length (six months when the job names none), the supervisor is
 * empty and the placement is not submitted. The student completes and submits it. A student who already has an
 * internship keeps it untouched, except an earlier draft that was never submitted and has no logbook entries: that
 * one moves to the new employer, company and dates.
 *
 * Runs inside the caller's transaction (the status change), so the hire and the draft commit together.
 */
final class FromHire
{
    public const DEFAULT_MONTHS = 6;

    /**
     * @param string $today the organisation's date, YYYY-MM-DD
     * @return int|null the new (or updated draft) internship id, or null when the student already has one
     */
    public static function ensure(
        PDO $pdo,
        int $org,
        int $studentId,
        int $employerId,
        string $company,
        ?int $durationMonths,
        string $today
    ): ?int {
        $stmt = $pdo->prepare(
            'SELECT id, placement_submitted_at, supervisor_name, supervisor_email, uni_supervisor_id,'
            . ' (SELECT COUNT(*) FROM logbook_entry l WHERE l.internship_id = internship.id) AS entries,'
            . ' (SELECT COUNT(*) FROM internship_satisfaction s WHERE s.internship_id = internship.id) AS surveys'
            . ' FROM internship WHERE student_id = ? AND organisation_id = ? FOR UPDATE'
        );
        $stmt->execute([$studentId, $org]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        $start = new \DateTimeImmutable($today, new \DateTimeZone('UTC'));
        $months = $durationMonths !== null && $durationMonths > 0 ? $durationMonths : self::DEFAULT_MONTHS;
        $end = self::endDate($start, $months);
        if (is_array($existing)) {
            // Only an earlier hire's empty draft is replaced: never submitted, no logbook entry, no satisfaction
            // answer, no supervisor of either kind. Anything the student or CPDC filled in stays as it is.
            $touched = $existing['placement_submitted_at'] !== null
                || (int) $existing['entries'] > 0
                || (int) $existing['surveys'] > 0
                || trim((string) $existing['supervisor_name']) !== ''
                || trim((string) $existing['supervisor_email']) !== ''
                || $existing['uni_supervisor_id'] !== null;
            if ($touched) {
                return null;
            }
            $pdo->prepare(
                'UPDATE internship SET employer_id = ?, company = ?, start_date = ?, end_date = ?,'
                . ' updated_at = UTC_TIMESTAMP(3) WHERE id = ? AND student_id = ?'
            )->execute([
                $employerId, mb_substr($company, 0, 200), $start->format('Y-m-d'), $end->format('Y-m-d'),
                $existing['id'], $studentId,
            ]);

            return (int) $existing['id'];
        }
        try {
            $pdo->prepare(
                'INSERT INTO internship (organisation_id, student_id, employer_id, company, supervisor_name,'
                . " supervisor_email, start_date, end_date) VALUES (?, ?, ?, ?, '', '', ?, ?)"
            )->execute([
                $org, $studentId, $employerId, mb_substr($company, 0, 200),
                $start->format('Y-m-d'), $end->format('Y-m-d'),
            ]);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) { // another request made it first
                return null;
            }
            throw $e;
        }

        return (int) $pdo->lastInsertId();
    }

    /**
     * The last day of a placement that starts on $start and runs $months months: the day before the same date
     * later. When that later month is too short for the date (31 Aug + 6 months), the placement ends on the last
     * day of that month, never in the month after.
     */
    public static function endDate(\DateTimeImmutable $start, int $months): \DateTimeImmutable
    {
        $months = max(1, $months);
        $monthStart = $start->modify('first day of this month')->modify("+$months months");
        $day = (int) $start->format('j');
        if ($day > (int) $monthStart->format('t')) {
            return $monthStart->modify('last day of this month');
        }

        return $monthStart->modify('+' . ($day - 1) . ' days')->modify('-1 day');
    }
}
