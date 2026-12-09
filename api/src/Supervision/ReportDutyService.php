<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

use Cpdc\Audit\Audit;
use Cpdc\Db\Transaction;
use Cpdc\Http\ApiError;
use Cpdc\Logbook\Mail\Mailer;
use Cpdc\Logbook\ReviewLink;
use Cpdc\Logbook\Weeks;
use PDO;

/**
 * The report duty notification (the paper form "Report Duty Notification"): the industry supervisor confirms the
 * student reported for duty, describes the duties and signs in the browser, through a single-use emailed link. The
 * link holds a 256-bit secret; only its SHA-256 is stored. Dates come from the server clock, never from the form.
 *
 * @phpstan-import-type Internship from Internships
 */
final class ReportDutyService
{
    /** @param int $now unix time (the App clock) */
    public function __construct(
        private readonly PDO $pdo,
        private readonly Mailer $mailer,
        private readonly string $appUrl,
        private readonly int $now,
        private readonly string $timezone
    ) {
    }

    /**
     * The industry supervisor's email changed (by the student or by CPDC): links sent to the old address stop
     * working, and the new supervisor gets the visit notice again. Run inside the change's transaction.
     *
     * @param int $now unix time
     */
    public static function supervisorChanged(PDO $pdo, int $internshipId, int $now): void
    {
        ReviewLink::voidUnused($pdo, $internshipId);
        $at = self::dbTime($now);
        $pdo->prepare(
            'UPDATE report_duty_link SET expires_at = ? WHERE internship_id = ? AND used_at IS NULL AND expires_at > ?'
        )->execute([$at, $internshipId, $at]);
        // A new address gets its own try at once: a failure of the old one no longer holds it back.
        $pdo->prepare(
            'DELETE FROM placement_reminder WHERE internship_id = ?'
            . " AND kind IN ('visit_industry_notice', 'send_failed')"
        )->execute([$internshipId]);
    }

    /**
     * The industry supervisor signs from this address, so it is never one of the student's own (university or
     * personal email): the student could otherwise sign their own form.
     */
    public static function assertNotStudentsOwn(PDO $pdo, int $studentId, string $email): void
    {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM `user` u LEFT JOIN career_profile p ON p.user_id = u.id WHERE u.id = ?'
            . ' AND (LOWER(u.email) = ? OR LOWER(TRIM(p.personal_email)) = ?)'
        );
        $email = strtolower(trim($email));
        $stmt->execute([$studentId, $email, $email]);
        if ($stmt->fetchColumn() !== false) {
            throw ApiError::validation('supervisor_email', 'The supervisor needs their own email address.');
        }
    }

    public static function url(string $appUrl, string $token): string
    {
        return rtrim($appUrl, '/') . '/report-duty/' . $token;
    }

    /**
     * Emails the industry supervisor a new link; earlier unused links stop working (they stay as rows, so the
     * number of emails sent can be counted). Run inside a transaction: if the email cannot be handed over, the new
     * link is rolled back with it.
     *
     * @param Internship $i
     */
    public function sendLink(array $i, int $linkDays): void
    {
        $at = self::dbTime($this->now);
        $this->pdo->prepare(
            'UPDATE report_duty_link SET expires_at = ? WHERE internship_id = ? AND used_at IS NULL AND expires_at > ?'
        )->execute([$at, $i['id'], $at]);
        // "Reminder" only for this address: a new supervisor's first email is not a reminder.
        $count = $this->pdo->prepare(
            'SELECT COUNT(*) FROM report_duty_link WHERE internship_id = ? AND supervisor_email = ?'
        );
        $count->execute([$i['id'], $i['supervisor_email']]);
        $reminder = (int) $count->fetchColumn() > 0;
        $link = ReviewLink::create();
        $expires = $this->now + $linkDays * 86400;
        $this->pdo->prepare(
            'INSERT INTO report_duty_link (organisation_id, internship_id, token_hash, supervisor_email, expires_at,'
            . ' created_at) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$i['organisation_id'], $i['id'], $link['hash'], $i['supervisor_email'], self::dbTime($expires),
            $at]);
        [$subject, $text] = MailText::reportDutyRequest(
            $i,
            self::url($this->appUrl, $link['token']),
            Weeks::today($expires, $this->timezone), // the expiry day in Malaysia time, as the page shows it
            $reminder
        );
        $this->mailer->send($i['supervisor_email'], $subject, $text);
    }

    /**
     * What the industry supervisor sees before signing: the student, the company and the duties on record. The
     * student's email never; the matric number yes (the paper form asks for the Student ID).
     *
     * @return array<string, mixed>
     */
    public function view(string $token): array
    {
        $link = $this->link($token, false);
        $i = Internships::find($this->pdo, (int) $link['organisation_id'], (int) $link['internship_id'])
            ?? throw new \LogicException('link without internship');

        return [
            'student_name' => $i['student_name'],
            'student_matric' => $i['matric_no'],
            'programme' => $i['programme'],
            'faculty' => $i['faculty'],
            'company' => $i['company'],
            'organisation_address' => Internships::address($i),
            'supervisor_name' => $i['supervisor_name'],
            'supervisor_email' => $i['supervisor_email'],
            'supervisor_phone' => $i['supervisor_phone'],
            'duties' => $i['roles_responsibilities'],
            'start_date' => $i['start_date'],
            'today' => $this->today(),
            'expires_at' => (string) $link['expires_at'],
        ];
    }

    /**
     * Signs the form with the link (once). The reporting date is the start date on record when the supervisor
     * confirms it, otherwise today (Malaysia time). Emails the student and the university supervisor after the
     * commit: a failed notice never undoes a signature.
     *
     * @param array<string, mixed> $body validated report-duty.sign.json
     * @return array{student_name: string, company: string, reported_on: string, signed_at: string}
     */
    public function sign(string $token, array $body, ?string $ip): array
    {
        $png = Signature::fromDataUrl((string) $body['signature']);
        $fax = trim((string) ($body['supervisor_fax'] ?? ''));

        [$i, $reportedOn] = Transaction::run($this->pdo, function () use ($token, $body, $png, $fax, $ip): array {
            $link = $this->link($token, true);
            $i = Internships::find($this->pdo, (int) $link['organisation_id'], (int) $link['internship_id'], true)
                ?? throw new \LogicException('link without internship');
            $today = $this->today();
            if ($today < $i['start_date']) {
                throw ApiError::validation('reported_on_start', 'The internship starts on '
                    . Internships::dateText($i['start_date']) . ': sign on the day the student reports.');
            }
            $reportedOn = ($body['reported_on_start'] ?? false) === true ? $i['start_date'] : $today;
            $at = self::dbTime($this->now);
            $this->pdo->prepare('UPDATE report_duty_link SET used_at = ? WHERE id = ?')->execute([$at, $link['id']]);
            $this->pdo->prepare(
                'INSERT INTO report_duty (organisation_id, internship_id, link_id, student_name, student_matric,'
                . ' programme, supervisor_name, supervisor_designation, supervisor_phone, supervisor_fax,'
                . ' supervisor_email, organisation_name, organisation_address, duties, reported_on, signed_at,'
                . ' signed_ip, signature_png, signature_sha256) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,'
                . ' ?, ?, ?, ?)'
            )->execute([$i['organisation_id'], $i['id'], $link['id'], $i['student_name'], $i['matric_no'],
                $i['programme'], trim((string) $body['supervisor_name']),
                trim((string) $body['supervisor_designation']), trim((string) $body['supervisor_phone']),
                $fax === '' ? null : $fax, $i['supervisor_email'],
                $i['company'], mb_substr(Internships::address($i), 0, 800), trim((string) $body['duties']),
                $reportedOn, $at, $ip === null ? null : mb_substr($ip, 0, 45), $png, hash('sha256', $png)]);
            // The supervisor has no account: the row names the link, which holds the address it was sent to.
            Audit::log(
                $this->pdo,
                ['id' => null, 'organisation_id' => $i['organisation_id']],
                'report_duty.sign',
                'internship:' . $i['id'],
                ['link_id' => (int) $link['id']]
            );

            return [$i, $reportedOn];
        });
        $this->notifySigned($i, $reportedOn);

        return ['student_name' => $i['student_name'], 'company' => $i['company'], 'reported_on' => $reportedOn,
            'signed_at' => self::dbTime($this->now)];
    }

    /**
     * The signed form for printing, with the signature as a data URL; null while not signed. The caller checks
     * who may see it.
     *
     * @return array<string, mixed>|null
     */
    public function signed(int $org, int $internshipId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT internship_id, student_name, student_matric, programme, supervisor_name, supervisor_designation,'
            . ' supervisor_phone, supervisor_fax, supervisor_email, organisation_name, organisation_address, duties,'
            . ' reported_on, signed_at, signature_png, signature_sha256 FROM report_duty'
            . ' WHERE internship_id = ? AND organisation_id = ?'
        );
        $stmt->execute([$internshipId, $org]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $row['internship_id'] = (int) $row['internship_id'];
        $row['signature'] = Signature::toDataUrl((string) $row['signature_png']);
        unset($row['signature_png']);

        return $row;
    }

    /**
     * A live link: known, unused, not expired, sent to the supervisor still on record, form not yet signed.
     *
     * @return array<string, mixed>
     */
    private function link(string $token, bool $lock): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT l.id, l.organisation_id, l.internship_id, l.expires_at, l.used_at, l.supervisor_email,'
            . ' i.supervisor_email AS current_email, r.id AS signed FROM report_duty_link l'
            . ' JOIN internship i ON i.id = l.internship_id LEFT JOIN report_duty r ON r.internship_id = i.id'
            . ' WHERE l.token_hash = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([ReviewLink::hash($token)]);
        $link = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link)) {
            throw new ApiError(404, 'LINK_INVALID', 'This link is not valid. Ask the student or CPDC for a new one.');
        }
        if ($link['used_at'] !== null || $link['signed'] !== null) {
            throw new ApiError(410, 'LINK_USED', 'This report duty notification is already signed. Thank you.');
        }
        if (
            strtotime($link['expires_at'] . ' UTC') <= $this->now
            || strcasecmp((string) $link['supervisor_email'], (string) $link['current_email']) !== 0
        ) {
            throw new ApiError(410, 'LINK_EXPIRED', 'This link has expired or was replaced. Use the newest email,'
                . ' or ask CPDC for a new link.');
        }

        return $link;
    }

    /** @param Internship $i */
    private function notifySigned(array $i, string $reportedOn): void
    {
        $to = [];
        if (is_string($i['student_email']) && $i['student_email'] !== '') {
            $to[] = [$i['student_email'], true];
        }
        if (is_string($i['uni_supervisor_email']) && $i['uni_supervisor_email'] !== '') {
            $to[] = [$i['uni_supervisor_email'], false];
        }
        foreach ($to as [$email, $isStudent]) {
            try {
                [$subject, $text] = MailText::reportDutySigned($i, $reportedOn, $this->appUrl, $isStudent);
                $this->mailer->send($email, $subject, $text);
            } catch (\Throwable $e) {
                error_log('report duty: signed notice not sent (' . $e::class . ')');
            }
        }
    }

    private function today(): string
    {
        return Weeks::today($this->now, $this->timezone);
    }

    private static function dbTime(int $unix): string
    {
        return gmdate('Y-m-d H:i:s', $unix);
    }
}
