<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

/**
 * The plain-text emails of the report duty form and the supervisor visit. Each returns [subject, text]. No email
 * holds a student's matric number or the university supervisor's notes.
 *
 * @phpstan-import-type Internship from Internships
 */
final class MailText
{
    private const SIGN_OFF = "\n\nQuest International University\nCareer and Professional Development Centre\n";

    /**
     * To the industry supervisor: sign the report duty notification.
     *
     * @param Internship $i
     * @return array{string, string}
     */
    public static function reportDutyRequest(array $i, string $url, string $expires, bool $reminder): array
    {
        $subject = ($reminder ? 'Reminder: ' : '') . 'Report duty notification for ' . $i['student_name'];

        return [$subject, 'Dear ' . $i['supervisor_name'] . ",\n\n"
            . $i['student_name'] . ' starts industrial training at ' . $i['company'] . ' on '
            . Internships::dateText($i['start_date']) . ".\n\n"
            . 'Please confirm that the student has reported for duty: open this link, check the details, describe the'
            . " student's duties and sign in the box. It takes about two minutes and you do not need an account.\n\n"
            . $url . "\n\n"
            . 'The link works once and until ' . Internships::dateText($expires) . '. The date on the form is set by'
            . ' our server when you sign.' . self::SIGN_OFF];
    }

    /**
     * To the student and the university supervisor: the industry supervisor signed.
     *
     * @param Internship $i
     * @return array{string, string}
     */
    public static function reportDutySigned(array $i, string $reportedOn, string $appUrl, bool $toStudent): array
    {
        $who = $toStudent ? 'You' : $i['student_name'];
        $link = rtrim($appUrl, '/') . ($toStudent ? '/logbook' : '/supervision');

        return ['Report duty signed: ' . $i['student_name'] . ' at ' . $i['company'],
            ($toStudent ? 'Dear ' . $i['student_name'] : 'Dear ' . ($i['uni_supervisor_name'] ?? 'colleague')) . ",\n\n"
            . $i['supervisor_name'] . ' signed the report duty notification. ' . $who . ' reported for duty at '
            . $i['company'] . ' on ' . Internships::dateText($reportedOn) . ".\n\n"
            . 'See the signed form: ' . $link . self::SIGN_OFF];
    }

    /**
     * To the university supervisor: newly assigned students.
     *
     * @param list<Internship> $interns
     * @return array{string, string}
     */
    public static function assigned(string $supervisorName, array $interns, string $appUrl, int $visitOffset): array
    {
        $lines = array_map(static fn (array $i): string => '- ' . $i['student_name'] . ', ' . $i['company']
            . ' (starts ' . Internships::dateText($i['start_date']) . ', visit by '
            . Internships::dateText(Internships::addDays($i['start_date'], $visitOffset)) . ')', $interns);

        return ['You supervise ' . count($interns) . (count($interns) === 1 ? ' intern' : ' interns'),
            "Dear $supervisorName,\n\nCPDC assigned you as university supervisor of:\n" . implode("\n", $lines)
            . "\n\nMeet each industry supervisor about the student's progress by the date shown, then record the"
            . ' visit: ' . rtrim($appUrl, '/') . '/supervision' . self::SIGN_OFF];
    }

    /**
     * To the student: who their university supervisor is.
     *
     * @param Internship $i
     * @return array{string, string}
     */
    public static function supervisorForStudent(array $i, string $appUrl): array
    {
        return ['Your university supervisor: ' . $i['uni_supervisor_name'],
            'Dear ' . $i['student_name'] . ",\n\n" . $i['uni_supervisor_name'] . ' (' . $i['uni_supervisor_email']
            . ') is your university supervisor for your internship at ' . $i['company']
            . ". They will meet your industry supervisor about your progress.\n\n"
            . 'Your placement: ' . rtrim($appUrl, '/') . '/logbook' . self::SIGN_OFF];
    }

    /**
     * To the university supervisor: the visit is coming up, or is late.
     *
     * @param Internship $i
     * @return array{string, string}
     */
    public static function visitReminder(array $i, string $dueOn, bool $overdue, string $appUrl): array
    {
        $phone = $i['supervisor_phone'] !== null && $i['supervisor_phone'] !== '' ? ', ' . $i['supervisor_phone'] : '';

        return [($overdue ? 'Visit overdue: ' : 'Visit due: ') . $i['student_name'] . ' at ' . $i['company'],
            'Dear ' . ($i['uni_supervisor_name'] ?? 'colleague') . ",\n\n"
            . ($overdue ? 'The visit for ' : 'Please meet the industry supervisor of ') . $i['student_name'] . ' at '
            . $i['company'] . ($overdue ? ' was due on ' : ' by ') . Internships::dateText($dueOn) . ".\n\n"
            . 'Industry supervisor: ' . $i['supervisor_name'] . ' (' . $i['supervisor_email'] . $phone . ")\n"
            . 'Company address: ' . Internships::address($i) . "\n\n"
            . 'After the meeting, record it here: ' . rtrim($appUrl, '/') . '/supervision' . self::SIGN_OFF];
    }

    /**
     * To an alumnus: tell us what you do now (their job confirmation is overdue).
     *
     * @return array{string, string}
     */
    public static function alumniJobConfirmation(string $name, string $appUrl): array
    {
        return ['Please confirm what you do now',
            'Dear ' . ($name === '' ? 'alumnus' : $name) . ",\n\n"
            . 'Quest International University keeps in touch with its graduates. Please tell us what you do now: your'
            . " job, your studies, or that you are looking for work. It takes about a minute.\n\n"
            . 'Sign in here and the page asks you: ' . rtrim($appUrl, '/') . "/login\n\n"
            . 'We ask again from time to time while your answer is out of date.' . self::SIGN_OFF];
    }

    /**
     * To the industry supervisor: the university supervisor will be in touch.
     *
     * @param Internship $i
     * @return array{string, string}
     */
    public static function visitNotice(array $i, string $dueOn): array
    {
        return ['University supervisor visit for ' . $i['student_name'],
            'Dear ' . $i['supervisor_name'] . ",\n\n" . $i['uni_supervisor_name'] . ' (' . $i['uni_supervisor_email']
            . '), university supervisor of ' . $i['student_name'] . ', will contact you to talk about the'
            . " student's progress, around " . Internships::dateText($dueOn) . '. Thank you for your time.'
            . self::SIGN_OFF];
    }
}
