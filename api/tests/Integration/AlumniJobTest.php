<?php

declare(strict_types=1);

namespace Cpdc\Tests\Integration;

use Cpdc\Alumni\JobReminders;
use Cpdc\Logbook\Mail\LogMailer;
use Cpdc\Logbook\Mail\Mailer;
use Cpdc\Logbook\Mail\Mailers;
use Cpdc\Settings\Settings;
use Cpdc\Supervision\PlacementMail;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Part B of the fix round: a student offered a job by the internship company becomes an alumnus already employed
 * there, and alumni whose job confirmation is overdue get a reminder email now and then. The test clock
 * (1_800_000_000) is Friday 15 January 2027.
 */
final class AlumniJobTest extends HttpTestCase
{
    use SignsInAs;

    private const DAY = 86400;
    private const PLACEMENT = [
        'programme' => 'Bachelor of Fake Studies',
        'company' => 'Fake Offer Sdn Bhd',
        'business_nature' => 'Information and communication',
        'company_address_1' => '1 Jalan Fake',
        'company_postcode' => '30000',
        'company_state' => 'Perak',
        'company_country' => 'Malaysia',
        'start_date' => '2026-12-01',
        'end_date' => '2027-01-14',
        'batch_month' => 12,
        'batch_year' => 2026,
        'monthly_allowance_rm' => 800,
        'roles_responsibilities' => 'Build and test internal dashboards.',
        'has_hr_contact' => false,
        'supervisor_name' => 'Fake Supervisor',
        'supervisor_email' => 'supervisor@company.example',
        'supervisor_phone' => '012-345 6789',
    ];

    /** A student with an ended placement and a survey; returns the student's id. */
    private function student(string $persona, bool $offered, bool $survey = true): int
    {
        $id = $this->signInAs($persona, 'student');
        $this->assertSame(200, $this->json('PUT', '/api/placement', self::PLACEMENT)->status);
        if ($survey) {
            $answer = $this->json('PUT', '/api/placement/satisfaction', ['recommend_juniors' => true,
                'overall_rating' => 4, 'offered_job' => $offered]);
            $this->assertSame(200, $answer->status, $answer->body);
        }

        return $id;
    }

    private function auditRows(): int
    {
        return $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'alumni.job_from_internship'");
    }

    private function convert(int $studentId): void
    {
        $this->signInAs('admin', 'admin');
        $done = $this->json('POST', "/api/people/$studentId/alumni", ['graduation_year' => 2027]);
        $this->assertSame(200, $done->status, $done->body);
    }

    /** @return array<string, mixed> */
    private function profile(int $id): array
    {
        $row = $this->sql("SELECT employment_status, current_title, current_company, job_confirmed_at"
            . " FROM career_profile WHERE user_id = $id")->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    // ---- offered a job -> employed at the internship company ----

    public function testAnOfferedStudentBecomesAnAlumnusEmployedAtTheInternshipCompany(): void
    {
        $id = $this->student('student', true);
        $this->convert($id);

        $p = $this->profile($id);
        $this->assertSame('employed', $p['employment_status']);
        $this->assertSame('Fake Offer Sdn Bhd', $p['current_company']);
        $this->assertNull($p['current_title']);
        $this->assertNull($p['job_confirmed_at'], 'a guess from the internship: the alumnus is still asked to confirm');
        $row = $this->sql("SELECT employment_status, title, company, source FROM job_confirmation WHERE user_id = $id")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame(
            [['employment_status' => 'employed', 'title' => null, 'company' => 'Fake Offer Sdn Bhd',
                'source' => 'internship']],
            $row
        );
        $audit = $this->sql("SELECT meta_json FROM audit_log WHERE action = 'alumni.job_from_internship'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $audit);
        $this->assertSame('Fake Offer Sdn Bhd', json_decode((string) $audit[0], true)['company']);

        // Converting again changes nothing: still one row, one audit entry.
        $this->convert($id);
        $this->assertSame(1, $this->countRows("SELECT COUNT(*) FROM job_confirmation WHERE user_id = $id"));
        $this->assertSame(1, $this->auditRows());
    }

    public function testApprovingAGraduateRegistrationAlsoTurnsAnOfferIntoTheFirstJob(): void
    {
        $id = $this->student('student', true); // matric FAKE-S-0001
        $this->jar = [];
        $this->signIn('linkedin', 'nolink', ['mode' => 'signin']);
        $registered = $this->json('POST', '/api/graduates/registration', [
            'matric_no' => 'FAKE-S-0001', 'programme' => 'Bachelor of Fake Studies', 'graduation_year' => 2027,
        ]);
        $this->assertSame(201, $registered->status, $registered->body);

        $this->signInAs('admin', 'admin');
        $reg = $this->body($this->send('GET', '/api/registrations'))['items'][0];
        $approved = $this->json('POST', '/api/registrations/' . $reg['id'] . '/approve', []);
        $this->assertSame(200, $approved->status, $approved->body);
        $this->assertTrue($this->body($approved)['merged']);

        $this->assertSame('employed', $this->profile($id)['employment_status']);
        $this->assertSame('Fake Offer Sdn Bhd', $this->profile($id)['current_company']);
        $this->assertSame(1, $this->countRows("SELECT COUNT(*) FROM job_confirmation WHERE user_id = $id"));
        $this->assertSame(1, $this->auditRows());
    }

    public function testMergingARegistrationIntoAnExistingAlumnusRecordsNoNewJob(): void
    {
        $id = $this->student('student', true);
        $this->convert($id);
        // Forget what the conversion recorded, so a second recording would show.
        $this->pdo->exec("DELETE FROM job_confirmation WHERE user_id = $id");
        $this->pdo->exec(
            "UPDATE career_profile SET employment_status = 'unknown', current_company = NULL WHERE user_id = $id"
        );
        $audits = $this->auditRows();

        $this->jar = [];
        $this->signIn('linkedin', 'nolink', ['mode' => 'signin']);
        $this->json('POST', '/api/graduates/registration', [
            'matric_no' => 'FAKE-S-0001', 'programme' => 'Bachelor of Fake Studies', 'graduation_year' => 2027,
        ]);
        $this->signInAs('admin', 'admin');
        $reg = $this->body($this->send('GET', '/api/registrations'))['items'][0];
        $approved = $this->json('POST', '/api/registrations/' . $reg['id'] . '/approve', []);
        $this->assertSame(200, $approved->status, $approved->body);
        $this->assertTrue($this->body($approved)['merged']);

        $this->assertSame(0, $this->countRows("SELECT COUNT(*) FROM job_confirmation WHERE user_id = $id"));
        $this->assertSame($audits, $this->auditRows());
    }

    public function testTheEmployerNameIsUsedWhenThePlacementIsLinked(): void
    {
        $id = $this->student('student', true);
        $this->pdo->exec("INSERT INTO employer (organisation_id, name) VALUES (1, 'Fake Offer Berhad')");
        $this->pdo->exec('UPDATE internship SET employer_id = ' . (int) $this->pdo->lastInsertId());
        $this->convert($id);
        $this->assertSame('Fake Offer Berhad', $this->profile($id)['current_company']);
    }

    public function testNothingIsWrittenWhenTheSurveySaysNoOffer(): void
    {
        $id = $this->student('student', false);
        $this->convert($id);
        $this->assertSame('unknown', $this->profile($id)['employment_status']);
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) FROM job_confirmation WHERE user_id = $id"));
    }

    public function testNothingIsWrittenWithoutASurveyOrWithoutAPlacement(): void
    {
        $noSurvey = $this->student('student', true, false);
        $this->convert($noSurvey);
        $this->assertSame('unknown', $this->profile($noSurvey)['employment_status']);

        $noPlacement = $this->signInAs('student-b', 'student');
        $this->convert($noPlacement);
        $this->assertSame('unknown', $this->profile($noPlacement)['employment_status']);
        $this->assertSame(0, $this->countRows('SELECT COUNT(*) FROM job_confirmation'));
        $this->assertSame(0, $this->auditRows());
    }

    /** @return array<string, array{string, string|null, string|null}> */
    public static function enteredProfiles(): array
    {
        return [
            'a status' => ['seeking', null, null],
            'only a title' => ['unknown', 'Fake Analyst', null],
            'only a company' => ['unknown', null, 'Fake Bank'],
        ];
    }

    #[DataProvider('enteredProfiles')]
    public function testAnythingThePersonAlreadyEnteredStays(string $status, ?string $title, ?string $company): void
    {
        $id = $this->student('student', true);
        $this->pdo->prepare(
            'UPDATE career_profile SET employment_status = ?, current_title = ?, current_company = ? WHERE user_id = ?'
        )->execute([$status, $title, $company, $id]);
        $this->convert($id);
        $this->assertSame(
            ['employment_status' => $status, 'current_title' => $title, 'current_company' => $company,
                'job_confirmed_at' => null],
            $this->profile($id)
        );
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) FROM job_confirmation WHERE user_id = $id"));
        $this->assertSame(0, $this->auditRows());
    }

    public function testOnlyAnAdminCanMakeAnAlumnus(): void
    {
        $id = $this->student('student', true);
        $this->signInAs('staff');
        $denied = $this->json('POST', "/api/people/$id/alumni", ['graduation_year' => 2027]);
        $this->assertError($denied, 403, 'FORBIDDEN');
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) FROM job_confirmation WHERE user_id = $id"));
    }

    // ---- the reminder email ----

    /** @return int the id of a new alumnus with a personal address */
    private function alumnus(
        string $email,
        ?string $confirmedAt = null,
        ?string $remindedAt = null,
        ?string $since = null
    ): int {
        $this->pdo->prepare(
            "INSERT INTO `user` (organisation_id, display_name, role, alumni_since)"
            . " VALUES (1, 'Fake Alumnus', 'alumni', ?)"
        )->execute([$since]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO career_profile (user_id, organisation_id, personal_email, job_confirmed_at,'
            . ' job_reminder_sent_at) VALUES (?, 1, ?, ?, ?)'
        )->execute([$id, $email, $confirmedAt, $remindedAt]);

        return $id;
    }

    /** @return array{sent: int, failed: int} */
    private function sweep(int $max = 5, ?Mailer $mailer = null): array
    {
        return (new PlacementMail(
            $this->pdo,
            $mailer ?? new LogMailer(Mailers::logFile($this->storage)),
            self::APP_URL,
            $this->now,
            Settings::load($this->pdo, 1),
            1
        ))->run($max);
    }

    /** @return list<array{to: string, subject: string, text: string}> */
    private function mails(): array
    {
        return (new LogMailer(Mailers::logFile($this->storage)))->messages();
    }

    private function ago(int $days): string
    {
        return gmdate('Y-m-d H:i:s', $this->now - $days * self::DAY);
    }

    public function testAnOverdueAlumnusGetsOneReminderAndAnotherOnlyAfterTheRepeatGap(): void
    {
        $id = $this->alumnus('fake.alumnus@example.test');
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sweep());
        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $this->assertSame('fake.alumnus@example.test', $mails[0]['to']);
        $this->assertSame('Please confirm what you do now', $mails[0]['subject']);
        $this->assertStringContainsString(self::APP_URL . '/login', $mails[0]['text']);
        $this->assertSame(
            gmdate('Y-m-d H:i:s', $this->now) . '.000',
            $this->sql("SELECT job_reminder_sent_at FROM career_profile WHERE user_id = $id")->fetchColumn()
        );

        $this->assertSame(['sent' => 0, 'failed' => 0], $this->sweep(), 'not twice in a row');
        $this->now += 29 * self::DAY;
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->sweep(), '29 days: too soon');
        $this->now += 2 * self::DAY;
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sweep(), '31 days: the next reminder');
        $this->assertCount(2, $this->mails());
    }

    public function testAFreshAlumnusWhoNeverConfirmedIsOverdueOnlyOnceTheConfirmDaysPassedSinceTheyBecameOne(): void
    {
        $this->alumnus('fresh@example.test', null, null, $this->ago(1));
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->sweep(), 'an alumnus since yesterday: no reminder yet');
        $this->assertSame([], $this->mails());
        $this->alumnus('old@example.test', null, null, $this->ago(181));
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sweep());
        $this->assertSame(['old@example.test'], array_column($this->mails(), 'to'));
        $this->now += 180 * self::DAY;
        $this->assertSame(['sent' => 2, 'failed' => 0], $this->sweep(5), 'the fresh one is overdue after 180 days');
    }

    public function testTheReminderIsMarkedBeforeItIsSent(): void
    {
        $id = $this->alumnus('probe@example.test');
        $marked = fn (): bool => $this->sql("SELECT job_reminder_sent_at FROM career_profile WHERE user_id = $id")
            ->fetchColumn() !== null;
        $probe = new class ($marked) implements Mailer {
            /** @var list<bool> */
            public array $seen = [];

            public function __construct(private readonly \Closure $marked)
            {
            }

            public function send(string $to, string $subject, string $text): void
            {
                $this->seen[] = ($this->marked)();
            }
        };
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sweep(5, $probe));
        $this->assertSame([true], $probe->seen, 'the mark is already there when the email goes out');
    }

    public function testTheRepeatGapIsASettingAndNeverRemindsSomeoneWhoConfirmedLately(): void
    {
        $this->pdo->exec("UPDATE setting SET value = '10' WHERE setting_key = 'alumni_job_reminder_days'");
        $this->alumnus('fake.late@example.test', $this->ago(10), $this->ago(11));
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->sweep(), 'confirmed 10 days ago: not overdue');
        $this->now += 171 * self::DAY; // 181 days after the confirmation
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sweep());
        $this->now += 9 * self::DAY;
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->sweep(), '9 days of a 10-day gap');
        $this->now += 2 * self::DAY;
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sweep());
    }

    public function testOnlyActiveAlumniOfThisOrganisationWithAnAddressAreReminded(): void
    {
        $other = $this->insertOrganisation('Fake Other University');
        $this->insertUser('student@example.test', 'student');
        $this->insertUser('gone@example.test', 'alumni', 1, false);
        $this->insertUser('foreign@example.test', 'alumni', $other);
        $this->pdo->exec(
            "INSERT INTO `user` (organisation_id, display_name, role) VALUES (1, 'Fake No Mail', 'alumni')"
        );
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->sweep());
        $this->assertSame([], $this->mails());

        // The account's own address is the fallback when there is no personal one.
        $this->insertUser('fallback@example.test', 'alumni');
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sweep());
        $this->assertSame('fallback@example.test', $this->mails()[0]['to']);
    }

    public function testTheReminderStaysInsideTheRunsBudgetAndAFailedOneRestsForADay(): void
    {
        $this->alumnus('first@example.test', null, $this->ago(40));
        $this->alumnus('second@example.test', null, $this->ago(35));
        $this->alumnus('third@example.test');
        $this->assertSame(['sent' => 2, 'failed' => 0], $this->sweep(2), 'never reminded first, then the oldest');
        $this->assertSame(['third@example.test', 'first@example.test'], array_column($this->mails(), 'to'));
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sweep(2));
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->sweep(2), 'all reminded');

        $this->now += 31 * self::DAY;
        $refuses = new class ($this->alumnus('bad@example.test')) implements Mailer {
            public function __construct(public readonly int $id)
            {
            }

            public function send(string $to, string $subject, string $text): void
            {
                if ($to === 'bad@example.test') {
                    throw new \RuntimeException('refused');
                }
            }
        };
        $this->assertSame(['sent' => 0, 'failed' => 1], $this->sweep(1, $refuses), 'the refused one is tried first');
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sweep(1, $refuses), 'it rests: the next one goes');
        $this->assertSame(
            0,
            (int) $this->sql("SELECT COUNT(*) FROM career_profile WHERE user_id = {$refuses->id}"
                . ' AND job_reminder_sent_at IS NOT NULL')->fetchColumn(),
            'a refused email is not marked as sent'
        );
        $this->now += self::DAY + 60;
        $this->assertSame(['sent' => 0, 'failed' => 1], $this->sweep(1, $refuses), 'tried again after the rest');
    }

    public function testAnOverlappingSweepHonoursTheRestUnderTheRowLock(): void
    {
        $id = $this->alumnus('resting@example.test');
        $reminders = new JobReminders($this->pdo, 1, $this->now, 180, 30);
        $this->pdo->prepare('UPDATE career_profile SET job_reminder_failed_at = ? WHERE user_id = ?')
            ->execute([$this->ago(0), $id]);
        $this->assertNull(
            $reminders->claim($id, self::APP_URL),
            'a sweep that read the list before the failure must not retry the address'
        );
        $this->assertNull(
            $this->sql("SELECT job_reminder_sent_at FROM career_profile WHERE user_id = $id")->fetchColumn()
        );

        $this->now += self::DAY + 60;
        $later = new JobReminders($this->pdo, 1, $this->now, 180, 30);
        $this->assertNotNull($later->claim($id, self::APP_URL), 'the rest is over after a day');
    }

    public function testARefusedRepeatReminderPutsBackTheOldMarkAndRests(): void
    {
        $previous = $this->ago(40);
        $id = $this->alumnus('bad@example.test', null, $previous);
        $refuses = new class () implements Mailer {
            public function send(string $to, string $subject, string $text): void
            {
                throw new \RuntimeException('refused');
            }
        };
        $this->assertSame(['sent' => 0, 'failed' => 1], $this->sweep(5, $refuses));
        $row = $this->sql(
            "SELECT job_reminder_sent_at, job_reminder_failed_at FROM career_profile WHERE user_id = $id"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame($previous . '.000', $row['job_reminder_sent_at'], 'the earlier one stays the last sent');
        $this->assertSame(gmdate('Y-m-d H:i:s', $this->now) . '.000', $row['job_reminder_failed_at']);
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->sweep(5, $refuses), 'resting for a day');
    }

    public function testABlankPersonalAddressFallsBackToTheAccountAddress(): void
    {
        $id = $this->insertUser('account@example.test', 'alumni');
        $this->pdo->prepare('INSERT INTO career_profile (user_id, organisation_id, personal_email) VALUES (?, 1, ?)')
            ->execute([$id, '    ']);
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sweep());
        $this->assertSame(['account@example.test'], array_column($this->mails(), 'to'));
    }

    public function testTheOneInternshipRunRightAfterAPlacementSaveSendsNoAlumniReminder(): void
    {
        $this->alumnus('fake.alumnus@example.test');
        $stmt = (new PlacementMail(
            $this->pdo,
            new LogMailer(Mailers::logFile($this->storage)),
            self::APP_URL,
            $this->now,
            Settings::load($this->pdo, 1),
            1
        ));
        $this->assertSame(['sent' => 0, 'failed' => 0], $stmt->run(3, 999999));
        $this->assertSame([], $this->mails());
    }

    public function testASignedInPageLoadSendsTheReminderWithTheSweep(): void
    {
        $this->alumnus('fake.alumnus@example.test');
        $this->pdo->exec("UPDATE mail_sweep SET last_run_at = '2000-01-01 00:00:00'");
        $this->signInAs('student'); // signing in loads /api/me, which gives the due emails their turn
        $this->assertSame(['fake.alumnus@example.test'], array_column($this->mails(), 'to'));
    }
}
