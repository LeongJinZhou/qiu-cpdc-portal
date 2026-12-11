<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

use Cpdc\Alumni\JobReminders;
use Cpdc\App;
use Cpdc\Db\Transaction;
use Cpdc\Logbook\Mail\Mailer;
use Cpdc\Logbook\Mail\Mailers;
use Cpdc\Logbook\Weeks;
use Cpdc\Settings\Settings;
use PDO;

/**
 * The placement emails that fall due by date, with no cron (the founder's rule): a normal signed-in request claims
 * a run at most every reminder_sweep_minutes (claim()), and CPDC can run it by hand. Each run sends at most a few
 * emails, oldest start date first, so no request waits long.
 *
 * Due emails, counted in days from the internship start date (Malaysia time), only while the internship runs:
 * - report duty link to the industry supervisor from report_duty_offset_days, again every report_duty_resend_days
 *   until signed, at most report_duty_max_emails per supervisor address;
 * - visit reminder to the university supervisor from visit_reminder_days_before the visit day (start +
 *   visit_offset_days), with a notice to the industry supervisor; one more once the visit is late;
 * - once per university supervisor, a note to the student naming them;
 * - to an alumnus whose job confirmation is overdue, a reminder to confirm it (Alumni\JobReminders), repeated at
 *   most every alumni_job_reminder_days. Not part of a run for one internship (the placement form's own save).
 *
 * @phpstan-import-type Internship from Internships
 */
final class PlacementMail
{
    /**
     * An internship whose email was refused rests for a day (a 'send_failed' row), so a bad address never holds
     * the head of the queue and blocks the interns behind it.
     */
    private const NOT_RESTING = " AND NOT EXISTS (SELECT 1 FROM placement_reminder f WHERE f.internship_id = i.id"
        . " AND f.kind = 'send_failed' AND f.sent_at > ?)";
    private const REST_SECONDS = 86400;

    private int $sent = 0;
    private int $failed = 0;
    private int $max = 0;

    /** @param int $now unix time (the App clock) */
    public function __construct(
        private readonly PDO $pdo,
        private readonly Mailer $mailer,
        private readonly string $appUrl,
        private readonly int $now,
        private readonly Settings $settings,
        private readonly int $org
    ) {
    }

    public static function fromApp(App $app, int $org): self
    {
        return new self(
            $app->pdo(),
            Mailers::fromEnv($app->storageDir),
            $app->appUrl,
            $app->now(),
            $app->settings($org),
            $org
        );
    }

    /**
     * Called after a signed-in page load: sends the due emails when this organisation's turn has come. Never throws:
     * the page the person asked for must not fail because of an email.
     */
    public static function whenDue(App $app, int $org): void
    {
        try {
            $settings = $app->settings($org);
            if (self::claim($app->pdo(), $org, $app->now(), $settings->int('reminder_sweep_minutes'))) {
                self::fromApp($app, $org)->run($settings->int('reminder_sweep_max_emails'));
            }
        } catch (\Throwable $e) {
            error_log('placement mail: run failed (' . $e::class . ')');
        }
    }

    /** Takes this organisation's turn to run, if the last run is old enough. One UPDATE: two requests never both win. */
    public static function claim(PDO $pdo, int $org, int $now, int $minutes): bool
    {
        $stmt = $pdo->prepare('UPDATE mail_sweep SET last_run_at = ? WHERE organisation_id = ? AND last_run_at <= ?');
        $stmt->execute([gmdate('Y-m-d H:i:s', $now), $org, gmdate('Y-m-d H:i:s', $now - $minutes * 60)]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Sends due emails, at most $max, optionally for one internship only.
     *
     * @return array{sent: int, failed: int}
     */
    public function run(int $max, ?int $internshipId = null): array
    {
        $this->sent = 0;
        $this->failed = 0;
        $this->max = $max;
        foreach ($this->reportDutyDue($internshipId) as $i) {
            if ($this->full()) {
                break;
            }
            $this->attempt($i['id'], function () use ($i): bool {
                // Another run may have sent it since the list was read: lock the internship and look again.
                $fresh = Internships::find($this->pdo, $this->org, $i['id'], true);
                if ($fresh === null || !$this->linkStillDue($fresh)) {
                    return false;
                }
                $this->service()->sendLink($fresh, $this->settings->int('report_duty_link_days'));

                return true;
            });
        }
        foreach ($this->visitsDue($internshipId) as [$i, $dueOn, $overdue, $reminderDue, $noticeSent]) {
            if ($this->full()) {
                break;
            }
            $this->visitEmails($i, $dueOn, $overdue, $reminderDue, $noticeSent);
        }
        foreach ($this->studentsToTell($internshipId) as $i) {
            if ($this->full()) {
                break;
            }
            $this->attempt($i['id'], function () use ($i): bool {
                if (!$this->remember($i, 'student_notice')) {
                    return false;
                }
                [$subject, $text] = MailText::supervisorForStudent($i, $this->appUrl);
                $this->mailer->send((string) $i['student_email'], $subject, $text);

                return true;
            });
        }
        if ($internshipId === null) { // part B: alumni whose job confirmation is overdue, last in the queue
            $reminders = new JobReminders(
                $this->pdo,
                $this->org,
                $this->now,
                $this->settings->int('alumni_job_confirm_days'),
                $this->settings->int('alumni_job_reminder_days')
            );
            foreach ($reminders->due($this->max) as $alumnusId) {
                $this->remindAlumnus($reminders, $alumnusId);
            }
        }

        return ['sent' => $this->sent, 'failed' => $this->failed];
    }

    /**
     * One alumni reminder: marked inside a transaction, sent after the commit, so a commit that fails cannot email
     * twice. A refused email puts the mark back and rests the alumnus for a day.
     */
    private function remindAlumnus(JobReminders $reminders, int $alumnusId): void
    {
        if ($this->full()) {
            return;
        }
        $claim = null;
        try {
            $claim = Transaction::run($this->pdo, fn (): ?array => $reminders->claim($alumnusId, $this->appUrl));
            if ($claim === null) {
                return;
            }
            $reminders->deliver($claim, $this->mailer);
            $this->sent++;
        } catch (\Throwable $e) {
            $this->failed++;
            error_log("placement mail: one email for alumnus $alumnusId not sent (" . $e::class . ')');
            try {
                $reminders->rest($alumnusId, $claim);
            } catch (\Throwable $restFailure) { // the run goes on to the next alumnus; no address in the log
                error_log("placement mail: the rest of alumnus $alumnusId was not saved (" . $restFailure::class . ')');
            }
        }
    }

    /**
     * Interns not yet told who their university supervisor is.
     *
     * @return list<Internship>
     */
    private function studentsToTell(?int $only): array
    {
        $stmt = $this->pdo->prepare(
            Internships::SELECT . ' WHERE i.organisation_id = ? AND i.uni_supervisor_id IS NOT NULL'
            . " AND i.end_date >= ? AND u.email IS NOT NULL AND u.email <> ''"
            . ' AND NOT EXISTS (SELECT 1 FROM placement_reminder m WHERE m.internship_id = i.id'
            . " AND m.kind = 'student_notice')" . self::NOT_RESTING
            . ($only === null ? '' : ' AND i.id = ?')
            . ' ORDER BY i.start_date, i.id LIMIT 500'
        );
        $stmt->execute(array_merge([$this->org, $this->today(), $this->restSince()], $only === null ? [] : [$only]));

        return array_values(array_map(Internships::shape(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Interns whose industry supervisor should get the report duty link now.
     *
     * @return list<Internship>
     */
    private function reportDutyDue(?int $only): array
    {
        $today = $this->today();
        // Never before the start day, even for an older stored value below today's minimum of 0.
        $from = Internships::addDays($today, -max(0, $this->settings->int('report_duty_offset_days')));
        $stmt = $this->pdo->prepare(
            'SELECT ' . Internships::COLUMNS . ', (SELECT COUNT(*) FROM report_duty_link l WHERE l.internship_id = i.id'
            . ' AND l.supervisor_email = i.supervisor_email) AS sent,'
            . ' (SELECT MAX(l.created_at) FROM report_duty_link l WHERE l.internship_id = i.id'
            . ' AND l.supervisor_email = i.supervisor_email) AS last_sent,'
            . ' (SELECT COUNT(*) FROM report_duty_link l WHERE l.internship_id = i.id) AS total' . Internships::FROM
            . ' WHERE i.organisation_id = ? AND i.placement_submitted_at IS NOT NULL AND i.start_date <= ?'
            . ' AND i.end_date >= ? AND NOT EXISTS (SELECT 1 FROM report_duty r WHERE r.internship_id = i.id)'
            . self::NOT_RESTING
            . ($only === null ? '' : ' AND i.id = ?')
            // Filter before the LIMIT, so interns already at the limit never crowd out the ones still due.
            . ' HAVING sent < ? AND total < ? AND (last_sent IS NULL OR last_sent <= ?)'
            . ' ORDER BY i.start_date, i.id LIMIT 500'
        );
        $stmt->execute(array_merge([$this->org, $from, $today, $this->restSince()], $only === null ? [] : [$only], [
            $this->settings->int('report_duty_max_emails'),
            2 * $this->settings->int('report_duty_max_emails'),
            gmdate('Y-m-d H:i:s', $this->now - $this->settings->int('report_duty_resend_days') * 86400),
        ]));

        return array_values(array_map(Internships::shape(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * The same rule, read again under the internship's row lock just before sending: still not signed, and the
     * limits still allow a link. Every address together gets at most twice report_duty_max_emails, so changing the
     * supervisor email over and over cannot turn the portal into a mail cannon.
     *
     * @param Internship $i
     */
    private function linkStillDue(array $i): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT (SELECT COUNT(*) FROM report_duty r WHERE r.internship_id = ?) AS signed,'
            . ' COUNT(*) AS total, SUM(l.supervisor_email = ?) AS sent,'
            . ' MAX(CASE WHEN l.supervisor_email = ? THEN l.created_at END) AS last_sent'
            . ' FROM report_duty_link l WHERE l.internship_id = ?'
        );
        $stmt->execute([$i['id'], $i['supervisor_email'], $i['supervisor_email'], $i['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) $row['signed'] > 0) {
            return false;
        }
        if ((int) $row['total'] >= 2 * $this->settings->int('report_duty_max_emails')) {
            return false;
        }

        return $this->linkDueBy((int) $row['sent'], $row['last_sent'] === null ? null : (string) $row['last_sent']);
    }

    /** Under the per-address limit and the resend gap passed. $lastSent is a UTC database time. */
    private function linkDueBy(int $sent, ?string $lastSent): bool
    {
        $last = $lastSent === null ? null : strtotime($lastSent . ' UTC');
        $resendAfter = $this->now - $this->settings->int('report_duty_resend_days') * 86400;

        return $sent < $this->settings->int('report_duty_max_emails') && ($last === null || $last <= $resendAfter);
    }

    /**
     * Interns with a visit email due now: [internship, visit day, late?, university supervisor reminder due?,
     * industry notice already sent?]. The notice goes again to a new industry supervisor even when the university
     * supervisor was already reminded.
     *
     * @return list<array{Internship, string, bool, bool, bool}>
     */
    private function visitsDue(?int $only): array
    {
        $today = $this->today();
        $offset = $this->settings->int('visit_offset_days');
        $latestStart = Internships::addDays($today, $this->settings->int('visit_reminder_days_before') - $offset);
        $stmt = $this->pdo->prepare(
            'SELECT ' . Internships::COLUMNS . ', (SELECT GROUP_CONCAT(m.kind) FROM placement_reminder m'
            . ' WHERE m.internship_id = i.id) AS reminded' . Internships::FROM
            . ' WHERE i.organisation_id = ? AND i.placement_submitted_at IS NOT NULL'
            . ' AND i.uni_supervisor_id IS NOT NULL AND i.start_date <= ? AND i.end_date >= ?'
            . ' AND NOT EXISTS (SELECT 1 FROM supervisor_visit v WHERE v.internship_id = i.id)'
            // Nothing left to send: left out before the LIMIT (late = visit day before today).
            . ' AND ((NOT EXISTS (SELECT 1 FROM placement_reminder m WHERE m.internship_id = i.id'
            . " AND m.kind = 'visit_overdue')"
            . ' AND (i.start_date < ? OR NOT EXISTS (SELECT 1 FROM placement_reminder m WHERE m.internship_id = i.id'
            . " AND m.kind = 'visit_upcoming')))"
            . ' OR NOT EXISTS (SELECT 1 FROM placement_reminder m WHERE m.internship_id = i.id'
            . " AND m.kind = 'visit_industry_notice'))" . self::NOT_RESTING
            . ($only === null ? '' : ' AND i.id = ?')
            . ' ORDER BY i.start_date, i.id LIMIT 500'
        );
        $stmt->execute(array_merge(
            [$this->org, $latestStart, $today, Internships::addDays($today, -$offset), $this->restSince()],
            $only === null ? [] : [$only]
        ));
        $due = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $done = explode(',', (string) $row['reminded']);
            $dueOn = Internships::addDays((string) $row['start_date'], $offset);
            $overdue = $today > $dueOn;
            $reminderDue = !in_array($overdue ? 'visit_overdue' : 'visit_upcoming', $done, true);
            $noticeSent = in_array('visit_industry_notice', $done, true);
            if ($reminderDue || !$noticeSent) {
                $due[] = [Internships::shape($row), $dueOn, $overdue, $reminderDue, $noticeSent];
            }
        }

        return $due;
    }

    /** @param Internship $i */
    private function visitEmails(array $i, string $dueOn, bool $overdue, bool $reminderDue, bool $noticeSent): void
    {
        $hasEmail = is_string($i['uni_supervisor_email']) && $i['uni_supervisor_email'] !== '';
        if ($reminderDue && $hasEmail) {
            $this->remind($i, $dueOn, $overdue);
        }
        if (!$noticeSent) {
            $this->attempt($i['id'], function () use ($i, $dueOn): bool {
                if (!$this->remember($i, 'visit_industry_notice')) {
                    return false;
                }
                [$subject, $text] = MailText::visitNotice($i, $dueOn);
                $this->mailer->send($i['supervisor_email'], $subject, $text);

                return true;
            });
        }
    }

    /** @param Internship $i */
    private function remind(array $i, string $dueOn, bool $overdue): void
    {
        $this->attempt($i['id'], function () use ($i, $dueOn, $overdue): bool {
            // Late: the "coming up" reminder is past, so it is marked too and never sent after this one.
            if (!$this->remember($i, $overdue ? 'visit_overdue' : 'visit_upcoming')) {
                return false; // another run got there first
            }
            if ($overdue) {
                $this->remember($i, 'visit_upcoming');
            }
            [$subject, $text] = MailText::visitReminder($i, $dueOn, $overdue, $this->appUrl);
            $this->mailer->send((string) $i['uni_supervisor_email'], $subject, $text);

            return true;
        });
    }

    /**
     * Marks one email as sent. False when a row was already there: another run sent it, so this one must not.
     *
     * @param Internship $i
     */
    private function remember(array $i, string $kind): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO placement_reminder (internship_id, kind, organisation_id, sent_at) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$i['id'], $kind, $this->org, gmdate('Y-m-d H:i:s', $this->now)]);

        return $stmt->rowCount() === 1;
    }

    /**
     * One email in its own transaction: a refused email rolls back its row and the run goes on. The work returns
     * false when it found nothing left to send. A failure lets the internship rest (NOT_RESTING), or, for an
     * email that is not about an internship, runs $rest with the id. Logs the id and the error kind only, never
     * an address.
     *
     * @param \Closure(): bool $send
     * @param (\Closure(): mixed)|null $rest what a failure does instead of resting the internship
     */
    private function attempt(int $internshipId, \Closure $send, ?\Closure $rest = null): void
    {
        if ($this->full()) {
            return;
        }
        try {
            if (Transaction::run($this->pdo, $send)) {
                $this->sent++;
            }
        } catch (\Throwable $e) {
            $this->failed++;
            error_log('placement mail: one email for ' . ($rest === null ? 'internship' : 'alumnus')
                . " $internshipId not sent (" . $e::class . ')');
            if ($rest !== null) {
                $rest();

                return;
            }
            $this->pdo->prepare(
                'INSERT INTO placement_reminder (internship_id, kind, organisation_id, sent_at)'
                . " VALUES (?, 'send_failed', ?, ?) ON DUPLICATE KEY UPDATE sent_at = VALUES(sent_at)"
            )->execute([$internshipId, $this->org, gmdate('Y-m-d H:i:s', $this->now)]);
        }
    }

    /** The run's limit counts tries, failed ones too: a dead mail server must not keep one request busy. */
    private function full(): bool
    {
        return $this->sent + $this->failed >= $this->max;
    }

    private function restSince(): string
    {
        return gmdate('Y-m-d H:i:s', $this->now - self::REST_SECONDS);
    }

    private function service(): ReportDutyService
    {
        return new ReportDutyService(
            $this->pdo,
            $this->mailer,
            $this->appUrl,
            $this->now,
            $this->settings->string('display_timezone')
        );
    }

    private function today(): string
    {
        return Weeks::today($this->now, $this->settings->string('display_timezone'));
    }
}
