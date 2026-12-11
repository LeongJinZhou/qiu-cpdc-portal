<?php

declare(strict_types=1);

namespace Cpdc\Tests\Integration;

use Cpdc\Interview\InterviewService;

/**
 * Part C: CPDC keeps the skill areas, workshops and career-path steps are tagged with them, a student practises an
 * interview for a job applied for, and CPDC downloads the jobs funnel. The test clock is 2027-01-15 08:00 UTC.
 */
final class PartCGrowthTest extends ModuleTestCase
{
    /** @param array<string, mixed> $data */
    private function refused(string $method, string $path, array $data, int $status, string $code): void
    {
        $this->assertError($this->json($method, $path, $data), $status, $code);
    }

    /** @return list<array<string, mixed>> */
    private function areas(): array
    {
        return $this->body($this->send('GET', '/api/skills/manage'))['items'];
    }

    /** @return list<string> the names the pickers offer (areas not retired) */
    private function pickerNames(): array
    {
        return array_column($this->body($this->send('GET', '/api/skills/areas'))['areas'], 'name');
    }

    private function areaId(string $name): int
    {
        return (int) array_column($this->areas(), 'id', 'name')[$name];
    }

    // ---- the skill-area screen ----

    public function testCpdcAddsRenamesReordersAndRetiresAreasAndEachChangeIsAudited(): void
    {
        $this->signInAs('admin', 'admin');
        $this->assertCount(8, $this->areas());
        $added = $this->json('POST', '/api/skills/manage', ['name' => ' Creativity ', 'description' => 'New ideas.']);
        $this->assertSame(201, $added->status, $added->body);
        $items = $this->body($added)['items'];
        $this->assertSame('Creativity', end($items)['name'], 'a new area goes to the end');
        $creativity = $this->areaId('Creativity');

        $this->refused('POST', '/api/skills/manage', ['name' => 'Creativity'], 400, 'VALIDATION');
        $this->refused('POST', '/api/skills/manage', ['name' => ' '], 400, 'VALIDATION');
        $this->refused('POST', '/api/skills/manage', ['name' => 'x', 'extra' => 1], 400, 'VALIDATION');

        $renamed = $this->json('PUT', "/api/skills/manage/$creativity", ['name' => 'Creative thinking']);
        $this->assertSame(200, $renamed->status, $renamed->body);
        $this->refused('PUT', "/api/skills/manage/$creativity", ['name' => 'Teamwork'], 400, 'VALIDATION');

        $order = array_column(array_filter($this->areas(), static fn (array $a): bool => !$a['retired']), 'id');
        $reordered = $this->json('PUT', '/api/skills/manage/order', ['ids' => array_reverse($order)]);
        $this->assertSame(200, $reordered->status, $reordered->body);
        $this->assertSame(array_reverse($order), array_column($this->body($reordered)['items'], 'id'));
        $this->refused('PUT', '/api/skills/manage/order', ['ids' => array_slice($order, 1)], 400, 'VALIDATION');

        $retired = $this->json('PATCH', "/api/skills/manage/$creativity", ['retired' => true]);
        $this->assertSame(200, $retired->status, $retired->body);
        $last = array_values(array_filter($this->body($retired)['items'], static fn (array $a): bool => $a['retired']));
        $this->assertSame(['Creative thinking'], array_column($last, 'name'));

        foreach (['create', 'update', 'reorder', 'retire'] as $action) {
            $this->assertSame(1, (int) $this->sql("SELECT COUNT(*) FROM audit_log WHERE action = 'skills.area_$action'")
                ->fetchColumn(), $action);
        }
    }

    public function testOnlyAdminAndSuperadminManageTheAreas(): void
    {
        $this->signInAs('staff', 'staff');
        $this->assertError($this->send('GET', '/api/skills/manage'), 403, 'FORBIDDEN');
        $this->assertError($this->json('POST', '/api/skills/manage', ['name' => 'Nope']), 403, 'FORBIDDEN');
        $this->signInAs('student', 'student');
        $this->assertError($this->send('GET', '/api/skills/manage'), 403, 'FORBIDDEN');
        $this->assertError($this->json('PUT', '/api/skills/manage/order', ['ids' => [1]]), 403, 'FORBIDDEN');
        $this->signInAs('superadmin', 'superadmin');
        $this->assertSame(200, $this->send('GET', '/api/skills/manage')->status);
    }

    public function testARetiredAreaKeepsOldRatingsAndLeavesNewRatingsAndPickers(): void
    {
        $communication = $this->area('Communication');
        $teamwork = $this->area('Teamwork');
        $this->signInAs('student', 'student');
        $old = $this->json('POST', '/api/skills/assessments', ['ratings' => [
            ['area_id' => $communication, 'level' => 3], ['area_id' => $teamwork, 'level' => 4],
        ]]);
        $this->assertSame(201, $old->status, $old->body);

        $this->signInAs('admin', 'admin');
        $this->assertSame(200, $this->json('PATCH', "/api/skills/manage/$teamwork", ['retired' => true])->status);
        $row = array_column($this->areas(), null, 'name')['Teamwork'];
        $this->assertSame([true, 1], [$row['retired'], $row['ratings']]);
        $this->assertNotContains('Teamwork', $this->pickerNames());

        $this->signInAs('student', 'student');
        $skills = $this->body($this->send('GET', '/api/skills'));
        $this->assertNotContains('Teamwork', array_column($skills['areas'], 'name'));
        $this->assertSame(['Teamwork'], array_column($skills['retired_areas'], 'name'));
        $this->assertSame(4, $skills['history'][0]['ratings'][(string) $teamwork], 'the old rating is still there');
        $this->assertError(
            $this->json('POST', '/api/skills/assessments', ['ratings' => [['area_id' => $teamwork, 'level' => 2]]]),
            400,
            'VALIDATION'
        );

        $this->signInAs('admin', 'admin');
        $this->assertSame(200, $this->json('PATCH', "/api/skills/manage/$teamwork", ['retired' => false])->status);
        $this->assertContains('Teamwork', $this->pickerNames());
    }

    public function testTheLastAreaInUseCannotBeRetired(): void
    {
        $this->signInAs('admin', 'admin');
        $ids = array_column($this->areas(), 'id');
        $keep = array_pop($ids);
        foreach ($ids as $id) {
            $this->assertSame(200, $this->json('PATCH', "/api/skills/manage/$id", ['retired' => true])->status);
        }
        $last = $this->json('PATCH', "/api/skills/manage/$keep", ['retired' => true]);
        $this->assertError($last, 409, 'LAST_SKILL_AREA');
    }

    // ---- workshops and career-path steps ----

    /** @param list<int> $areaIds */
    private function workshop(array $areaIds, string $title = 'CV clinic', string $start = '2027-01-16T10:00'): int
    {
        $created = $this->json('POST', '/api/workshops', [
            'title' => $title, 'starts_at' => $start, 'ends_at' => substr($start, 0, 11) . '12:00',
            'mode' => 'in_person', 'venue' => 'Fake Hall 1', 'capacity' => 30,
            'audience' => ['student', 'staff', 'alumni'],
            'skill_area_ids' => $areaIds,
        ]);
        $this->assertSame(201, $created->status, $created->body);

        return (int) $this->body($created)['id'];
    }

    public function testWorkshopsAreTaggedWithSkillAreasAndTheStudentSeesThemOnTheSkillsPage(): void
    {
        $communication = $this->area('Communication');
        $leadership = $this->area('Leadership');
        $this->signInAs('admin', 'admin');
        $clinic = $this->workshop([$communication], 'CV clinic');
        $other = $this->workshop([], 'Chess club');
        $tagged = $this->body($this->send('GET', "/api/workshops/$clinic"));
        $this->assertSame([['id' => $communication, 'name' => 'Communication']], $tagged['skill_areas']);
        $this->assertSame([], $this->body($this->send('GET', "/api/workshops/$other"))['skill_areas']);

        // Editing without the field leaves the tags; with it, replaces them.
        $edit = ['title' => 'CV clinic', 'starts_at' => '2027-01-16T10:00', 'ends_at' => '2027-01-16T12:00',
            'mode' => 'in_person', 'venue' => 'Fake Hall 1', 'capacity' => 30, 'audience' => ['student']];
        $this->assertSame(200, $this->json('PUT', "/api/workshops/$clinic", $edit)->status);
        $this->assertCount(1, $this->body($this->send('GET', "/api/workshops/$clinic"))['skill_areas']);
        $this->refused('PUT', "/api/workshops/$clinic", $edit + ['skill_area_ids' => [999999]], 400, 'VALIDATION');
        $this->assertSame(200, $this->json('PUT', "/api/workshops/$clinic", $edit
            + ['skill_area_ids' => [$communication, $leadership]])->status);
        $this->assertCount(2, $this->body($this->send('GET', "/api/workshops/$clinic"))['skill_areas']);
        $this->assertSame(200, $this->json('PUT', "/api/workshops/$clinic", $edit
            + ['skill_area_ids' => [$communication]])->status);

        // A student attends one (later in the past) and sees another one coming.
        $student = $this->signInAs('student', 'student');
        $this->assertSame(200, $this->json('POST', "/api/workshops/$clinic/rsvp")->status);
        $this->pdo->prepare('UPDATE workshop_rsvp SET checked_in_at = UTC_TIMESTAMP(3) WHERE user_id = ?')
            ->execute([$student]);
        $this->signInAs('admin', 'admin');
        $next = $this->workshop([$communication], 'Public speaking', '2027-02-20T10:00');
        $this->signInAs('student', 'student');
        $growth = $this->body($this->send('GET', '/api/skills'))['growth'];
        $this->assertSame(['CV clinic'], array_column($growth[(string) $communication]['attended'], 'title'));
        $upcoming = $growth[(string) $communication]['upcoming'];
        $this->assertSame(['CV clinic', 'Public speaking'], array_column($upcoming, 'title'));
        $this->assertArrayNotHasKey((string) $leadership, $growth);
        $this->assertSame('2027-02-20T10:00', $growth[(string) $communication]['upcoming'][1]['starts_local']);
        $this->assertNotSame(0, $next);

        // Someone else's attendance is never shown.
        $this->signInAs('student-b', 'student');
        $theirs = $this->body($this->send('GET', '/api/skills'))['growth'];
        $this->assertSame([], $theirs[(string) $communication]['attended']);

        // The workshop is cancelled: the student no longer sees it as upcoming.
        $this->signInAs('admin', 'admin');
        $this->assertSame(200, $this->json('POST', "/api/workshops/$next/cancel")->status);
        $this->signInAs('student-b', 'student');
        $theirs = $this->body($this->send('GET', '/api/skills'))['growth'];
        $this->assertSame(['CV clinic'], array_column($theirs[(string) $communication]['upcoming'], 'title'));
    }

    public function testOnlyAttendanceOfAPublishedWorkshopWithAnRsvpThatStandsCountsAsAttended(): void
    {
        $communication = $this->area('Communication');
        $this->signInAs('admin', 'admin');
        $kept = $this->workshop([$communication], 'Kept clinic');
        $rsvpCancelled = $this->workshop([$communication], 'Withdrawn clinic', '2027-01-17T10:00');
        $workshopCancelled = $this->workshop([$communication], 'Cancelled clinic', '2027-01-18T10:00');
        $student = $this->signInAs('student', 'student');
        foreach ([$kept, $rsvpCancelled, $workshopCancelled] as $workshop) {
            $this->assertSame(200, $this->json('POST', "/api/workshops/$workshop/rsvp")->status);
        }
        $this->pdo->exec('UPDATE workshop_rsvp SET checked_in_at = UTC_TIMESTAMP(3) WHERE user_id = ' . $student);
        $this->pdo->exec("UPDATE workshop_rsvp SET status = 'cancelled' WHERE workshop_id = $rsvpCancelled");
        $this->pdo->exec("UPDATE workshop SET status = 'cancelled' WHERE id = $workshopCancelled");

        $growth = $this->body($this->send('GET', '/api/skills'))['growth'];
        $this->assertSame(['Kept clinic'], array_column($growth[(string) $communication]['attended'], 'title'));
    }

    public function testTheProgrammeOfAPathMatchesTheProfileDespiteSpacesAtTheEnds(): void
    {
        $communication = $this->area('Communication');
        $this->signInAs('admin', 'admin');
        $this->json('POST', '/api/career-paths', [
            'programme' => 'Bachelor of Fake Studies', 'title' => 'Analyst', 'skills' => [], 'steps' => [
                ['title' => 'Join a society', 'skill_area_ids' => [$communication]],
            ],
        ]);
        $student = $this->signInAs('student', 'student');
        $this->json('PUT', '/api/profile', ['fields' => ['programme' => 'Bachelor of Fake Studies']]);
        $this->pdo->prepare('UPDATE career_profile SET programme = ? WHERE user_id = ?')
            ->execute(['  Bachelor of Fake Studies ', $student]);
        $this->pdo->exec("UPDATE career_path SET programme = ' Bachelor of Fake Studies  '");

        $growth = $this->body($this->send('GET', '/api/skills'))['growth'];
        $this->assertSame(['Join a society'], array_column($growth[(string) $communication]['steps'], 'title'));
    }

    public function testCareerPathStepsShowTheirSkillAreas(): void
    {
        $communication = $this->area('Communication');
        $this->signInAs('admin', 'admin');
        $created = $this->json('POST', '/api/career-paths', [
            'programme' => 'Bachelor of Fake Studies', 'title' => 'Analyst', 'skills' => ['SQL'], 'steps' => [
                ['title' => 'Join a society', 'skill_area_ids' => [$communication]],
                ['title' => 'Learn SQL'],
            ],
        ]);
        $this->assertSame(201, $created->status, $created->body);
        $path = $this->body($created)['paths'][0];
        $this->assertSame([['id' => $communication, 'name' => 'Communication']], $path['steps'][0]['skill_areas']);
        $this->assertSame([], $path['steps'][1]['skill_areas']);

        // A step sent with its id and without the field keeps its areas; with the field, replaces them.
        $steps = [['id' => $path['steps'][0]['id'], 'title' => 'Join a society'], ['title' => 'Learn SQL']];
        $kept = $this->json('PUT', "/api/career-paths/{$path['id']}", [
            'programme' => 'Bachelor of Fake Studies', 'title' => 'Analyst', 'skills' => ['SQL'], 'steps' => $steps,
        ]);
        $this->assertCount(1, $this->body($kept)['paths'][0]['steps'][0]['skill_areas']);
        $this->refused('PUT', "/api/career-paths/{$path['id']}", [
            'programme' => 'Bachelor of Fake Studies', 'title' => 'Analyst', 'skills' => [],
            'steps' => [['title' => 'x', 'skill_area_ids' => [999999]]],
        ], 400, 'VALIDATION');

        $this->signInAs('student', 'student');
        $this->json('PUT', '/api/profile', ['fields' => ['programme' => 'Bachelor of Fake Studies']]);
        $shown = $this->body($this->send('GET', '/api/career-paths'))['paths'][0]['steps'][0];
        $this->assertSame('Communication', $shown['skill_areas'][0]['name']);
        $growth = $this->body($this->send('GET', '/api/skills'))['growth'];
        $this->assertSame(['Join a society'], array_column($growth[(string) $communication]['steps'], 'title'));
    }

    public function testARetiredAreaCannotBeNewlyTaggedButStaysOnWhatAlreadyHasIt(): void
    {
        $communication = $this->area('Communication');
        $this->signInAs('admin', 'admin');
        $id = $this->workshop([$communication]);
        $this->json('PATCH', "/api/skills/manage/$communication", ['retired' => true]);
        $edit = ['title' => 'CV clinic', 'starts_at' => '2027-01-16T10:00', 'ends_at' => '2027-01-16T12:00',
            'mode' => 'in_person', 'venue' => 'Fake Hall 1', 'capacity' => 30, 'audience' => ['student']];
        $this->assertSame(200, $this->json('PUT', "/api/workshops/$id", $edit + ['skill_area_ids' => [$communication]])
            ->status, 'already linked: may stay');
        $other = $this->workshop([]);
        $tag = $edit + ['skill_area_ids' => [$communication]];
        $this->refused('PUT', "/api/workshops/$other", $tag, 400, 'VALIDATION');
    }

    public function testARetiredAreaCannotBeNewlyAskedForByAJobButStaysOnTheJobThatHasIt(): void
    {
        $communication = $this->area('Communication');
        $teamwork = $this->area('Teamwork');
        $this->signInAs('admin', 'admin');
        $job = $this->openJob('Has It', '2030-12-31', [['area_id' => $communication, 'level' => 2]]);
        $this->json('PATCH', "/api/skills/manage/$communication", ['retired' => true]);
        $employer = (int) $this->body($this->json('POST', '/api/employers', ['name' => 'Fake Skills Co']))['id'];
        $base = ['employer_id' => $employer, 'title' => 'T', 'job_type' => 'internship', 'location' => 'Ipoh',
            'closing_date' => '2030-12-31', 'description' => 'D'];

        $kept = $this->json('PUT', "/api/jobs/manage/$job", $base + ['skills' => [
            ['area_id' => $communication, 'level' => 3], ['area_id' => $teamwork, 'level' => 1],
        ]]);
        $this->assertSame(204, $kept->status, $kept->body);
        $this->refused('POST', '/api/jobs/manage', $base + ['skills' => [
            ['area_id' => $communication, 'level' => 3],
        ]], 400, 'VALIDATION');
        $other = $this->openJob('Has None');
        $this->refused('PUT', "/api/jobs/manage/$other", $base + ['skills' => [
            ['area_id' => $communication, 'level' => 3],
        ]], 400, 'VALIDATION');
    }

    public function testASkillAreaNameIsUniqueAndItsDuplicateAnswers400(): void
    {
        $this->signInAs('admin', 'admin');
        $this->refused('POST', '/api/skills/manage', ['name' => 'teamwork', 'description' => ''], 400, 'VALIDATION');
        $id = $this->area('Leadership');
        $this->refused('PUT', "/api/skills/manage/$id", ['name' => 'Teamwork', 'description' => ''], 400, 'VALIDATION');
    }

    // ---- interview practice from an application ----

    private function applyTo(string $title = 'Data Intern'): int
    {
        $this->signInAs('admin', 'admin');
        $job = $this->openJob($title);
        $this->signInAs('student', 'student');
        $applied = $this->upload("/api/jobs/$job/apply", [], ['cv' => self::PDF]);
        $this->assertSame(201, $applied->status, $applied->body);

        return (int) $this->body($applied)['my_application']['id'];
    }

    public function testAStudentPractisesForAJobTheyAppliedForAndNobodyElseCan(): void
    {
        $application = $this->applyTo();
        $started = $this->json('POST', "/api/applications/$application/practise");
        $this->assertSame(201, $started->status, $started->body);
        $session = $this->body($started);
        $this->assertSame('Data Intern (Internship)', $session['field']);
        $this->assertGreaterThan(0, count($session['items']));
        $this->assertSame(1, (int) $this->sql(
            'SELECT COUNT(*) FROM interview_session s JOIN job_application a ON a.job_id = s.job_id'
            . " WHERE a.id = $application"
        )->fetchColumn());

        // The AI driver path and the daily cap are the same as for any session.
        $item = $session['items'][0]['id'];
        $answer = $this->json('POST', "/api/interview/sessions/{$session['id']}/items/$item/answer", [
            'answer' => 'In my final year project the situation was a late dataset. My task was to clean it.'
                . ' My action was to write scripts, and as a result we finished 2 weeks early.',
        ]);
        $this->assertSame(200, $answer->status, $answer->body);

        $this->signInAs('student-b', 'student');
        $this->assertError($this->json('POST', "/api/applications/$application/practise"), 404, 'NOT_FOUND');
        $this->assertError($this->json('POST', '/api/applications/999999/practise'), 404, 'NOT_FOUND');
        $this->signInAs('staff', 'staff');
        $this->assertError($this->json('POST', "/api/applications/$application/practise"), 403, 'FORBIDDEN');
        $this->jar = [];
        $this->assertError($this->json('POST', "/api/applications/$application/practise"), 401, 'UNAUTHENTICATED');
    }

    public function testThePracticeFieldHoldsTheJobTitleAndTypeWithinTheColumn(): void
    {
        $this->assertSame('Data Intern (Internship)', InterviewService::jobField('Data Intern', 'internship'));
        $this->assertSame('Cook (Part-time)', InterviewService::jobField(' Cook ', 'part_time'));
        $long = InterviewService::jobField(str_repeat('Senior Data Engineer ', 10), 'full_time');
        $this->assertSame(80, mb_strlen($long));
        $this->assertStringEndsWith('… (Full-time)', $long);
    }

    // ---- the jobs funnel CSV ----

    public function testTheJobsFunnelCsvHasOneRowPerJobWithStagesAndIsAudited(): void
    {
        $application = $this->applyTo('=Data Intern');
        $this->signInAs('admin', 'admin');
        // Part A: a status change answers 200 with {changed, placement, emailed}.
        $this->assertSame(200, $this->setStatus($application, 'shortlisted')->status);
        $csv = $this->send('GET', '/api/analytics/export', '', ['report' => 'jobs']);
        $this->assertSame(200, $csv->status, $csv->body);
        $disposition = implode('', (array) $csv->headers['Content-Disposition']);
        $this->assertStringContainsString('jobs-funnel-2027-01-15.csv', $disposition);
        $lines = explode("\r\n", trim($csv->body));
        $this->assertCount(2, $lines, 'header and one job');
        $this->assertStringContainsString(
            '"Job","Employer","Type","Status","Closing date","Posted (Malaysia time)","Applications","Submitted",'
            . '"Reviewing","Shortlisted","Interview","Offered","Hired","Rejected","Withdrawn"',
            $lines[0]
        );
        $this->assertStringContainsString('"\'=Data Intern"', $lines[1], 'formula escaped');
        $this->assertStringContainsString('"Internship","Open"', $lines[1]);
        $this->assertStringEndsWith('"1","0","0","1","0","0","0","0","0"', $lines[1]);
        $this->assertSame(1, (int) $this->sql("SELECT COUNT(*) FROM audit_log WHERE action = 'analytics.export'"
            . " AND target = 'jobs_funnel'")->fetchColumn());

        // The filters apply: a faculty nobody belongs to leaves only the header.
        $none = $this->send('GET', '/api/analytics/export', '', ['report' => 'jobs', 'faculty' => 'Nowhere']);
        $this->assertCount(1, explode("\r\n", trim($none->body)));

        $this->signInAs('student', 'student');
        $this->assertError($this->send('GET', '/api/analytics/export', '', ['report' => 'jobs']), 403, 'FORBIDDEN');
    }
}
