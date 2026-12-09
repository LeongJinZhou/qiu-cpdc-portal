<?php

declare(strict_types=1);

namespace Cpdc\Tests\Integration;

use Cpdc\Logbook\Mail\LogMailer;
use Cpdc\Logbook\Mail\Mailer;
use Cpdc\Logbook\Mail\Mailers;
use Cpdc\Settings\Settings;
use Cpdc\Supervision\PlacementMail;
use Cpdc\Tests\FakePng;

/**
 * Report duty notification signed by the industry supervisor through an emailed link, university supervisors
 * assigned by CPDC, their visit records, the due emails and the settings (docs/SPEC.md section 16). The test clock
 * (1_800_000_000) is Friday 15 January 2027, 16:00 in Malaysia.
 */
final class SupervisionTest extends HttpTestCase
{
    use SignsInAs;

    private const DAY = 86400;
    private const PLACEMENT = [
        'programme' => 'Bachelor of Fake Studies',
        'company' => 'Fake Engineering Sdn Bhd',
        'business_nature' => 'Information and communication',
        'company_address_1' => '1 Jalan Fake',
        'company_postcode' => '30000',
        'company_state' => 'Perak',
        'company_country' => 'Malaysia',
        'start_date' => '2027-01-04',
        'end_date' => '2027-03-26',
        'batch_month' => 1,
        'batch_year' => 2027,
        'monthly_allowance_rm' => 800,
        'roles_responsibilities' => 'Build and test internal dashboards.',
        'has_hr_contact' => false,
        'supervisor_name' => 'Fake Supervisor',
        'supervisor_email' => 'supervisor@company.example',
        'supervisor_phone' => '012-345 6789',
    ];
    private const SIGN = [
        'supervisor_name' => 'Fake Supervisor',
        'supervisor_designation' => 'Engineering Manager',
        'supervisor_phone' => '05-123 4567',
        'supervisor_fax' => '',
        'duties' => 'Builds dashboards and tests data pipelines.',
        'reported_on_start' => true,
        'confirm' => true,
    ];
    private const VISIT = [
        'visit_mode' => 'online',
        'met_with' => 'Fake Supervisor',
        'student_status' => 'on_track',
        'industry_feedback' => 'Punctual, learns fast, needs more SQL practice.',
        'notes' => 'Check again in March.',
        'follow_up' => false,
    ];

    /**
     * @param array<string, mixed> $changes
     * @return int internship id
     */
    private function student(array $changes = [], string $persona = 'student'): int
    {
        $this->signInAs($persona, 'student');
        $saved = $this->json('PUT', '/api/placement', $changes + self::PLACEMENT);
        $this->assertSame(200, $saved->status, $saved->body);

        return (int) $this->body($saved)['placement']['id'];
    }

    /** @return list<array{to: string, subject: string, text: string}> */
    private function mails(): array
    {
        return (new LogMailer(Mailers::logFile($this->storage)))->messages();
    }

    /** @return list<array{to: string, subject: string, text: string}> */
    private function mailsTo(string $to): array
    {
        return array_values(array_filter($this->mails(), static fn (array $m): bool => $m['to'] === $to));
    }

    private function lastReportToken(): string
    {
        $mails = $this->mailsTo('supervisor@company.example');
        $last = $mails[count($mails) - 1] ?? null;
        $this->assertNotNull($last, 'no report duty email');
        $this->assertSame(1, preg_match('#/report-duty/([A-Za-z0-9_-]{43})#', $last['text'], $m));

        return (string) ($m[1] ?? '');
    }

    /** @return int the staff member's user id */
    private function staffMember(): int
    {
        return $this->signInAs('staff', 'staff');
    }

    /** CPDC's tracker: how many interns are at this stage. */
    private function stageTotal(string $stage): int
    {
        return (int) $this->body($this->send('GET', '/api/supervision', '', ['stage' => $stage]))['total'];
    }

    /** @return array<mixed> */
    private function sendDue(): array
    {
        $this->signInAs('admin', 'admin');
        $res = $this->json('POST', '/api/supervision/send-due');
        $this->assertSame(200, $res->status, $res->body);

        return $this->body($res);
    }

    public function testAStartedPlacementEmailsTheIndustrySupervisorWhoSignsOnce(): void
    {
        $id = $this->student();
        $mine = $this->body($this->send('GET', '/api/placement'));
        $this->assertSame('Bachelor of Fake Studies', $mine['student']['programme'], 'saved to the career profile');
        $this->assertSame(1, $mine['supervision']['report_duty']['emails']);
        $this->assertNull($mine['supervision']['report_duty']['signed_at']);
        $this->assertNull($mine['supervision']['uni_supervisor']);
        $mail = $this->mailsTo('supervisor@company.example')[0];
        $this->assertStringContainsString('Report duty notification for Fake Student', $mail['subject']);
        $this->assertStringContainsString(self::APP_URL . '/report-duty/', $mail['text']);
        $token = $this->lastReportToken();

        $this->signOutLocally();
        $view = $this->body($this->send('GET', "/api/report-duty/$token"));
        $this->assertSame('Fake Student', $view['student_name']);
        $this->assertSame('Fake Engineering Sdn Bhd', $view['company']);
        $this->assertSame('1 Jalan Fake, 30000 Perak, Malaysia', $view['organisation_address']);
        $this->assertSame('Build and test internal dashboards.', $view['duties']);
        $this->assertSame('2027-01-15', $view['today']);
        $this->assertArrayNotHasKey('student_email', $view);

        $this->refused('POST', "/api/report-duty/$token", self::SIGN + ['signature' => 'data:image/png;base64,'
            . base64_encode('not a png at all, just text')], 400, 'VALIDATION');
        $this->refused('POST', "/api/report-duty/$token", self::SIGN + ['signature' => FakePng::dataUrl(),
            'signed_at' => '2020-01-01'], 400, 'VALIDATION');
        foreach (['supervisor_phone' => '------', 'supervisor_fax' => '12345'] as $field => $bad) {
            $this->refused('POST', "/api/report-duty/$token", [$field => $bad] + self::SIGN
                + ['signature' => FakePng::dataUrl()], 400, 'VALIDATION');
        }
        $signed = $this->json('POST', "/api/report-duty/$token", self::SIGN + ['signature' => FakePng::dataUrl()]);
        $this->assertSame(200, $signed->status, $signed->body);
        $this->assertSame('2027-01-04', $this->body($signed)['reported_on']);
        $this->assertSame('2027-01-15 08:00:00', $this->body($signed)['signed_at'], 'the server clock, not the form');
        $this->assertError($this->send('GET', "/api/report-duty/$token"), 410, 'LINK_USED');
        $this->refused(
            'POST',
            "/api/report-duty/$token",
            self::SIGN + ['signature' => FakePng::dataUrl()],
            410,
            'LINK_USED'
        );
        $this->assertCount(1, $this->mailsTo('student@example.test'), 'the student hears it was signed');
        $this->assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'report_duty.sign' AND actor_id IS NULL"
        ));

        $this->signInAs('student');
        $form = $this->body($this->send('GET', "/api/internships/$id/report-duty"));
        $this->assertSame('Engineering Manager', $form['supervisor_designation']);
        $this->assertSame('Bachelor of Fake Studies', $form['programme']);
        $this->assertSame(FakePng::dataUrl(), $form['signature']);
        $this->assertNull($form['supervisor_fax']);
        $supervision = $this->body($this->send('GET', '/api/placement'))['supervision'];
        $this->assertNotNull($supervision['report_duty']['signed_at']);

        // A later change of the placement never changes what was signed.
        $this->json('PUT', '/api/placement', ['company' => 'Renamed Sdn Bhd', 'change_reason' => 'correction']
            + self::PLACEMENT);
        $this->assertSame('Fake Engineering Sdn Bhd', $this->body($this->send(
            'GET',
            "/api/internships/$id/report-duty"
        ))['organisation_name']);

        $this->signInAs('student-b', 'student');
        $this->assertError($this->send('GET', "/api/internships/$id/report-duty"), 404, 'NOT_FOUND');
    }

    public function testTheSupervisorMaySignOnTheDayTheStudentReportsInstead(): void
    {
        $this->student();
        $token = $this->lastReportToken();
        $this->signOutLocally();
        $signed = $this->json('POST', "/api/report-duty/$token", ['reported_on_start' => false] + self::SIGN
            + ['signature' => FakePng::dataUrl()]);
        $this->assertSame(200, $signed->status, $signed->body);
        $this->assertSame('2027-01-15', $this->body($signed)['reported_on'], "today's Malaysia date");
    }

    public function testNobodySignsBeforeTheStartDay(): void
    {
        $id = $this->student(['start_date' => '2027-01-25', 'batch_month' => 1]);
        $this->signInAs('admin', 'admin');
        $this->assertSame(200, $this->json('POST', "/api/supervision/$id/report-duty")->status);
        $token = $this->lastReportToken();
        $this->signOutLocally();
        $early = $this->json('POST', "/api/report-duty/$token", self::SIGN + ['signature' => FakePng::dataUrl()]);
        $this->assertError($early, 400, 'VALIDATION');
        $this->assertSame(0, $this->countRows('SELECT COUNT(*) FROM report_duty'), 'no future "reported on" date');
    }

    public function testNoEmailBeforeTheStartDayThenRemindersUpToTheLimit(): void
    {
        $this->student(['start_date' => '2027-01-25', 'batch_month' => 1]);
        $this->assertSame([], $this->mailsTo('supervisor@company.example'), 'not before the start day');
        $this->assertSame(0, $this->sendDue()['sent']);

        $this->now += 10 * self::DAY; // Monday 25 January
        $this->assertSame(1, $this->sendDue()['sent']);
        $first = $this->lastReportToken();
        $this->assertSame(0, $this->sendDue()['sent'], 'not again within report_duty_resend_days');

        $this->now += 3 * self::DAY;
        $this->sendDue();
        $this->assertCount(2, $this->mailsTo('supervisor@company.example'));
        $this->assertStringStartsWith('Reminder: ', $this->mailsTo('supervisor@company.example')[1]['subject']);
        $this->signOutLocally();
        $this->assertError($this->send('GET', "/api/report-duty/$first"), 410, 'LINK_EXPIRED');
        $this->assertSame(200, $this->send('GET', '/api/report-duty/' . $this->lastReportToken())->status);

        $this->now += 3 * self::DAY;
        $this->sendDue();
        $this->now += 3 * self::DAY;
        $this->sendDue();
        $this->assertCount(3, $this->mailsTo('supervisor@company.example'), 'report_duty_max_emails');
    }

    public function testARefusedAddressNeverBlocksTheOthersAndADeadServerStopsTheRun(): void
    {
        $this->student(['start_date' => '2027-01-25']);
        $this->student(['start_date' => '2027-01-25', 'supervisor_email' => 'other@company.example'], 'student-b');
        $this->now += 10 * self::DAY;
        $refuses = static fn (?string $bad): Mailer => new class ($bad) implements Mailer {
            public function __construct(private readonly ?string $bad)
            {
            }

            public function send(string $to, string $subject, string $text): void
            {
                if ($this->bad === null || $to === $this->bad) {
                    throw new \RuntimeException('refused');
                }
            }
        };
        $run = fn (?string $bad, int $max): array => (new PlacementMail(
            $this->pdo,
            $refuses($bad),
            self::APP_URL,
            $this->now,
            Settings::load($this->pdo, 1),
            1
        ))->run($max);

        // The first intern's supervisor address is refused, even one email per run: that intern rests for a day,
        // so the next run reaches the second one instead of trying the bad address again.
        $this->assertSame(['sent' => 0, 'failed' => 1], $run('supervisor@company.example', 1));
        $this->assertSame(['sent' => 1, 'failed' => 0], $run('supervisor@company.example', 1));
        $this->assertSame(['sent' => 0, 'failed' => 0], $run('supervisor@company.example', 1), 'still resting');
        // Past the rest and the resend gap (the test's outer transaction keeps the refused link row).
        $this->now += 3 * self::DAY + 60;
        $this->assertSame(['sent' => 0, 'failed' => 1], $run('supervisor@company.example', 1), 'tried again');

        // Nothing goes out at all (server down): the run stops after $max tries.
        $this->now += 4 * self::DAY;
        $this->assertSame(['sent' => 0, 'failed' => 2], $run(null, 2));
    }

    public function testASignedInPageLoadSendsDueEmailsAtMostOncePerTurn(): void
    {
        $this->student(['start_date' => '2027-01-25']);
        $this->pdo->exec("UPDATE mail_sweep SET last_run_at = '2000-01-01 00:00:00'");
        $this->now += 10 * self::DAY;
        $this->signInAs('student'); // signing in loads /api/me
        $this->assertCount(1, $this->mailsTo('supervisor@company.example'));
        $this->now += 4 * self::DAY; // a reminder is due, but another page load took the turn a minute ago
        $this->pdo->exec("UPDATE mail_sweep SET last_run_at = '" . gmdate('Y-m-d H:i:s', $this->now - 60) . "'");
        $this->signInAs('student');
        $this->assertCount(1, $this->mailsTo('supervisor@company.example'), 'the turn is not due yet');
        $this->now += 15 * 60;
        $this->send('GET', '/api/me');
        $this->assertCount(2, $this->mailsTo('supervisor@company.example'));
    }

    public function testCpdcAssignsAUniversitySupervisorWhoRecordsTheVisit(): void
    {
        $id = $this->student();
        $staffId = $this->staffMember();

        $this->signInAs('admin', 'admin');
        $staff = $this->body($this->send('GET', '/api/supervision/staff', '', ['q' => 'Fake Staff']))['items'];
        $this->assertSame([$staffId], array_column($staff, 'id'));
        $this->refused(
            'POST',
            '/api/supervision/assign',
            ['internship_ids' => [$id], 'supervisor_id' => $id + 99999],
            400,
            'VALIDATION'
        );
        $studentId = (int) $this->sql("SELECT id FROM `user` WHERE email = 'student@example.test'")->fetchColumn();
        $this->refused(
            'POST',
            '/api/supervision/assign',
            ['internship_ids' => [$id], 'supervisor_id' => $studentId],
            400,
            'VALIDATION'
        );
        $this->refused('POST', '/api/supervision/assign', ['internship_ids' => [$id + 99999],
            'supervisor_id' => $staffId], 404, 'NOT_FOUND');
        $assigned = $this->json('POST', '/api/supervision/assign', ['internship_ids' => [$id],
            'supervisor_id' => $staffId]);
        $this->assertSame(1, $this->body($assigned)['changed'], $assigned->body);
        $this->assertSame(0, $this->body($this->json('POST', '/api/supervision/assign', ['internship_ids' => [$id],
            'supervisor_id' => $staffId]))['changed'], 'same supervisor again: no change');
        $toStaff = $this->mailsTo('staff@example.test');
        $this->assertCount(1, $toStaff);
        $this->assertStringContainsString('Fake Student, Fake Engineering Sdn Bhd', $toStaff[0]['text']);
        $this->assertStringContainsString('visit by 18 Jan 2027', $toStaff[0]['text']);

        $list = $this->body($this->send('GET', '/api/supervision', '', ['stage' => 'visit_due']));
        $this->assertSame(1, $list['total']);
        $this->assertSame('Fake Staff', $list['items'][0]['uni_supervisor']['name']);
        $this->assertSame('2027-01-18', $list['items'][0]['visit_due_on']);
        $this->assertSame(0, $this->stageTotal('no_supervisor'));

        $this->staffMember();
        $mine = $this->body($this->send('GET', '/api/supervision/mine'));
        $this->assertCount(1, $mine['interns']);
        $this->assertSame('due', $mine['interns'][0]['visit_state']);
        $this->assertSame('Fake Supervisor', $mine['interns'][0]['industry_supervisor']['name']);
        $this->refused(
            'PUT',
            "/api/supervision/visits/$id",
            ['student_status' => 'great'] + self::VISIT,
            400,
            'VALIDATION'
        );
        $saved = $this->json('PUT', "/api/supervision/visits/$id", self::VISIT);
        $this->assertSame(200, $saved->status, $saved->body);
        $visit = $this->body($saved)['interns'][0]['visit'];
        $this->assertSame('2027-01-15 08:00:00.000', $visit['visited_at']);
        $this->assertSame('Fake Staff', $visit['visitor_name']);
        $this->now += self::DAY;
        $this->staffMember();
        $this->json('PUT', "/api/supervision/visits/$id", ['student_status' => 'needs_support'] + self::VISIT);
        $again = $this->body($this->send('GET', '/api/supervision/mine'))['interns'][0]['visit'];
        $this->assertSame('needs_support', $again['student_status']);
        $this->assertSame('2027-01-15 08:00:00.000', $again['visited_at'], 'the first visit time stays');

        // An admin who is not this intern's supervisor cannot record it; a student cannot at all.
        $this->signInAs('admin', 'admin');
        $this->refused('PUT', "/api/supervision/visits/$id", self::VISIT, 404, 'NOT_FOUND');
        $this->assertSame(1, $this->stageTotal('visit_done'));
        $this->signInAs('student');
        $this->refused('PUT', "/api/supervision/visits/$id", self::VISIT, 403, 'FORBIDDEN');
        $own = $this->body($this->send('GET', '/api/placement'))['supervision'];
        $this->assertSame('Fake Staff', $own['uni_supervisor']['name']);
        $this->assertSame('done', $own['visit_state']);
        $this->assertArrayNotHasKey('visit', $own, 'the student never sees the visit notes');
    }

    public function testVisitRemindersGoOnceAndAgainWhenLate(): void
    {
        $id = $this->student();
        $staffId = $this->staffMember();
        $this->signInAs('admin', 'admin');
        $this->json('POST', '/api/supervision/assign', ['internship_ids' => [$id], 'supervisor_id' => $staffId]);
        $this->sendDue();
        $toStaff = $this->mailsTo('staff@example.test');
        $this->assertCount(2, $toStaff, 'assignment, then the visit reminder');
        $this->assertStringStartsWith('Visit due: Fake Student', $toStaff[1]['subject']);
        $this->assertStringContainsString('supervisor@company.example', $toStaff[1]['text']);
        $notice = array_values(array_filter($this->mailsTo('supervisor@company.example'), static fn (array $m): bool
            => str_starts_with($m['subject'], 'University supervisor visit')));
        $this->assertCount(1, $notice);
        $this->assertStringContainsString('Fake Staff', $notice[0]['text']);
        $this->assertCount(1, array_filter($this->mailsTo('student@example.test'), static fn (array $m): bool
            => str_starts_with($m['subject'], 'Your university supervisor: Fake Staff')));
        $this->sendDue();
        $this->assertCount(2, $this->mailsTo('staff@example.test'), 'once');

        $this->now += 4 * self::DAY; // Tuesday 19 January: a day late
        $this->sendDue();
        $this->assertCount(3, $this->mailsTo('staff@example.test'));
        $this->assertStringStartsWith('Visit overdue: ', $this->mailsTo('staff@example.test')[2]['subject']);
        $this->sendDue();
        $this->assertCount(3, $this->mailsTo('staff@example.test'), 'the late reminder goes once');
        $this->assertSame(1, $this->stageTotal('visit_overdue'));

        // A new industry supervisor still hears about the visit; the university supervisor is not reminded again.
        $this->json('PATCH', "/api/supervision/$id/industry-supervisor", ['supervisor_name' => 'Fake New Boss',
            'supervisor_email' => 'newboss@company.example', 'supervisor_phone' => '012-000 0000']);
        $this->sendDue();
        $this->assertCount(1, array_filter($this->mailsTo('newboss@company.example'), static fn (array $m): bool
            => str_starts_with($m['subject'], 'University supervisor visit')));
        $this->assertCount(3, $this->mailsTo('staff@example.test'));
    }

    public function testCpdcChangesTheSettingsAndTheIndustrySupervisor(): void
    {
        $id = $this->student();
        $oldToken = $this->lastReportToken();
        $this->signInAs('admin', 'admin');
        $settings = $this->body($this->send('GET', '/api/supervision/settings'));
        $this->assertSame(14, $settings['visit_offset_days']);
        $this->refused('PUT', '/api/supervision/settings', ['visit_offset_days' => 0] + $settings, 400, 'VALIDATION');
        $this->refused('PUT', '/api/supervision/settings', ['smtp_host' => 'x'] + $settings, 400, 'VALIDATION');
        $this->refused(
            'PUT',
            '/api/supervision/settings',
            ['report_duty_offset_days' => -1] + $settings,
            400,
            'VALIDATION'
        );
        $saved = $this->json('PUT', '/api/supervision/settings', ['visit_offset_days' => 21,
            'report_duty_offset_days' => 1] + $settings);
        $this->assertSame(21, $this->body($saved)['visit_offset_days'], $saved->body);
        $this->assertSame(1, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'placement.settings'"));
        $row = $this->body($this->send('GET', '/api/supervision'))['items'][0];
        $this->assertSame('2027-01-25', $row['visit_due_on']);

        $changed = $this->json('PATCH', "/api/supervision/$id/industry-supervisor", ['supervisor_name' => 'New Boss',
            'supervisor_email' => 'New.Boss@company.example', 'supervisor_phone' => '012-000 0000',
            'remarks' => 'Supervisor left the company.']);
        $this->assertSame(200, $changed->status, $changed->body);
        $log = $this->sql('SELECT change_reason, remarks FROM internship_change_log')->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($log);
        $this->assertSame('supervisor_hr_update', $log['change_reason']);
        $this->assertSame('Changed by CPDC. Supervisor left the company.', $log['remarks']);
        $this->signOutLocally();
        $this->assertError($this->send('GET', "/api/report-duty/$oldToken"), 410, 'LINK_EXPIRED');

        $this->signInAs('admin', 'admin');
        $this->assertSame(200, $this->json('POST', "/api/supervision/$id/report-duty")->status);
        $this->assertCount(1, $this->mailsTo('new.boss@company.example'));
    }

    public function testTheStudentCannotSendTheLinkToTheirOwnMailbox(): void
    {
        $this->student();
        $this->pdo->exec("UPDATE career_profile SET personal_email = 'me@personal.example'");
        $this->refused('PUT', '/api/placement', ['supervisor_email' => 'Me@Personal.example',
            'change_reason' => 'correction'] + self::PLACEMENT, 400, 'VALIDATION');
        $this->refused('PUT', '/api/placement', ['supervisor_email' => 'student@example.test',
            'change_reason' => 'correction'] + self::PLACEMENT, 400, 'VALIDATION');
        $this->assertSame([], $this->mailsTo('me@personal.example'));

        // CPDC's correction follows the same rule; a phone needs digits.
        $id = (int) $this->sql('SELECT id FROM internship')->fetchColumn();
        $this->signInAs('admin', 'admin');
        foreach (['me@personal.example', 'student@example.test'] as $own) {
            $this->refused('PATCH', "/api/supervision/$id/industry-supervisor", ['supervisor_name' => 'Fake Boss',
                'supervisor_email' => $own, 'supervisor_phone' => '012-000 0000'], 400, 'VALIDATION');
        }
        $this->refused('PATCH', "/api/supervision/$id/industry-supervisor", ['supervisor_name' => 'Fake Boss',
            'supervisor_email' => 'boss@company.example', 'supervisor_phone' => '------'], 400, 'VALIDATION');
        $this->signInAs('student', 'student');
        $this->assertError($this->send('GET', '/api/placement/companies', '', ['q' => '  ']), 400, 'VALIDATION');
    }

    public function testANewSupervisorEmailStopsTheOldLinkAndTheTotalIsCapped(): void
    {
        $this->student();
        $first = $this->lastReportToken();
        $this->json('PUT', '/api/placement', ['supervisor_email' => 'other@company.example',
            'change_reason' => 'correction'] + self::PLACEMENT);
        $this->json('PUT', '/api/placement', ['change_reason' => 'correction'] + self::PLACEMENT);
        $this->signOutLocally();
        $this->assertError($this->send('GET', "/api/report-duty/$first"), 410, 'LINK_EXPIRED');

        // Changing the address again and again: at most twice report_duty_max_emails links in all.
        $this->signInAs('student', 'student');
        for ($k = 1; $k <= 6; $k++) {
            $saved = $this->json('PUT', '/api/placement', ['supervisor_email' => "boss$k@company.example",
                'change_reason' => 'correction'] + self::PLACEMENT);
            $this->assertSame(200, $saved->status, $saved->body); // the cap, not the rate limit, stops the links
        }
        $this->assertSame(6, $this->countRows('SELECT COUNT(*) FROM report_duty_link'));
        $this->assertSame([], $this->mailsTo('boss5@company.example'));
        $this->assertSame([], $this->mailsTo('boss6@company.example'));
    }

    public function testOnlyTheRightPeopleReachEachPart(): void
    {
        $id = $this->student();
        $this->assertError($this->send('GET', '/api/supervision'), 403, 'FORBIDDEN');
        $this->assertError($this->send('GET', '/api/supervision/mine'), 403, 'FORBIDDEN');
        $this->assertError($this->send('GET', '/api/supervision/settings'), 403, 'FORBIDDEN');
        $this->refused('POST', "/api/supervision/$id/report-duty", [], 403, 'FORBIDDEN');
        $this->staffMember();
        $this->assertSame([], $this->body($this->send('GET', '/api/supervision/mine'))['interns']);
        $this->assertError($this->send('GET', '/api/supervision'), 403, 'FORBIDDEN');
        $this->assertError($this->send('GET', "/api/internships/$id/report-duty"), 404, 'NOT_FOUND');
        $this->refused(
            'POST',
            '/api/supervision/assign',
            ['internship_ids' => [$id], 'supervisor_id' => null],
            403,
            'FORBIDDEN'
        );
        $this->signOutLocally();
        $this->assertError($this->send('GET', '/api/supervision/mine'), 401, 'UNAUTHENTICATED');
        $this->assertError($this->send('GET', '/api/report-duty/' . str_repeat('a', 43)), 404, 'LINK_INVALID');
    }

    public function testStudentsFindCompaniesEarlierInternsSent(): void
    {
        $this->student();
        $this->signInAs('student-b', 'student');
        $found = $this->body($this->send('GET', '/api/placement/companies', '', ['q' => 'engineering']))['items'];
        $this->assertSame([['company' => 'Fake Engineering Sdn Bhd',
            'business_nature' => 'Information and communication', 'company_address_1' => '1 Jalan Fake',
            'company_address_2' => null, 'company_address_3' => null,
            'company_postcode' => '30000', 'company_state' => 'Perak', 'company_country' => 'Malaysia']], $found);
        $this->assertError($this->send('GET', '/api/placement/companies', '', ['q' => 'e']), 400, 'VALIDATION');
    }
}
