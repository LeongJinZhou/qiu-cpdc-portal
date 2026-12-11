<?php

declare(strict_types=1);

namespace Cpdc\Tests\Integration;

use Cpdc\Jobs\StatusMail;
use Cpdc\Logbook\Mail\LogMailer;
use Cpdc\Logbook\Mail\Mailers;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Part A of the fix round: applying with the portal CV, the email when CPDC changes a status, and the draft
 * placement a hire into an internship job leaves.
 */
final class PartAJobsTest extends ModuleTestCase
{
    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function cv(array $overrides = []): array
    {
        return $overrides + [
            'contact' => ['email' => 'fake.student@gmail.example', 'phone' => '', 'location' => 'Ipoh',
                'website' => ''],
            'headline' => 'Data student',
            'summary' => 'I build data tools.',
            'hidden_experience' => [],
            'hidden_education' => [],
            'show_skills' => true,
            'sections' => [],
        ];
    }

    /** @return list<array{to: string, subject: string, text: string}> */
    private function mails(): array
    {
        return (new LogMailer(Mailers::logFile($this->storage)))->messages();
    }

    private function internships(int $studentId): int
    {
        return (int) $this->sql("SELECT COUNT(*) FROM internship WHERE student_id = $studentId")->fetchColumn();
    }

    /** The student applies with the portal CV to a new job; returns the application id. */
    private function applyWithPortalCv(int $job): int
    {
        $applied = $this->upload("/api/jobs/$job/apply", ['cv_source' => 'portal']);
        $this->assertSame(201, $applied->status, $applied->body);

        return (int) $this->body($applied)['my_application']['id'];
    }

    public function testTheCvBuilderCvIsRefusedUntilItWasSavedOnce(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob();
        $this->signInAs('student', 'student');

        $this->assertError($this->upload("/api/jobs/$job/apply", ['cv_source' => 'portal']), 409, 'CV_NOT_SAVED');
        $this->assertSame([], $this->body($this->send('GET', '/api/applications/mine'))['items']);

        $this->assertSame(200, $this->json('PUT', '/api/cv', $this->cv())->status);
        $this->applyWithPortalCv($job);
    }

    public function testApplyingTakesOneCvSourceOnly(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob();
        $this->signInAs('student', 'student');
        $this->json('PUT', '/api/cv', $this->cv());

        $both = $this->upload("/api/jobs/$job/apply", ['cv_source' => 'portal'], ['cv' => self::PDF]);
        $this->assertError($both, 400, 'VALIDATION');
        $this->assertError($this->upload("/api/jobs/$job/apply", ['cv_source' => 'other']), 400, 'VALIDATION');
        $this->assertSame([], glob($this->storage . '/uploads/cv/*.pdf') ?: []);

        $pdf = $this->upload("/api/jobs/$job/apply", ['cv_source' => 'upload'], ['cv' => self::PDF]);
        $this->assertSame(201, $pdf->status, $pdf->body);
        $id = $this->body($pdf)['my_application']['id'];
        $this->assertFalse($this->body($pdf)['my_application']['has_portal_cv']);
        $this->assertError($this->send('GET', "/api/applications/$id/cv-view"), 404, 'NOT_FOUND');
    }

    public function testThePortalCvOnAnApplicationIsAFrozenCopyOnlyItsOwnerAndCpdcCanOpen(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob();
        $studentId = $this->signInAs('student', 'student');
        $this->json('PUT', '/api/cv', $this->cv(['headline' => 'Headline when applying']));
        $id = $this->applyWithPortalCv($job);
        $this->json('PUT', '/api/cv', $this->cv(['headline' => 'Edited later']));

        $own = $this->body($this->send('GET', "/api/applications/$id/cv-view"));
        $this->assertSame('Headline when applying', $own['cv']['headline']);
        $this->assertSame('Data Intern', $own['job_title'], 'the page names the job');
        $this->assertSame('Fake Student', $own['profile']['display_name']);
        $this->assertSame($id, $own['application_id']);
        $this->assertArrayNotHasKey('google_sub', $own['profile']);
        $this->assertTrue($this->body($this->send('GET', '/api/applications/mine'))['items'][0]['has_portal_cv']);

        $this->signInAs('student-b', 'student');
        $this->assertError($this->send('GET', "/api/applications/$id/cv-view"), 404, 'NOT_FOUND');
        $this->signInAs('staff', 'staff');
        $this->assertError($this->send('GET', "/api/applications/$id/cv-view"), 403, 'FORBIDDEN');
        $this->jar = [];
        $this->assertError($this->send('GET', "/api/applications/$id/cv-view"), 401, 'UNAUTHENTICATED');

        $this->signInAs('admin', 'admin');
        $seen = $this->body($this->send('GET', "/api/applications/$id/cv-view"));
        $this->assertSame($studentId, $seen['user_id']);
        $this->assertSame('Headline when applying', $seen['cv']['headline']);
        $detail = $this->body($this->send('GET', "/api/applications/$id"));
        $this->assertTrue($detail['application']['has_portal_cv']);
        $listed = $this->body($this->send('GET', "/api/jobs/manage/$job/applications"));
        $this->assertTrue($listed['items'][0]['has_portal_cv']);
        $this->assertError($this->send('GET', '/api/applications/999999/cv-view'), 404, 'NOT_FOUND');
        $audit = $this->sql("SELECT action FROM audit_log WHERE action = 'application.cv_view'")->fetchAll();
        $this->assertCount(1, $audit);
    }

    public function testTheStudentIsEmailedWhenCpdcChangesTheStatus(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob('Data Intern');
        $this->signInAs('student', 'student');
        $id = (int) $this->body($this->upload("/api/jobs/$job/apply", []))['my_application']['id'];
        $this->assertSame([], $this->mails(), 'applying sends nothing');

        $this->signInAs('admin', 'admin');
        $moved = $this->body($this->setStatus($id, 'interview'));
        $this->assertTrue($moved['emailed']);
        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $this->assertSame('student@example.test', $mails[0]['to']);
        $this->assertStringContainsString('Data Intern', $mails[0]['subject']);
        $this->assertStringContainsString('Interview', $mails[0]['text']);

        $again = $this->body($this->setStatus($id, 'interview'));
        $this->assertFalse($again['changed']);
        $this->assertFalse($again['emailed']);
        $this->assertCount(1, $this->mails(), 'no change, no email');

        $meta = $this->sql("SELECT target, meta_json FROM audit_log WHERE action = 'application.status_email'")
            ->fetchAll();
        $this->assertCount(1, $meta);
        $this->assertSame("application:$id", $meta[0]['target']);
        $this->assertStringNotContainsString('@', (string) $meta[0]['meta_json']);
        // Read as JSON: MySQL stores JSON with spaces, MariaDB keeps the text as written.
        $this->assertTrue(json_decode((string) $meta[0]['meta_json'], true)['sent']);
    }

    public function testNoEmailWhenTheStudentWithdrawsOrWhenThereIsNoAddress(): void
    {
        $this->signInAs('admin', 'admin');
        $first = $this->openJob('First');
        $second = $this->openJob('Second');
        $this->signInAs('student', 'student');
        $a = (int) $this->body($this->upload("/api/jobs/$first/apply", []))['my_application']['id'];
        $this->assertSame(204, $this->send('POST', "/api/applications/$a/withdraw")->status);
        $this->assertSame([], $this->mails(), 'the student withdrawing is not mailed');

        $this->signInAs('admin', 'admin');
        $this->assertError($this->setStatus($a, 'reviewing'), 409, 'WITHDRAWN');
        $this->assertSame([], $this->mails());

        // A graduate may have no email on the portal (constraint ck_user_email).
        $this->signInAs('graduate', 'alumni');
        $c = (int) $this->body($this->upload("/api/jobs/$second/apply", []))['my_application']['id'];
        $this->pdo->exec('UPDATE `user` SET email = NULL WHERE google_sub = ' . $this->pdo->quote('g-sub-graduate'));
        $this->signInAs('admin', 'admin');
        $result = $this->body($this->setStatus($c, 'reviewing'));
        $this->assertSame(['changed' => true, 'placement' => 'none', 'emailed' => false], $result);
        $audit = $this->sql("SELECT meta_json FROM audit_log WHERE action = 'application.status_email'")
            ->fetchColumn();
        $this->assertStringContainsString('no_email', (string) $audit);
    }

    public function testAFailedEmailNeverUndoesTheStatus(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob();
        $this->signInAs('student', 'student');
        $id = (int) $this->body($this->upload("/api/jobs/$job/apply", []))['my_application']['id'];
        $this->signInAs('admin', 'admin');
        // The mail log cannot be written when a plain file sits where its folder should be.
        file_put_contents($this->storage . '/logs', 'not a folder');

        $result = $this->body($this->setStatus($id, 'shortlisted'));
        $this->assertTrue($result['changed']);
        $this->assertFalse($result['emailed']);
        $status = $this->sql("SELECT status FROM job_application WHERE id = $id")->fetchColumn();
        $this->assertSame('shortlisted', $status);
        $audit = $this->sql("SELECT meta_json FROM audit_log WHERE action = 'application.status_email'")
            ->fetchColumn();
        $this->assertStringContainsString('send_failed', (string) $audit);
    }

    public function testAnAuditFailureAfterASuccessfulSendStillReportsEmailed(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob();
        $this->signInAs('student', 'student');
        $id = (int) $this->body($this->upload("/api/jobs/$job/apply", []))['my_application']['id'];

        // An actor id that is no account: the audit row is refused (foreign key), the email has already gone.
        $mailer = new LogMailer(Mailers::logFile($this->storage));
        $mail = new StatusMail($this->pdo, $mailer, self::APP_URL);
        $this->assertTrue($mail->notify(['id' => 99999999, 'organisation_id' => 1], $id, 'interview'));
        $this->assertCount(1, $this->mails());
    }

    public function testAMailerThatCannotBeBuiltIsAuditedAsNotSent(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob();
        $this->signInAs('student', 'student');
        $id = (int) $this->body($this->upload("/api/jobs/$job/apply", []))['my_application']['id'];
        $this->signInAs('admin', 'admin');

        $before = getenv('MAIL_DRIVER');
        putenv('MAIL_DRIVER=bogus');
        try {
            $result = $this->body($this->setStatus($id, 'shortlisted'));
        } finally {
            putenv($before === false ? 'MAIL_DRIVER' : 'MAIL_DRIVER=' . $before);
        }
        $this->assertTrue($result['changed']);
        $this->assertFalse($result['emailed']);
        $audit = (string) $this->sql("SELECT meta_json FROM audit_log WHERE action = 'application.status_email'")
            ->fetchColumn();
        $meta = json_decode($audit, true); // JSON, not text: MySQL and MariaDB space it differently
        $this->assertFalse($meta['sent']);
        $this->assertSame('send_failed', $meta['reason']);
    }

    /**
     * A student hired into a first job, then a second: $change edits their unsent draft in between.
     *
     * @param \Closure(int, int): void $change gets the student's id and the internship id
     * @return array{string, string} what the second hire answered, and the company afterwards
     */
    private function secondHireAfter(\Closure $change): array
    {
        $this->signInAs('admin', 'admin');
        $first = $this->openJob('First Draft');
        $second = $this->openJob('Second Draft');
        $studentId = $this->signInAs('student', 'student');
        $a = (int) $this->body($this->upload("/api/jobs/$first/apply", []))['my_application']['id'];
        $b = (int) $this->body($this->upload("/api/jobs/$second/apply", []))['my_application']['id'];
        $this->signInAs('admin', 'admin');
        $this->assertSame('created', $this->body($this->setStatus($a, 'hired'))['placement']);
        $internship = (int) $this->sql("SELECT id FROM internship WHERE student_id = $studentId")->fetchColumn();
        $change($studentId, $internship);
        $answer = (string) $this->body($this->setStatus($b, 'hired'))['placement'];

        return [$answer, (string) $this->sql("SELECT company FROM internship WHERE id = $internship")->fetchColumn()];
    }

    public function testAnUnsentInternshipWithASupervisorIsNotOverwrittenByAHire(): void
    {
        [$answer, $company] = $this->secondHireAfter(function (int $student, int $internship): void {
            $this->pdo->exec(
                "UPDATE internship SET supervisor_name = 'Fake Supervisor', supervisor_email = 's@company.example'"
                . " WHERE id = $internship"
            );
        });
        $this->assertSame(['exists', 'Fake Employer First Draft'], [$answer, $company]);
    }

    public function testAnUnsentDraftWithASatisfactionAnswerIsNotOverwrittenByAHire(): void
    {
        [$answer, $company] = $this->secondHireAfter(function (int $student, int $internship): void {
            $this->pdo->exec(
                'INSERT INTO internship_satisfaction (organisation_id, internship_id, user_id, recommend_juniors,'
                . " overall_rating, offered_job) VALUES (1, $internship, $student, 1, 4, 0)"
            );
        });
        $this->assertSame(
            ['exists', 'Fake Employer First Draft'],
            [$answer, $company],
            'the answer stays with the company it was about'
        );
    }

    public function testAnUnsentInternshipWithAUniversitySupervisorIsNotOverwrittenByAHire(): void
    {
        [$answer, $company] = $this->secondHireAfter(function (int $student, int $internship): void {
            $staff = $this->insertUser('uni.supervisor@example.test', 'staff');
            $this->pdo->exec("UPDATE internship SET uni_supervisor_id = $staff WHERE id = $internship");
        });
        $this->assertSame(['exists', 'Fake Employer First Draft'], [$answer, $company]);
    }

    public function testAnUnsentInternshipWithLogbookEntriesIsNotOverwrittenByAHire(): void
    {
        [$answer, $company] = $this->secondHireAfter(function (int $student, int $internship): void {
            $this->pdo->exec(
                'INSERT INTO logbook_entry (organisation_id, internship_id, student_id, week_start, hours, activities,'
                . " learnings) VALUES (1, $internship, $student, '2027-01-04', 10, 'Did things', 'Learned things')"
            );
        });
        $this->assertSame(['exists', 'Fake Employer First Draft'], [$answer, $company]);
    }

    /** @return array<string, array{string, string}> */
    public static function halfFilledSupervisors(): array
    {
        return [
            'a name only' => ['supervisor_name', 'Only A Name'],
            'an email only' => ['supervisor_email', 'only@company.example'],
        ];
    }

    #[DataProvider('halfFilledSupervisors')]
    public function testAnUnsentInternshipWithJustOneSupervisorFieldIsNotOverwrittenEither(
        string $column,
        string $value
    ): void {
        [$answer] = $this->secondHireAfter(function (int $student, int $internship) use ($column, $value): void {
            $this->pdo->exec(
                "UPDATE internship SET $column = " . $this->pdo->quote($value) . " WHERE id = $internship"
            );
        });
        $this->assertSame('exists', $answer);
    }

    public function testAnUnsubmittedEmptyDraftPlacementIsUpdatedToTheNewHire(): void
    {
        $this->signInAs('admin', 'admin');
        $first = $this->openJob('First Intern');
        $this->pdo->exec("UPDATE job_posting SET duration_months = 3 WHERE id = $first");
        $second = $this->openJob('Second Intern');
        $this->pdo->exec("UPDATE job_posting SET duration_months = 2 WHERE id = $second");
        $secondEmployer = (int) $this->sql("SELECT employer_id FROM job_posting WHERE id = $second")->fetchColumn();
        $studentId = $this->signInAs('student', 'student');
        $a = (int) $this->body($this->upload("/api/jobs/$first/apply", []))['my_application']['id'];
        $b = (int) $this->body($this->upload("/api/jobs/$second/apply", []))['my_application']['id'];

        $this->signInAs('admin', 'admin');
        $this->assertSame('created', $this->body($this->setStatus($a, 'hired'))['placement']);
        $this->assertSame('created', $this->body($this->setStatus($b, 'hired'))['placement'], 'the draft is replaced');
        $row = $this->sql("SELECT employer_id, company FROM internship WHERE student_id = $studentId")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame(
            [$secondEmployer, 'Fake Employer Second Intern'],
            [(int) $row['employer_id'], $row['company']]
        );
        $this->assertSame(1, $this->internships($studentId));

        // A submitted placement stays as it is.
        $this->pdo->exec(
            "UPDATE internship SET placement_submitted_at = UTC_TIMESTAMP(3) WHERE student_id = $studentId"
        );
        $third = $this->openJob('Third Intern');
        $this->signInAs('student', 'student');
        $c = (int) $this->body($this->upload("/api/jobs/$third/apply", []))['my_application']['id'];
        $this->signInAs('admin', 'admin');
        $this->assertSame('exists', $this->body($this->setStatus($c, 'hired'))['placement']);
        $this->assertSame('Fake Employer Second Intern', $this->sql(
            "SELECT company FROM internship WHERE student_id = $studentId"
        )->fetchColumn());
    }

    public function testTheJobAndTheEarlierApplicationAreCheckedBeforeTheCvIsRead(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob('Early Checks');
        $closed = $this->openJob('Closed Early');
        $this->pdo->exec("UPDATE job_posting SET status = 'closed' WHERE id = $closed");
        $this->signInAs('student', 'student');
        // The CV builder CV was never saved: the closed job is still the first thing the student hears.
        $this->assertError($this->upload("/api/jobs/$closed/apply", ['cv_source' => 'portal']), 409, 'JOB_CLOSED');
        $this->assertError($this->upload('/api/jobs/999999/apply', ['cv_source' => 'portal']), 404, 'NOT_FOUND');

        $this->assertSame(201, $this->upload("/api/jobs/$job/apply", [])->status);
        $this->assertError($this->upload("/api/jobs/$job/apply", ['cv_source' => 'portal']), 409, 'ALREADY_APPLIED');
    }

    public function testHiringIntoAnInternshipJobGivesTheStudentADraftPlacement(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob('Data Intern');
        $this->pdo->exec("UPDATE job_posting SET duration_months = 3 WHERE id = $job");
        $studentId = $this->signInAs('student', 'student');
        $id = (int) $this->body($this->upload("/api/jobs/$job/apply", []))['my_application']['id'];

        $this->signInAs('admin', 'admin');
        $this->assertSame('none', $this->body($this->setStatus($id, 'offered'))['placement']);
        $this->assertSame(0, $this->internships($studentId));

        $result = $this->body($this->setStatus($id, 'hired'));
        $this->assertSame('created', $result['placement']);
        $row = $this->sql(
            "SELECT company, start_date, end_date, supervisor_email, placement_submitted_at FROM internship"
            . " WHERE student_id = $studentId"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('Fake Employer Data Intern', $row['company']);
        $this->assertNull($row['placement_submitted_at'], 'a draft: the student submits it');
        $this->assertSame('', $row['supervisor_email']);
        $months = (new \DateTimeImmutable($row['start_date']))->diff(new \DateTimeImmutable($row['end_date']))->m;
        $this->assertSame(2, $months, 'three months from the start date, less a day');
        $this->assertSame(1, (int) $this->sql(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'placement.draft_from_hire'"
        )->fetchColumn());

        $this->signInAs('student', 'student');
        $this->assertSame($row['company'], $this->body($this->send('GET', '/api/placement'))['placement']['company']);
    }

    public function testTheDraftPlacementIsLinkedToTheJobsEmployer(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob('Linked Intern');
        $employerId = (int) $this->sql("SELECT employer_id FROM job_posting WHERE id = $job")->fetchColumn();
        $studentId = $this->signInAs('student', 'student');
        $id = (int) $this->body($this->upload("/api/jobs/$job/apply", []))['my_application']['id'];

        $this->signInAs('admin', 'admin');
        $this->setStatus($id, 'hired');
        $this->assertSame($employerId, (int) $this->sql(
            "SELECT employer_id FROM internship WHERE student_id = $studentId"
        )->fetchColumn());
    }

    public function testHiringAnAlumnusIntoAnInternshipJobMakesNoPlacement(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob('Alumni Intern');
        $userId = $this->signInAs('student', 'student');
        $id = (int) $this->body($this->upload("/api/jobs/$job/apply", []))['my_application']['id'];
        $this->pdo->exec("UPDATE `user` SET role = 'alumni' WHERE id = $userId");

        $this->signInAs('admin', 'admin');
        $this->assertSame('none', $this->body($this->setStatus($id, 'hired'))['placement']);
        $this->assertSame(0, $this->internships($userId));
    }

    public function testAStudentWhoAlreadyHasAnInternshipKeepsIt(): void
    {
        $this->signInAs('admin', 'admin');
        $first = $this->openJob('First');
        $second = $this->openJob('Second');
        $studentId = $this->signInAs('student', 'student');
        $a = (int) $this->body($this->upload("/api/jobs/$first/apply", []))['my_application']['id'];
        $b = (int) $this->body($this->upload("/api/jobs/$second/apply", []))['my_application']['id'];

        $this->signInAs('admin', 'admin');
        $this->assertSame('created', $this->body($this->setStatus($a, 'hired'))['placement']);
        // The student submitted the draft: a later hire leaves it alone.
        $this->pdo->exec(
            "UPDATE internship SET placement_submitted_at = UTC_TIMESTAMP(3) WHERE student_id = $studentId"
        );
        $this->assertSame('exists', $this->body($this->setStatus($b, 'hired'))['placement']);
        $companies = $this->sql("SELECT company FROM internship WHERE student_id = $studentId")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['Fake Employer First'], $companies);
    }

    public function testHiringIntoAnotherKindOfJobLeavesThePlacementAlone(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob('Analyst');
        $this->pdo->exec("UPDATE job_posting SET job_type = 'full_time' WHERE id = $job");
        $studentId = $this->signInAs('student', 'student');
        $id = (int) $this->body($this->upload("/api/jobs/$job/apply", []))['my_application']['id'];

        $this->signInAs('admin', 'admin');
        $this->assertSame('none', $this->body($this->setStatus($id, 'hired'))['placement']);
        $this->assertSame(0, $this->internships($studentId));
    }

    public function testOnlyCpdcCanSetAStatus(): void
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob();
        $this->signInAs('student', 'student');
        $id = (int) $this->body($this->upload("/api/jobs/$job/apply", []))['my_application']['id'];
        $this->assertError($this->setStatus($id, 'hired'), 403, 'FORBIDDEN');
        $this->assertSame([], $this->mails());
        $this->assertSame(0, (int) $this->sql('SELECT COUNT(*) FROM internship')->fetchColumn());
    }
}
