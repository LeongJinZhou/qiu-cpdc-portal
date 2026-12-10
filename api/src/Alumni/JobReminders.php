<?php

declare(strict_types=1);

namespace Cpdc\Alumni;

use Cpdc\Logbook\Mail\Mailer;
use Cpdc\Supervision\MailText;
use PDO;

/**
 * The reminder email to an alumnus whose job confirmation is overdue (never confirmed, or older than
 * alumni_job_confirm_days). One email, then at most one more every alumni_job_reminder_days; the time of the last
 * one is career_profile.job_reminder_sent_at. It goes to the personal address (the QIU address closes at graduation),
 * else the account's own address. The sending, its budget and its failure rest belong to Supervision\PlacementMail,
 * which asks for the due list and sends each one through its own attempt().
 */
final class JobReminders
{
    /** A refused email rests for a day. */
    private const REST_SECONDS = 86400;

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $org,
        private readonly int $now,
        private readonly int $confirmDays,
        private readonly int $repeatDays
    ) {
    }

    /**
     * Alumni to remind now, those never reminded first, then the longest ago.
     *
     * @return list<int> user ids
     */
    public function due(int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id FROM `user` u LEFT JOIN career_profile p ON p.user_id = u.id'
            . " WHERE u.organisation_id = ? AND u.role = 'alumni' AND u.active = 1"
            . " AND COALESCE(NULLIF(p.personal_email, ''), u.email, '') <> ''"
            . ' AND (p.job_confirmed_at IS NULL OR p.job_confirmed_at < ?)'
            . ' AND (p.job_reminder_sent_at IS NULL OR p.job_reminder_sent_at <= ?)'
            . ' AND (p.job_reminder_failed_at IS NULL OR p.job_reminder_failed_at <= ?)'
            . ' ORDER BY p.job_reminder_sent_at, u.id LIMIT ' . max(1, $limit)
        );
        $stmt->execute([
            $this->org,
            $this->ago($this->confirmDays * 86400),
            $this->ago($this->repeatDays * 86400),
            $this->ago(self::REST_SECONDS),
        ]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Sends the reminder to one alumnus and marks it, inside the caller's transaction. The row is locked and the
     * rule read again first: another run may have sent it since the list was read.
     *
     * @return bool false when nothing was left to send
     */
    public function send(int $userId, Mailer $mailer, string $appUrl): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.display_name, COALESCE(NULLIF(p.personal_email, \'\'), u.email) AS address,'
            . ' p.job_confirmed_at, p.job_reminder_sent_at FROM `user` u'
            . ' LEFT JOIN career_profile p ON p.user_id = u.id'
            . " WHERE u.id = ? AND u.organisation_id = ? AND u.role = 'alumni' AND u.active = 1 FOR UPDATE"
        );
        $stmt->execute([$userId, $this->org]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_string($row['address']) || $row['address'] === '' || !$this->overdue($row)) {
            return false;
        }
        [$subject, $text] = MailText::alumniJobConfirmation((string) $row['display_name'], $appUrl);
        // Sent first, marked second, both under the row lock: a refused email leaves no mark, and a second run
        // waits for the lock and then finds the mark.
        $mailer->send($row['address'], $subject, $text);
        $this->pdo->prepare(
            'INSERT INTO career_profile (user_id, organisation_id, job_reminder_sent_at) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE job_reminder_sent_at = VALUES(job_reminder_sent_at)'
        )->execute([$userId, $this->org, gmdate('Y-m-d H:i:s', $this->now)]);

        return true;
    }

    /** A refused email: this alumnus rests for a day. Call after the failed send's transaction was rolled back. */
    public function rest(int $userId): void
    {
        $this->pdo->prepare(
            'INSERT INTO career_profile (user_id, organisation_id, job_reminder_failed_at) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE job_reminder_failed_at = VALUES(job_reminder_failed_at)'
        )->execute([$userId, $this->org, gmdate('Y-m-d H:i:s', $this->now)]);
    }

    /** @param array<string, mixed> $row */
    private function overdue(array $row): bool
    {
        $confirmed = is_string($row['job_confirmed_at']) ? strtotime($row['job_confirmed_at'] . ' UTC') : null;
        $reminded = is_string($row['job_reminder_sent_at']) ? strtotime($row['job_reminder_sent_at'] . ' UTC') : null;

        return ($confirmed === null || $confirmed < $this->now - $this->confirmDays * 86400)
            && ($reminded === null || $reminded <= $this->now - $this->repeatDays * 86400);
    }

    private function ago(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', $this->now - $seconds);
    }
}
