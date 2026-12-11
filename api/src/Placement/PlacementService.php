<?php

declare(strict_types=1);

namespace Cpdc\Placement;

use Cpdc\Db\Transaction;
use Cpdc\Http\ApiError;
use Cpdc\Supervision\Internships;
use Cpdc\Supervision\ReportDutyService;
use PDO;

/**
 * The student's own placement (the internship row of the logbook, with the industry visit details), its change
 * history and the satisfaction survey (docs/SPEC.md section 13). Every query is scoped to the student and
 * organisation. Once submitted, a placement changes only with a reason, and each change keeps an old and a new
 * snapshot in internship_change_log.
 *
 * @phpstan-type Student array{id: int, organisation_id: int, email: string|null, ...}
 */
final class PlacementService
{
    private const SURVEY_COLUMNS = 'recommend_juniors, overall_rating, offered_job, feedback, submitted_at, updated_at';

    private const DUPLICATE_KEY = 1062;
    private const DEADLOCK = 1213;

    private readonly EmployerLink $links;

    /** @param int $now unix time (the App clock) */
    public function __construct(private readonly PDO $pdo, private readonly int $now)
    {
        $this->links = new EmployerLink($pdo);
    }

    /**
     * The placement (null before the first save), the survey answer (null until sent) and the change history.
     *
     * The student part comes from the Google directory (matric number, faculty) and the career profile (programme).
     *
     * @return array{student: array<string, string|null>, placement: array<string, mixed>|null,
     *     satisfaction: array<string, mixed>|null, changes: list<array<string, mixed>>, business_natures: list<string>}
     */
    public function mine(int $org, int $studentId): array
    {
        $placement = $this->placement($org, $studentId);
        $id = $placement === null ? null : (int) $placement['id'];
        $student = $this->pdo->prepare(
            'SELECT u.display_name, u.matric_no, COALESCE(p.faculty, u.department) AS faculty, p.programme'
            . ' FROM `user` u LEFT JOIN career_profile p ON p.user_id = u.id WHERE u.id = ? AND u.organisation_id = ?'
        );
        $student->execute([$studentId, $org]);
        $row = $student->fetch(PDO::FETCH_ASSOC);

        return [
            'student' => is_array($row) ? self::texts($row) : [],
            'placement' => $placement,
            'satisfaction' => $id === null ? null : $this->survey($id),
            'changes' => $id === null ? [] : $this->changes($id),
            'business_natures' => BusinessNature::ALL,
        ];
    }

    /**
     * Whether the student still owes the post-internship satisfaction survey: null while there is nothing to ask
     * (no internship, or it has not ended yet), true once it ended without an answer, false once answered.
     *
     * @param string $today the Malaysia date (Weeks::today)
     */
    public function satisfactionDue(int $org, int $studentId, string $today): ?bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT i.end_date, s.id AS answered FROM internship i'
            . ' LEFT JOIN internship_satisfaction s ON s.internship_id = i.id'
            . ' WHERE i.student_id = ? AND i.organisation_id = ?'
        );
        $stmt->execute([$studentId, $org]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (string) $row['end_date'] > $today) {
            return null;
        }

        return $row['answered'] === null;
    }

    /**
     * Saves the placement form. The first save (or the first full form on an internship from the short logbook form)
     * marks it submitted; later saves need a change reason and are logged. A new supervisor email voids the
     * supervisor links not yet used, as in the logbook.
     *
     * @param Student $student
     * @param array<string, mixed> $body validated placement.save.json
     * @return array<string, mixed> as mine()
     */
    public function save(array $student, array $body): array
    {
        $new = PlacementForm::fromBody($body, $student['email']);
        $reason = $body['change_reason'] ?? null;
        $remarks = trim((string) ($body['remarks'] ?? ''));
        $programme = trim((string) $body['programme']);
        $org = $student['organisation_id'];
        $id = $student['id'];
        ReportDutyService::assertNotStudentsOwn($this->pdo, $id, (string) $new['supervisor_email']);

        try {
            Transaction::run($this->pdo, fn () => $this->write($org, $id, $new, $body, $reason, $remarks, $programme));
        } catch (\PDOException $e) {
            // Two first saves at once: the other one inserted the row (duplicate key) or both waited on its lock
            // (deadlock). The student's data is safe in that save; ask them to look again, never a 500.
            if (in_array($e->errorInfo[1] ?? 0, [self::DUPLICATE_KEY, self::DEADLOCK], true)) {
                throw new ApiError(
                    409,
                    'PLACEMENT_BUSY',
                    'Your placement was just saved from another window. Reload the page and check it.'
                );
            }
            throw $e;
        }

        return $this->mine($org, $id);
    }

    /**
     * The writes of save(), in the caller's transaction.
     *
     * @param array<string, string|int|null> $new
     * @param array<string, mixed> $body
     */
    private function write(
        int $org,
        int $id,
        array $new,
        array $body,
        mixed $reason,
        string $remarks,
        string $programme
    ): void {
        // The programme lives on the career profile (one place for it); it is not part of the placement history.
        $this->pdo->prepare(
            'INSERT INTO career_profile (user_id, organisation_id, programme) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE programme = VALUES(programme), updated_at = UTC_TIMESTAMP(3)'
        )->execute([$id, $org, mb_substr($programme, 0, 200)]);
        $old = $this->placement($org, $id, true);
        $employer = $this->employer($org, $body, $new, $old);
        $employerId = $employer['id'] ?? null;
        if ($employer !== null) {
            $new['company'] = $employer['name']; // the list's spelling
        }
        if ($old === null) {
            $columns = implode(', ', PlacementForm::FIELDS);
            $marks = implode(', ', array_fill(0, count(PlacementForm::FIELDS), '?'));
            $this->pdo->prepare(
                "INSERT INTO internship (organisation_id, student_id, employer_id, $columns, placement_submitted_at)"
                . " VALUES (?, ?, ?, $marks, ?)"
            )->execute([$org, $id, $employerId, ...array_values($new), $this->dbNow()]);

            return;
        }
        $before = PlacementForm::fromRow($old);
        $submitted = $old['placement_submitted_at'] !== null;
        if ($submitted && !in_array($reason, PlacementForm::CHANGE_REASONS, true)) {
            throw ApiError::validation('change_reason', 'Choose why you are changing your placement.');
        }
        if ($submitted && PlacementForm::changed($before, $new) === []) {
            if ($old['employer_id'] !== $employerId) { // only the link changed: it is not part of the history
                $this->pdo->prepare(
                    'UPDATE internship SET employer_id = ?, updated_at = UTC_TIMESTAMP(3)'
                    . ' WHERE id = ? AND student_id = ?'
                )->execute([$employerId, $old['id'], $id]);
            }

            return; // nothing else changed: no history row
        }
        $set = implode(', ', array_map(static fn (string $f): string => "$f = ?", PlacementForm::FIELDS));
        $this->pdo->prepare(
            "UPDATE internship SET $set, employer_id = ?,"
            . ' placement_submitted_at = COALESCE(placement_submitted_at, ?),'
            . ' updated_at = UTC_TIMESTAMP(3) WHERE id = ? AND student_id = ?'
        )->execute([...array_values($new), $employerId, $this->dbNow(), $old['id'], $id]);
        if ($submitted) {
            $this->pdo->prepare(
                'INSERT INTO internship_change_log (organisation_id, internship_id, user_id, change_reason,'
                . ' remarks, old_snapshot, new_snapshot, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$org, $old['id'], $id, $reason, $remarks === '' ? null : mb_substr($remarks, 0, 1000),
                json_encode($before, JSON_THROW_ON_ERROR), json_encode($new, JSON_THROW_ON_ERROR),
                $this->dbNow()]);
        }
        if ($before['supervisor_email'] !== $new['supervisor_email']) {
            ReportDutyService::supervisorChanged($this->pdo, (int) $old['id'], $this->now);
        }
    }

    /**
     * The employer this save links the placement to, or null for typed text. The body's employer_id wins (null
     * unlinks); without it the old link stays while the company name is the same, so a client that does not know
     * about links never loses one.
     *
     * @param array<string, mixed> $body
     * @param array<string, string|int|null> $new
     * @param array<string, mixed>|null $old
     * @return array{id: int, name: string}|null
     */
    private function employer(int $org, array $body, array $new, ?array $old): ?array
    {
        $asked = $body['employer_id'] ?? null;
        if (is_int($asked)) {
            // The link it already has stays even if CPDC closed that employer since; a new one must be active.
            if ($old === null || $old['employer_id'] !== $asked) {
                return $this->links->pick($org, $asked);
            }

            return $this->keepLink($org, $asked, $old, $new);
        }
        if ($old === null || array_key_exists('employer_id', $body) || !is_int($old['employer_id'])) {
            return null;
        }

        return $this->keepLink($org, $old['employer_id'], $old, $new);
    }

    /**
     * The link a save keeps: the typed company is still the old company text or the linked employer's current name,
     * ignoring case and surrounding spaces. The stored spelling is the old text, or the employer's own, so a change of
     * case alone writes no history row. A company typed over both drops the link.
     *
     * @param array<string, mixed> $old
     * @param array<string, string|int|null> $new
     * @return array{id: int, name: string}|null
     */
    private function keepLink(int $org, int $employerId, array $old, array $new): ?array
    {
        $typed = self::nameKey((string) $new['company']);
        if (self::nameKey((string) $old['company']) === $typed) {
            return ['id' => $employerId, 'name' => (string) $old['company']];
        }
        // Whatever its state: the link a placement already has stays even if CPDC closed that employer since.
        $stmt = $this->pdo->prepare('SELECT name FROM employer WHERE id = ? AND organisation_id = ?');
        $stmt->execute([$employerId, $org]);
        $name = $stmt->fetchColumn();
        if (!is_string($name)) {
            return null;
        }
        $name = mb_substr($name, 0, 200);

        return self::nameKey($name) === $typed ? ['id' => $employerId, 'name' => $name] : null;
    }

    private static function nameKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /**
     * Saves (or changes) the satisfaction survey of the student's own internship. It opens on the internship's end
     * date: before that, a 409 SURVEY_NOT_OPEN (the answer would describe an internship that is not over).
     *
     * @param Student $student
     * @param array<string, mixed> $body validated placement.satisfaction.json
     * @param string $today the Malaysia date (Weeks::today)
     * @return array<string, mixed> as mine()
     */
    public function saveSurvey(array $student, array $body, string $today): array
    {
        $rating = $body['overall_rating'] ?? null;
        if (!is_int($rating) || $rating < 1 || $rating > 5) {
            throw ApiError::validation('overall_rating', 'Rate the internship from 1 (Poor) to 5 (Excellent).');
        }
        $feedback = trim((string) ($body['feedback'] ?? ''));
        $values = [
            ($body['recommend_juniors'] ?? false) === true ? 1 : 0,
            $rating,
            ($body['offered_job'] ?? false) === true ? 1 : 0,
            $feedback === '' ? null : mb_substr($feedback, 0, 2000),
        ];
        $org = $student['organisation_id'];
        $id = $student['id'];
        Transaction::run($this->pdo, function () use ($org, $id, $values, $today): void {
            $placement = $this->placement($org, $id, true)
                ?? throw new ApiError(409, 'NO_INTERNSHIP', 'Add your internship first.');
            if ((string) $placement['end_date'] > $today) {
                throw new ApiError(
                    409,
                    'SURVEY_NOT_OPEN',
                    'The survey opens on ' . Internships::dateText((string) $placement['end_date'])
                    . ', the last day of your internship.'
                );
            }
            $this->pdo->prepare(
                'INSERT INTO internship_satisfaction (organisation_id, internship_id, user_id, recommend_juniors,'
                . ' overall_rating, offered_job, feedback, submitted_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE recommend_juniors = VALUES(recommend_juniors),'
                . ' overall_rating = VALUES(overall_rating), offered_job = VALUES(offered_job),'
                . ' feedback = VALUES(feedback), updated_at = VALUES(updated_at)'
            )->execute([$org, $placement['id'], $id, ...$values, $this->dbNow(), $this->dbNow()]);
        });

        return $this->mine($org, $id);
    }

    /**
     * Companies whose name contains $q, from submitted placements: the newest address of each, at most 8.
     *
     * @return list<array<string, string|null>>
     */
    public function companies(int $org, string $q): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT i.company, i.business_nature, i.company_address_1, i.company_address_2, i.company_address_3,'
            . ' i.company_postcode, i.company_state, i.company_country FROM internship i'
            . ' JOIN (SELECT company, MAX(id) AS id FROM internship WHERE organisation_id = ?'
            . ' AND placement_submitted_at IS NOT NULL AND company LIKE ? GROUP BY company) newest ON newest.id = i.id'
            . ' ORDER BY i.company LIMIT 8'
        );
        $stmt->execute([$org, '%' . addcslashes($q, '%_\\') . '%']);

        return array_values(array_map(self::texts(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string|null> every value as text, NULL kept
     */
    private static function texts(array $row): array
    {
        return array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, $row);
    }

    /** @return array<string, mixed>|null */
    private function placement(int $org, int $studentId, bool $lock = false): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, employer_id, ' . implode(', ', PlacementForm::FIELDS) . ', placement_submitted_at, updated_at,'
            . ' (SELECT e.name FROM employer e WHERE e.id = internship.employer_id'
            . ' AND e.organisation_id = internship.organisation_id) AS employer_name'
            . ' FROM internship WHERE student_id = ? AND organisation_id = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$studentId, $org]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return array_merge(['id' => (int) $row['id']], PlacementForm::fromRow($row), [
            'employer_id' => $row['employer_id'] === null ? null : (int) $row['employer_id'],
            // The linked employer's name on CPDC's list today (the stored company keeps the spelling of the save).
            'employer_name' => $row['employer_name'] === null ? null : (string) $row['employer_name'],
            'has_hr_contact' => (bool) $row['has_hr_contact'],
            'placement_submitted_at' => $row['placement_submitted_at'],
            'updated_at' => $row['updated_at'],
        ]);
    }

    /** @return array<string, mixed>|null */
    private function survey(int $internshipId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SURVEY_COLUMNS . ' FROM internship_satisfaction WHERE internship_id = ?'
        );
        $stmt->execute([$internshipId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::shapeSurvey($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function shapeSurvey(array $row): array
    {
        foreach (['recommend_juniors', 'offered_job'] as $flag) {
            $row[$flag] = (bool) $row[$flag];
        }
        $row['overall_rating'] = (int) $row['overall_rating'];

        return $row;
    }

    /** @return list<array<string, mixed>> the student's own change history, newest first */
    private function changes(int $internshipId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, change_reason, remarks, old_snapshot, new_snapshot, created_at FROM internship_change_log'
            . ' WHERE internship_id = ? ORDER BY created_at DESC, id DESC LIMIT 100'
        );
        $stmt->execute([$internshipId]);

        return array_values(array_map(self::shapeChange(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * A change log row with its snapshots decoded and the names of the fields that changed.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function shapeChange(array $row): array
    {
        $old = json_decode((string) $row['old_snapshot'], true);
        $new = json_decode((string) $row['new_snapshot'], true);
        $old = is_array($old) ? $old : [];
        $new = is_array($new) ? $new : [];
        unset($row['old_snapshot'], $row['new_snapshot']);
        $row['id'] = (int) $row['id'];
        $row['fields'] = array_map(static fn (string $f): array => [
            'field' => $f,
            'old' => $old[$f] ?? null,
            'new' => $new[$f] ?? null,
        ], PlacementForm::changed($old, $new));

        return $row;
    }

    private function dbNow(): string
    {
        return gmdate('Y-m-d H:i:s', $this->now);
    }
}
