<?php

declare(strict_types=1);

namespace Cpdc\Alumni;

use Cpdc\Audit\Audit;
use PDO;

/**
 * A student who told the satisfaction survey that the internship company offered them a job: when they become an
 * alumnus with nothing known about their work, the portal records that they are employed there. It is a first guess
 * from the internship, not their own word: the job_confirmation row says so (source 'internship', no title) and
 * job_confirmed_at stays empty, so the alumnus is still asked to confirm it. Anything the person entered stays.
 */
final class InternshipJob
{
    /**
     * Call inside the transaction that makes the student an alumnus.
     *
     * @param array{id: int, organisation_id: int, ...} $admin
     * @return bool whether the profile was filled in
     */
    public static function record(PDO $pdo, array $admin, int $userId): bool
    {
        $org = $admin['organisation_id'];
        $offer = $pdo->prepare(
            'SELECT i.id, COALESCE(e.name, i.company) AS company FROM internship i'
            . ' JOIN internship_satisfaction s ON s.internship_id = i.id'
            . ' LEFT JOIN employer e ON e.id = i.employer_id'
            . ' WHERE i.student_id = ? AND i.organisation_id = ? AND s.offered_job = 1'
        );
        $offer->execute([$userId, $org]);
        $internship = $offer->fetch(PDO::FETCH_ASSOC);
        if (!is_array($internship)) {
            return false;
        }
        $profile = $pdo->prepare(
            'SELECT employment_status, current_title, current_company FROM career_profile WHERE user_id = ? FOR UPDATE'
        );
        $profile->execute([$userId]);
        $known = $profile->fetch(PDO::FETCH_ASSOC);
        if (!is_array($known) || !self::nothingKnown($known)) {
            return false;
        }
        $company = mb_substr((string) $internship['company'], 0, 200);
        $pdo->prepare(
            "UPDATE career_profile SET employment_status = 'employed', current_company = ?,"
            . ' updated_at = UTC_TIMESTAMP(3) WHERE user_id = ?'
        )->execute([$company, $userId]);
        $pdo->prepare(
            'INSERT INTO job_confirmation (organisation_id, user_id, employment_status, title, company, source,'
            . " confirmed_at) VALUES (?, ?, 'employed', NULL, ?, 'internship', UTC_TIMESTAMP(3))"
        )->execute([$org, $userId, $company]);
        Audit::log($pdo, $admin, 'alumni.job_from_internship', 'user:' . $userId, [
            'internship_id' => (int) $internship['id'], 'company' => $company,
        ]);

        return true;
    }

    /**
     * Nothing about their work is known: the status is unknown and no title or company was typed.
     *
     * @param array<string, mixed> $profile
     */
    private static function nothingKnown(array $profile): bool
    {
        $blank = static fn (mixed $v): bool => $v === null || trim((string) $v) === '';

        return in_array($profile['employment_status'], [null, '', 'unknown'], true)
            && $blank($profile['current_title']) && $blank($profile['current_company']);
    }
}
