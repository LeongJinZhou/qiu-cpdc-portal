<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

use Cpdc\Audit\Audit;
use Cpdc\Db\Transaction;
use Cpdc\Http\ApiError;
use Cpdc\Logbook\Mail\Mailer;
use Cpdc\Logbook\ReviewLink;
use Cpdc\Placement\PlacementForm;
use PDO;

/**
 * The writes around supervision: CPDC assigns university supervisors and corrects the industry supervisor on
 * record; a university supervisor records the visit of their own intern. Emails go after the commit, and a failed
 * email never undoes the change.
 *
 * @phpstan-type Actor array{id: int, organisation_id: int, display_name: string, ...}
 * @phpstan-import-type Internship from Internships
 */
final class SupervisionService
{
    public const MAX_ASSIGN = 200;
    /** Emails that name the university supervisor: sent again after a change of supervisor. */
    private const PER_SUPERVISOR = "'visit_upcoming', 'visit_overdue', 'visit_industry_notice', 'student_notice'";

    /** @param int $now unix time (the App clock) */
    public function __construct(
        private readonly PDO $pdo,
        private readonly Mailer $mailer,
        private readonly string $appUrl,
        private readonly int $now,
        private readonly string $today
    ) {
    }

    /**
     * Makes one staff member the university supervisor of these interns (null: nobody). Interns whose supervisor
     * changes get the visit reminders again, addressed to the new one.
     *
     * @param Actor $admin
     * @param list<int> $internshipIds
     * @return int how many interns changed supervisor
     */
    public function assign(array $admin, array $internshipIds, ?int $supervisorId, int $visitOffset): int
    {
        $org = $admin['organisation_id'];
        $ids = array_values(array_unique(array_map('intval', $internshipIds)));
        if ($ids === [] || count($ids) > self::MAX_ASSIGN) {
            throw ApiError::validation('internship_ids', 'Choose 1 to ' . self::MAX_ASSIGN . ' interns.');
        }
        $supervisor = $supervisorId === null ? null : $this->supervisor($org, $supervisorId);

        $changed = Transaction::run($this->pdo, function () use ($admin, $org, $ids, $supervisorId): array {
            $marks = implode(', ', array_fill(0, count($ids), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT id FROM internship WHERE organisation_id = ? AND id IN ($marks)"
                . ' AND NOT (uni_supervisor_id <=> ?) FOR UPDATE'
            );
            $stmt->execute([$org, ...$ids, $supervisorId]);
            $changed = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
            $found = $this->pdo->prepare(
                "SELECT COUNT(*) FROM internship WHERE organisation_id = ? AND id IN ($marks)"
            );
            $found->execute([$org, ...$ids]);
            if ((int) $found->fetchColumn() !== count($ids)) {
                throw new ApiError(404, 'NOT_FOUND', 'Not found.');
            }
            if ($changed === []) {
                return [];
            }
            $marks = implode(', ', array_fill(0, count($changed), '?'));
            $this->pdo->prepare(
                "UPDATE internship SET uni_supervisor_id = ?, updated_at = UTC_TIMESTAMP(3) WHERE id IN ($marks)"
            )->execute([$supervisorId, ...$changed]);
            $this->pdo->prepare(
                'DELETE FROM placement_reminder WHERE kind IN (' . self::PER_SUPERVISOR . ')'
                . " AND internship_id IN ($marks)"
            )->execute($changed);
            Audit::log($this->pdo, $admin, 'placement.assign_supervisor', 'internships', [
                'internship_ids' => $changed,
                'supervisor_id' => $supervisorId,
            ]);

            return $changed;
        });
        if ($supervisor !== null && $changed !== []) {
            $this->notifyAssigned($org, $supervisor, $changed, $visitOffset);
        }

        return count($changed);
    }

    /**
     * CPDC corrects the industry supervisor on record (name, email, phone). Kept in the placement's change history
     * with CPDC as the author. A new email voids the unused logbook and report duty links.
     *
     * @param Actor $admin
     * @param array<string, mixed> $body validated supervision.industry.json
     */
    public function changeIndustrySupervisor(array $admin, int $internshipId, array $body): void
    {
        $org = $admin['organisation_id'];
        $email = strtolower(trim((string) $body['supervisor_email']));
        Transaction::run($this->pdo, function () use ($admin, $org, $internshipId, $body, $email): void {
            $stmt = $this->pdo->prepare(
                'SELECT id, ' . implode(', ', PlacementForm::FIELDS) . ' FROM internship'
                . ' WHERE id = ? AND organisation_id = ? FOR UPDATE'
            );
            $stmt->execute([$internshipId, $org]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new ApiError(404, 'NOT_FOUND', 'Not found.');
            }
            $old = PlacementForm::fromRow($row);
            $new = array_merge($old, [
                'supervisor_name' => trim((string) $body['supervisor_name']),
                'supervisor_email' => $email,
                'supervisor_phone' => trim((string) $body['supervisor_phone']),
            ]);
            if (PlacementForm::changed($old, $new) === []) {
                return;
            }
            $this->pdo->prepare(
                'UPDATE internship SET supervisor_name = ?, supervisor_email = ?, supervisor_phone = ?,'
                . ' updated_at = UTC_TIMESTAMP(3) WHERE id = ?'
            )->execute([$new['supervisor_name'], $email, $new['supervisor_phone'], $internshipId]);
            $remarks = trim((string) ($body['remarks'] ?? ''));
            $this->pdo->prepare(
                'INSERT INTO internship_change_log (organisation_id, internship_id, user_id, change_reason, remarks,'
                . " old_snapshot, new_snapshot, created_at) VALUES (?, ?, ?, 'supervisor_hr_update', ?, ?, ?, ?)"
            )->execute([$org, $internshipId, $admin['id'], mb_substr('Changed by CPDC.'
                . ($remarks === '' ? '' : ' ' . $remarks), 0, 1000), json_encode($old, JSON_THROW_ON_ERROR),
                json_encode($new, JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s', $this->now)]);
            if ($old['supervisor_email'] !== $email) {
                ReviewLink::voidUnused($this->pdo, $internshipId);
                $at = gmdate('Y-m-d H:i:s', $this->now);
                $this->pdo->prepare(
                    'UPDATE report_duty_link SET expires_at = ? WHERE internship_id = ? AND used_at IS NULL'
                    . ' AND expires_at > ?'
                )->execute([$at, $internshipId, $at]);
                $this->pdo->prepare(
                    "DELETE FROM placement_reminder WHERE internship_id = ? AND kind = 'visit_industry_notice'"
                )->execute([$internshipId]);
            }
            Audit::log($this->pdo, $admin, 'placement.industry_supervisor', "internship:$internshipId");
        });
    }

    /**
     * The university supervisor records (or corrects) the visit of their own intern. visited_at is the server time
     * of the first save. Another person's intern is "not found", so ids cannot be probed.
     *
     * @param Actor $supervisor
     * @param array<string, mixed> $body validated visit.save.json
     */
    public function saveVisit(array $supervisor, int $internshipId, array $body): void
    {
        $org = $supervisor['organisation_id'];
        Transaction::run($this->pdo, function () use ($supervisor, $org, $internshipId, $body): void {
            $i = Internships::find($this->pdo, $org, $internshipId, true);
            if ($i === null || $i['uni_supervisor_id'] !== $supervisor['id']) {
                throw new ApiError(404, 'NOT_FOUND', 'Not found.');
            }
            if ($this->today < $i['start_date']) {
                throw new ApiError(409, 'NOT_STARTED', 'The internship starts on '
                    . Internships::dateText($i['start_date']) . '. Record the visit after it starts.');
            }
            $notes = trim((string) ($body['notes'] ?? ''));
            $at = gmdate('Y-m-d H:i:s', $this->now);
            $this->pdo->prepare(
                'INSERT INTO supervisor_visit (organisation_id, internship_id, visitor_id, visitor_name, visit_mode,'
                . ' met_with, student_status, industry_feedback, notes, follow_up, visited_at, updated_at)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE visitor_id = VALUES(visitor_id), visitor_name = VALUES(visitor_name),'
                . ' visit_mode = VALUES(visit_mode), met_with = VALUES(met_with),'
                . ' student_status = VALUES(student_status), industry_feedback = VALUES(industry_feedback),'
                . ' notes = VALUES(notes), follow_up = VALUES(follow_up), updated_at = VALUES(updated_at)'
            )->execute([$org, $internshipId, $supervisor['id'], $supervisor['display_name'], $body['visit_mode'],
                trim((string) $body['met_with']), $body['student_status'], trim((string) $body['industry_feedback']),
                $notes === '' ? null : $notes, ($body['follow_up'] ?? false) === true ? 1 : 0, $at, $at]);
            Audit::log($this->pdo, $supervisor, 'placement.visit_save', "internship:$internshipId");
        });
    }

    /** @return array{id: int, display_name: string, email: string|null} an active staff member of the organisation */
    private function supervisor(int $org, int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, display_name, email FROM `user` WHERE id = ? AND organisation_id = ? AND active = 1"
            . " AND role IN ('staff', 'admin', 'superadmin')"
        );
        $stmt->execute([$id, $org]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw ApiError::validation('supervisor_id', 'Choose a QIU staff member from the list.');
        }

        return ['id' => (int) $row['id'], 'display_name' => (string) $row['display_name'],
            'email' => $row['email'] === null ? null : (string) $row['email']];
    }

    /**
     * @param array{id: int, display_name: string, email: string|null} $supervisor
     * @param list<int> $ids
     */
    private function notifyAssigned(int $org, array $supervisor, array $ids, int $visitOffset): void
    {
        $interns = array_values(array_filter(array_map(
            fn (int $id): ?array => Internships::find($this->pdo, $org, $id),
            $ids
        )));
        // One email to the supervisor now; each student's notice goes with the due emails (PlacementMail), so a
        // bulk assignment never waits on hundreds of emails.
        if (!is_string($supervisor['email']) || $supervisor['email'] === '' || $interns === []) {
            return;
        }
        try {
            [$subject, $text] = MailText::assigned($supervisor['display_name'], $interns, $this->appUrl, $visitOffset);
            $this->mailer->send($supervisor['email'], $subject, $text);
        } catch (\Throwable $e) {
            error_log('supervision: assignment notice not sent: ' . $e->getMessage());
        }
    }
}
