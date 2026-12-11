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
 * else the account's own address. A person who never confirmed is overdue once they have been an alumnus for
 * alumni_job_confirm_days. The sending, its budget and its failure rest belong to Supervision\PlacementMail, which
 * asks for the due list, claims each one in a transaction (mark), then delivers after the commit.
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
            . " AND COALESCE(NULLIF(TRIM(p.personal_email), ''), NULLIF(TRIM(u.email), ''), '') <> ''"
            . " AND COALESCE(p.job_confirmed_at, u.alumni_since, '1970-01-01') < ?"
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
     * Step one, inside the caller's transaction: marks the reminder as sent for one alumnus. The row is locked and
     * the rule read again first: another run may have sent it since the list was read. The email itself goes
     * after the commit (deliver), so a commit that fails cannot leave an email sent and unmarked.
     *
     * @return array{address: string, subject: string, text: string, previous: string|null}|null null when nothing
     *     was left to send; previous is the old mark, which a refused email puts back
     */
    public function claim(int $userId, string $appUrl): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.display_name, COALESCE(NULLIF(TRIM(p.personal_email), \'\'), NULLIF(TRIM(u.email), \'\'))'
            . ' AS address, p.job_confirmed_at, p.job_reminder_sent_at, p.job_reminder_failed_at, u.alumni_since'
            . ' FROM `user` u'
            . ' LEFT JOIN career_profile p ON p.user_id = u.id'
            . " WHERE u.id = ? AND u.organisation_id = ? AND u.role = 'alumni' AND u.active = 1 FOR UPDATE"
        );
        $stmt->execute([$userId, $this->org]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_string($row['address']) || $row['address'] === '' || !$this->overdue($row)) {
            return null;
        }
        [$subject, $text] = MailText::alumniJobConfirmation((string) $row['display_name'], $appUrl);
        $this->pdo->prepare(
            'INSERT INTO career_profile (user_id, organisation_id, job_reminder_sent_at) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE job_reminder_sent_at = VALUES(job_reminder_sent_at)'
        )->execute([$userId, $this->org, gmdate('Y-m-d H:i:s', $this->now)]);

        return [
            'address' => $row['address'], 'subject' => $subject, 'text' => $text,
            'previous' => is_string($row['job_reminder_sent_at']) ? $row['job_reminder_sent_at'] : null,
        ];
    }

    /**
     * Step two, after the commit: sends the email of a claim.
     *
     * @param array{address: string, subject: string, text: string, previous: string|null} $claim
     */
    public function deliver(array $claim, Mailer $mailer): void
    {
        $mailer->send($claim['address'], $claim['subject'], $claim['text']);
    }

    /**
     * A refused email: this alumnus rests for a day, and the mark of the claim is put back so the failed email
     * does not count as sent.
     *
     * @param array{address: string, subject: string, text: string, previous: string|null}|null $claim
     */
    public function rest(int $userId, ?array $claim): void
    {
        $now = gmdate('Y-m-d H:i:s', $this->now);
        // One statement: the rest and the put-back of the mark happen together or not at all. The mark is only put
        // back while it is still the claim's own (another run may have changed it).
        $this->pdo->prepare(
            'INSERT INTO career_profile (user_id, organisation_id, job_reminder_failed_at) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE job_reminder_failed_at = VALUES(job_reminder_failed_at),'
            . ' job_reminder_sent_at = IF(? = 1 AND job_reminder_sent_at = ?, ?, job_reminder_sent_at)'
        )->execute([$userId, $this->org, $now, $claim === null ? 0 : 1, $now, $claim['previous'] ?? null]);
    }

    /** @param array<string, mixed> $row */
    private function overdue(array $row): bool
    {
        // Never confirmed: the clock starts when they became an alumnus (no date known: overdue).
        $since = $row['job_confirmed_at'] ?? $row['alumni_since'];
        $confirmed = is_string($since) ? strtotime($since . ' UTC') : null;
        $reminded = is_string($row['job_reminder_sent_at']) ? strtotime($row['job_reminder_sent_at'] . ' UTC') : null;
        $failed = is_string($row['job_reminder_failed_at']) ? strtotime($row['job_reminder_failed_at'] . ' UTC') : null;

        return ($confirmed === null || $confirmed < $this->now - $this->confirmDays * 86400)
            && ($reminded === null || $reminded <= $this->now - $this->repeatDays * 86400)
            && ($failed === null || $failed <= $this->now - self::REST_SECONDS);
    }

    private function ago(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', $this->now - $seconds);
    }
}
