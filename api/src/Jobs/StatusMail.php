<?php

declare(strict_types=1);

namespace Cpdc\Jobs;

use Cpdc\Audit\Audit;
use Cpdc\Logbook\Mail\Mailer;
use PDO;

/**
 * Tells a student by email that CPDC moved their application to a new status. Sent after the status change is
 * committed: a failed email never undoes the change. The audit entry records that the email went (or why not),
 * never the address. Withdrawing is the student's own step and is never mailed.
 *
 * @phpstan-type User array{id: int, organisation_id: int, ...}
 */
final class StatusMail
{
    /** What each status means to the student, in one plain sentence. */
    private const MEANING = [
        'submitted' => 'CPDC has put your application back to "Sent".',
        'reviewing' => 'CPDC is reviewing your application.',
        'shortlisted' => 'You are on the shortlist.',
        'interview' => 'CPDC would like you to attend an interview. Watch your email for the details.',
        'offered' => 'The employer has made you an offer.',
        'hired' => 'You are hired. Congratulations.',
        'rejected' => 'The employer did not select your application this time. Other openings are on the portal.',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly Mailer $mailer,
        private readonly string $appUrl
    ) {
    }

    /**
     * @param User $actor the CPDC person who changed the status
     * @return bool true when the email was handed to the mail driver
     */
    public function notify(array $actor, int $applicationId, string $status): bool
    {
        if (!isset(self::MEANING[$status])) {
            return false; // withdrawn, or a status this mail does not know
        }
        $stmt = $this->pdo->prepare(
            'SELECT u.email, u.display_name, j.title, e.name AS employer FROM job_application a'
            . ' JOIN `user` u ON u.id = a.user_id JOIN job_posting j ON j.id = a.job_id'
            . ' JOIN employer e ON e.id = j.employer_id WHERE a.id = ? AND a.organisation_id = ?'
        );
        $stmt->execute([$applicationId, $actor['organisation_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        $email = trim((string) $row['email']);
        $reason = null;
        if ($email === '') {
            $reason = 'no_email';
        } else {
            try {
                $this->mailer->send($email, 'Your application: ' . $row['title'], $this->text($row, $status));
            } catch (\Throwable $e) {
                error_log('application status mail failed (' . $e::class . ')');
                $reason = 'send_failed';
            }
        }
        // The result of the send is settled here, before the audit: an audit that fails cannot unsay a sent email.
        $sent = $reason === null;
        self::audit($this->pdo, $actor, $applicationId, $status, $reason);

        return $sent;
    }

    /**
     * Records whether the email went. A failure to write the record is logged and goes no further.
     *
     * @param User $actor
     * @param string|null $reason null when the email was sent
     */
    public static function audit(PDO $pdo, array $actor, int $applicationId, string $status, ?string $reason): void
    {
        try {
            Audit::log($pdo, $actor, 'application.status_email', 'application:' . $applicationId, [
                'status' => $status,
                'sent' => $reason === null,
            ] + ($reason === null ? [] : ['reason' => $reason]));
        } catch (\Throwable $e) {
            error_log('application status mail audit failed (' . $e::class . ')');
        }
    }

    /** @param array<string, mixed> $row */
    private function text(array $row, string $status): string
    {
        $label = ApplicationStatus::LABEL[$status] ?? $status;

        return 'Dear ' . $row['display_name'] . ",\n\n"
            . 'Your application for ' . $row['title'] . ' at ' . $row['employer'] . ' is now: ' . $label . ".\n"
            . self::MEANING[$status] . "\n\n"
            . 'See all your applications: ' . rtrim($this->appUrl, '/') . "/jobs\n\n"
            . "QIU Career and Professional Development Centre\n";
    }
}
