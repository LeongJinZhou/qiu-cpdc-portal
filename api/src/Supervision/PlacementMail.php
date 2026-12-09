<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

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
 * - once per university supervisor, a note to the student naming them.
 *
 * @phpstan-import-type Internship from Internships
 */
final class PlacementMail
{
    private int $sent = 0;
    private int $failed = 0;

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
            error_log('placement mail: run failed: ' . $e->getMessage());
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
        foreach ($this->reportDutyDue($internshipId) as $i) {
            if ($this->sent >= $max) {
                break;
            }
            $this->attempt(fn () => $this->service()->sendLink($i, $this->settings->int('report_duty_link_days')));
        }
        foreach ($this->visitsDue($internshipId) as [$i, $dueOn, $overdue, $noticeSent]) {
            if ($this->sent >= $max) {
                break;
            }
            $this->visitEmails($i, $dueOn, $overdue, $noticeSent);
        }
        foreach ($this->studentsToTell($internshipId) as $i) {
            if ($this->sent >= $max) {
                break;
            }
            $this->attempt(function () use ($i): void {
                $this->remember($i, 'student_notice');
                [$subject, $text] = MailText::supervisorForStudent($i, $this->appUrl);
                $this->mailer->send((string) $i['student_email'], $subject, $text);
            });
        }

        return ['sent' => $this->sent, 'failed' => $this->failed];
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
            . " AND m.kind = 'student_notice')"
            . ($only === null ? '' : ' AND i.id = ?')
            . ' ORDER BY i.start_date, i.id LIMIT 500'
        );
        $stmt->execute(array_merge([$this->org, $this->today()], $only === null ? [] : [$only]));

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
        $from = Internships::addDays($today, -$this->settings->int('report_duty_offset_days'));
        $stmt = $this->pdo->prepare(
            'SELECT ' . Internships::COLUMNS . ', (SELECT COUNT(*) FROM report_duty_link l WHERE l.internship_id = i.id'
            . ' AND l.supervisor_email = i.supervisor_email) AS sent,'
            . ' (SELECT MAX(l.created_at) FROM report_duty_link l WHERE l.internship_id = i.id'
            . ' AND l.supervisor_email = i.supervisor_email) AS last_sent' . Internships::FROM
            . ' WHERE i.organisation_id = ? AND i.placement_submitted_at IS NOT NULL AND i.start_date <= ?'
            . ' AND i.end_date >= ? AND NOT EXISTS (SELECT 1 FROM report_duty r WHERE r.internship_id = i.id)'
            . ($only === null ? '' : ' AND i.id = ?')
            . ' ORDER BY i.start_date, i.id LIMIT 500'
        );
        $stmt->execute(array_merge([$this->org, $from, $today], $only === null ? [] : [$only]));
        $maxEmails = $this->settings->int('report_duty_max_emails');
        $resendAfter = $this->now - $this->settings->int('report_duty_resend_days') * 86400;
        $due = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $last = $row['last_sent'] === null ? null : strtotime($row['last_sent'] . ' UTC');
            if ((int) $row['sent'] < $maxEmails && ($last === null || $last <= $resendAfter)) {
                $due[] = Internships::shape($row);
            }
        }

        return $due;
    }

    /**
     * Interns whose university supervisor should hear about the visit now: [internship, visit day, late?, industry
     * notice already sent?].
     *
     * @return list<array{Internship, string, bool, bool}>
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
            . ($only === null ? '' : ' AND i.id = ?')
            . ' ORDER BY i.start_date, i.id LIMIT 500'
        );
        $stmt->execute(array_merge([$this->org, $latestStart, $today], $only === null ? [] : [$only]));
        $due = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $done = explode(',', (string) $row['reminded']);
            $dueOn = Internships::addDays((string) $row['start_date'], $offset);
            $overdue = $today > $dueOn;
            if (!in_array($overdue ? 'visit_overdue' : 'visit_upcoming', $done, true)) {
                $due[] = [Internships::shape($row), $dueOn, $overdue, in_array('visit_industry_notice', $done, true)];
            }
        }

        return $due;
    }

    /** @param Internship $i */
    private function visitEmails(array $i, string $dueOn, bool $overdue, bool $noticeSent): void
    {
        if (!is_string($i['uni_supervisor_email']) || $i['uni_supervisor_email'] === '') {
            return;
        }
        $this->attempt(function () use ($i, $dueOn, $overdue): void {
            // Late: the "coming up" reminder is past, so it is marked too and never sent after this one.
            foreach ($overdue ? ['visit_overdue', 'visit_upcoming'] : ['visit_upcoming'] as $kind) {
                $this->remember($i, $kind);
            }
            [$subject, $text] = MailText::visitReminder($i, $dueOn, $overdue, $this->appUrl);
            $this->mailer->send((string) $i['uni_supervisor_email'], $subject, $text);
        });
        if (!$noticeSent) {
            $this->attempt(function () use ($i, $dueOn): void {
                $this->remember($i, 'visit_industry_notice');
                [$subject, $text] = MailText::visitNotice($i, $dueOn);
                $this->mailer->send($i['supervisor_email'], $subject, $text);
            });
        }
    }

    /** @param Internship $i */
    private function remember(array $i, string $kind): void
    {
        $this->pdo->prepare(
            'INSERT IGNORE INTO placement_reminder (internship_id, kind, organisation_id, sent_at) VALUES (?, ?, ?, ?)'
        )->execute([$i['id'], $kind, $this->org, gmdate('Y-m-d H:i:s', $this->now)]);
    }

    /**
     * One email in its own transaction: a refused email rolls back its row and the run goes on.
     *
     * @param \Closure(): void $send
     */
    private function attempt(\Closure $send): void
    {
        try {
            Transaction::run($this->pdo, $send);
            $this->sent++;
        } catch (\Throwable $e) {
            $this->failed++;
            error_log('placement mail: not sent: ' . $e->getMessage());
        }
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
