<?php

declare(strict_types=1);

namespace Cpdc\Tests\Integration;

/**
 * Part B of the fix round: a placement's company linked to an employer of the list, CPDC's Link to employer action,
 * the grouping by employer, the survey that opens on the end date, and two first saves at once. The test clock
 * (1_800_000_000) is Friday 15 January 2027, 16:00 in Malaysia.
 */
final class PlacementEmployerTest extends HttpTestCase
{
    use SignsInAs;

    private const PLACEMENT = [
        'programme' => 'Bachelor of Fake Studies',
        'company' => 'Fake Engineering Sdn Bhd',
        'business_nature' => 'Information and communication',
        'company_address_1' => '1 Jalan Fake',
        'company_postcode' => '30000',
        'company_state' => 'Perak',
        'company_country' => 'Malaysia',
        'start_date' => '2027-01-04',
        'end_date' => '2027-01-14',
        'batch_month' => 1,
        'batch_year' => 2027,
        'monthly_allowance_rm' => 800,
        'roles_responsibilities' => 'Build and test internal dashboards.',
        'has_hr_contact' => false,
        'supervisor_name' => 'Fake Supervisor',
        'supervisor_email' => 'supervisor@company.example',
        'supervisor_phone' => '012-345 6789',
    ];
    private const SURVEY = ['recommend_juniors' => true, 'overall_rating' => 4, 'offered_job' => false];

    /**
     * @param array<string, mixed> $changes
     * @return array<mixed>
     */
    private function savePlacement(array $changes = [], int $status = 200): array
    {
        $saved = $this->json('PUT', '/api/placement', $changes + self::PLACEMENT);
        $this->assertSame($status, $saved->status, $saved->body);

        return $this->body($saved);
    }

    private function employer(string $name, int $org = 1, bool $active = true): int
    {
        $this->pdo->prepare('INSERT INTO employer (organisation_id, name, active) VALUES (?, ?, ?)')
            ->execute([$org, $name, (int) $active]);

        return (int) $this->pdo->lastInsertId();
    }

    private function linkAudits(): int
    {
        return $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'placement.link_employer'");
    }

    private function employerOf(int $studentId): ?int
    {
        $stmt = $this->pdo->prepare('SELECT employer_id FROM internship WHERE student_id = ?');
        $stmt->execute([$studentId]);
        $value = $stmt->fetchColumn();

        return $value === null ? null : (int) $value;
    }

    // ---- the survey opens on the end date ----

    public function testTheSurveyIsRefusedBeforeTheEndDateAndOpensOnIt(): void
    {
        $this->signInAs('student');
        $mine = $this->savePlacement(['end_date' => '2027-01-16']);
        $this->assertSame(['open' => false, 'opens_on' => '2027-01-16'], $mine['survey']);
        $refused = $this->json('PUT', '/api/placement/satisfaction', self::SURVEY);
        $this->assertError($refused, 409, 'SURVEY_NOT_OPEN');
        $this->assertStringContainsString('16 Jan 2027', $this->body($refused)['error']['message']);
        $this->assertSame(0, $this->countRows('SELECT COUNT(*) FROM internship_satisfaction'));

        // Malaysia's date is the 15th (16:00): the survey opens on the end date itself.
        $mine = $this->savePlacement(['end_date' => '2027-01-15', 'change_reason' => 'date_change']);
        $this->assertSame(['open' => true, 'opens_on' => '2027-01-15'], $mine['survey']);
        $this->assertSame(200, $this->json('PUT', '/api/placement/satisfaction', self::SURVEY)->status);
        $this->assertSame(1, $this->countRows('SELECT COUNT(*) FROM internship_satisfaction'));
    }

    public function testTheSurveyUsesTheMalaysiaDateNotUtc(): void
    {
        // 16:30 UTC on the 15th is 00:30 on the 16th in Malaysia: the day the internship ends there.
        $this->now = (int) gmmktime(16, 30, 0, 1, 15, 2027);
        $this->signInAs('student');
        $this->savePlacement(['end_date' => '2027-01-16']);
        $this->assertSame(200, $this->json('PUT', '/api/placement/satisfaction', self::SURVEY)->status);
        // An hour earlier it is still the 15th in Malaysia, and the same internship was not over.
        $this->now = (int) gmmktime(15, 30, 0, 1, 15, 2027);
        $this->signInAs('student-b');
        $this->savePlacement(['end_date' => '2027-01-16', 'supervisor_email' => 'b@company.example']);
        $this->refused('PUT', '/api/placement/satisfaction', self::SURVEY, 409, 'SURVEY_NOT_OPEN');
    }

    // ---- two first saves at once ----

    public function testAFirstSaveThatMeetsADuplicateRowAnswers409NotA500(): void
    {
        $id = $this->signInAs('student');
        // The other save's row, as this save cannot see it (another organisation's scope), so its INSERT meets the
        // unique key uq_internship_student exactly as the loser of two simultaneous first saves does.
        $other = $this->insertOrganisation('Fake Other University');
        $this->pdo->prepare(
            'INSERT INTO internship (organisation_id, student_id, company, supervisor_name, supervisor_email,'
            . " start_date, end_date) VALUES (?, ?, 'Fake Winner Co', 'X Y', 'x@company.example', '2027-01-04',"
            . " '2027-03-26')"
        )->execute([$other, $id]);

        $this->refused('PUT', '/api/placement', self::PLACEMENT, 409, 'PLACEMENT_BUSY');
        $this->assertSame(1, $this->countRows("SELECT COUNT(*) FROM internship WHERE student_id = $id"));
        $this->assertSame('Fake Winner Co', $this->sql("SELECT company FROM internship WHERE student_id = $id")
            ->fetchColumn(), 'the winner stays untouched');
    }

    // ---- the employer picker for students ----

    public function testAStudentSearchesTheEmployerListByName(): void
    {
        $other = $this->insertOrganisation('Fake Other University');
        $this->employer('Fake Acme Berhad');
        $this->employer('Fake Acme Closed', 1, false);
        $this->employer('Fake Acme Elsewhere', $other);
        $this->signInAs('student');
        $found = $this->body($this->send('GET', '/api/placement/employers', '', ['q' => 'acme']))['items'];
        $this->assertSame(['Fake Acme Berhad'], array_column($found, 'name'));
        $this->assertSame(['id', 'name', 'industry', 'location'], array_keys($found[0]));
        $none = $this->body($this->send('GET', '/api/placement/employers', '', ['q' => 'nothing']));
        $this->assertSame([], $none['items']);
        $this->assertError($this->send('GET', '/api/placement/employers', '', ['q' => 'a']), 400, 'VALIDATION');
        $this->assertError($this->send('GET', '/api/placement/employers'), 400, 'VALIDATION');

        $this->signInAs('staff');
        $this->assertError($this->send('GET', '/api/placement/employers', '', ['q' => 'acme']), 403, 'FORBIDDEN');
    }

    public function testPickingAnEmployerLinksThePlacementAndUsesTheListsName(): void
    {
        $employer = $this->employer('Fake Acme Berhad');
        $id = $this->signInAs('student');
        $mine = $this->savePlacement(['company' => 'acme typed badly', 'employer_id' => $employer]);
        $this->assertSame('Fake Acme Berhad', $mine['placement']['company']);
        $this->assertSame($employer, $mine['placement']['employer_id']);
        $this->assertSame($employer, $this->employerOf($id));

        // Saving again without employer_id keeps the link while the company stays; a change of company text drops it.
        $mine = $this->savePlacement(['company' => 'Fake Acme Berhad', 'change_reason' => 'correction',
            'monthly_allowance_rm' => 900]);
        $this->assertSame($employer, $mine['placement']['employer_id']);
        $mine = $this->savePlacement(['company' => 'Fake Acme Trading', 'change_reason' => 'company_change']);
        $this->assertNull($mine['placement']['employer_id']);
        $this->assertSame('Fake Acme Trading', $mine['placement']['company']);

        $mine = $this->savePlacement(['employer_id' => $employer, 'change_reason' => 'company_change']);
        $this->assertSame($employer, $mine['placement']['employer_id']);
        $this->assertSame(3, $this->countRows('SELECT COUNT(*) FROM internship_change_log'));

        // Only the link changes (null unlinks): it is not part of the history, so no new row.
        $mine = $this->savePlacement(['company' => 'Fake Acme Berhad', 'employer_id' => null,
            'change_reason' => 'correction']);
        $this->assertNull($mine['placement']['employer_id']);
        $this->assertSame('Fake Acme Berhad', $mine['placement']['company']);
        $this->assertSame(3, $this->countRows('SELECT COUNT(*) FROM internship_change_log'));
    }

    public function testASaveThatKeepsTheEmployerIdButTypesAnotherCompanyDropsTheLink(): void
    {
        $employer = $this->employer('Fake Acme Berhad');
        $id = $this->signInAs('student');
        $this->savePlacement(['company' => 'Fake Acme Berhad', 'employer_id' => $employer]);
        $this->assertSame($employer, $this->employerOf($id));

        // Same name in other case and spaces: the link stays.
        $mine = $this->savePlacement(['company' => '  FAKE ACME berhad ', 'employer_id' => $employer,
            'change_reason' => 'correction']);
        $this->assertSame($employer, $mine['placement']['employer_id']);

        $mine = $this->savePlacement(['company' => 'Fake Beta Trading', 'employer_id' => $employer,
            'change_reason' => 'company_change']);
        $this->assertNull($mine['placement']['employer_id']);
        $this->assertSame('Fake Beta Trading', $mine['placement']['company']);
        $this->assertNull($this->employerOf($id));
    }

    public function testASaveThatKeepsTheEmployerIdKeepsTheLinkWhenTheCompanyIsTheEmployersCurrentName(): void
    {
        $employer = $this->employer('Fake Acme Berhad');
        $id = $this->signInAs('student');
        $this->savePlacement(['company' => 'Fake Acme Berhad', 'employer_id' => $employer]);
        $this->pdo->prepare('UPDATE employer SET name = ? WHERE id = ?')->execute(['Fake Acme Group', $employer]);

        // The student picks the renamed employer again: the old text differs, the employer's name matches.
        $mine = $this->savePlacement(['company' => '  fake ACME group ', 'employer_id' => $employer,
            'change_reason' => 'correction']);
        $this->assertSame($employer, $mine['placement']['employer_id']);
        $this->assertSame('Fake Acme Group', $mine['placement']['company'], 'the employer\'s own spelling');
        $this->assertSame($employer, $this->employerOf($id));

        // Saved again with the same typed case: the stored spelling already matches, so no history row is added.
        $logs = $this->countRows('SELECT COUNT(*) FROM internship_change_log');
        $this->savePlacement(['company' => 'FAKE ACME GROUP', 'employer_id' => $employer,
            'change_reason' => 'correction']);
        $this->assertSame($logs, $this->countRows('SELECT COUNT(*) FROM internship_change_log'));
        $this->assertSame('Fake Acme Group', $this->sql("SELECT company FROM internship WHERE student_id = $id")
            ->fetchColumn());
    }

    public function testThePlacementCarriesTheLinkedEmployersCurrentNameOrNull(): void
    {
        $employer = $this->employer('Fake Acme Berhad');
        $this->signInAs('student');
        $mine = $this->savePlacement(['company' => 'acme typed badly', 'employer_id' => $employer]);
        $this->assertSame('Fake Acme Berhad', $mine['placement']['employer_name']);

        $this->pdo->prepare('UPDATE employer SET name = ? WHERE id = ?')->execute(['Fake Acme Group', $employer]);
        $mine = $this->body($this->send('GET', '/api/placement'));
        $this->assertSame('Fake Acme Berhad', $mine['placement']['company'], 'what was stored');
        $this->assertSame('Fake Acme Group', $mine['placement']['employer_name'], 'what the list says now');

        $mine = $this->savePlacement(['company' => 'Typed Again', 'change_reason' => 'company_change']);
        $this->assertNull($mine['placement']['employer_id']);
        $this->assertNull($mine['placement']['employer_name']);
    }

    public function testATypedNameStaysTextAndABadEmployerIsRefused(): void
    {
        $other = $this->insertOrganisation('Fake Other University');
        $foreign = $this->employer('Fake Foreign Co', $other);
        $closed = $this->employer('Fake Closed Co', 1, false);
        $id = $this->signInAs('student');
        foreach ([999999, $foreign, $closed] as $bad) {
            $this->refused('PUT', '/api/placement', ['employer_id' => $bad] + self::PLACEMENT, 400, 'VALIDATION');
        }
        $this->refused('PUT', '/api/placement', ['employer_id' => 'one'] + self::PLACEMENT, 400, 'VALIDATION');
        $this->refused('PUT', '/api/placement', ['employer_id' => 0] + self::PLACEMENT, 400, 'VALIDATION');
        $this->assertSame(0, $this->countRows('SELECT COUNT(*) FROM internship'));

        $mine = $this->savePlacement(['company' => 'A Brand New Company']);
        $this->assertNull($mine['placement']['employer_id']);
        $this->assertNull($this->employerOf($id));
    }

    // ---- CPDC: Link to employer ----

    /** @return array{int, int} the two students' ids */
    private function twoStudentsAtTheSameCompany(): array
    {
        $a = $this->signInAs('student');
        $this->savePlacement(['company' => 'Zed Trading']);
        $this->json('PUT', '/api/placement/satisfaction', self::SURVEY);
        $b = $this->signInAs('student-b');
        $this->savePlacement(['company' => 'ZED TRADING', 'supervisor_email' => 'b@company.example']);
        $this->json('PUT', '/api/placement/satisfaction', ['overall_rating' => 2] + self::SURVEY);

        return [$a, $b];
    }

    public function testCpdcLinksTypedNamesToAnEmployerInBulkAndItIsAudited(): void
    {
        [$a, $b] = $this->twoStudentsAtTheSameCompany();
        $c = $this->signInAs('graduate');
        $this->savePlacement(['company' => 'Zed Trading Sdn Bhd', 'supervisor_email' => 'c@company.example']);
        $employer = $this->employer('Fake Zed Berhad');

        $this->signInAs('admin', 'admin');
        $unlinked = $this->body($this->send('GET', '/api/placements/unlinked'))['items'];
        $this->assertSame(
            [
                ['company' => 'Zed Trading', 'internships' => 2],
                ['company' => 'Zed Trading Sdn Bhd', 'internships' => 1],
            ],
            $unlinked,
            'the same name in two cases is one row'
        );
        $sdn = $this->body($this->send('GET', '/api/placements/unlinked', '', ['q' => 'sdn']))['items'];
        $this->assertSame(['Zed Trading Sdn Bhd'], array_column($sdn, 'company'));
        $found = $this->body($this->send('GET', '/api/placements/employers', '', ['q' => 'Zed']))['items'];
        $this->assertSame([$employer], array_column($found, 'id'));

        $done = $this->json('POST', '/api/placements/link-employer', ['employer_id' => $employer,
            'companies' => ['  zed trading ', 'Zed Trading Sdn Bhd']]);
        $this->assertSame(200, $done->status, $done->body);
        $this->assertSame(['linked' => 3], $this->body($done));
        foreach ([$a, $b, $c] as $student) {
            $this->assertSame($employer, $this->employerOf($student));
        }
        $this->assertSame('Zed Trading', $this->sql("SELECT company FROM internship WHERE student_id = $a")
            ->fetchColumn(), 'what the student typed is kept');
        $audit = $this->sql("SELECT meta_json FROM audit_log WHERE action = 'placement.link_employer'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $audit);
        $this->assertSame(
            ['companies' => ['zed trading', 'zed trading sdn bhd'], 'internships' => 3],
            json_decode((string) $audit[0], true)
        );

        // Nothing left to link: nothing changes and no second audit row.
        $this->assertSame(['linked' => 0], $this->body($this->json(
            'POST',
            '/api/placements/link-employer',
            ['employer_id' => $employer, 'companies' => ['Zed Trading']]
        )));
        $this->assertSame(1, $this->linkAudits());
        $this->assertSame([], $this->body($this->send('GET', '/api/placements/unlinked'))['items']);
    }

    public function testLinkingNeedsPlacementManageAnAnEmployerOfThisOrganisationAndAClosedBody(): void
    {
        $employer = $this->employer('Fake Zed Berhad');
        $other = $this->insertOrganisation('Fake Other University');
        $foreign = $this->employer('Fake Foreign Co', $other);
        $body = ['employer_id' => $employer, 'companies' => ['Zed Trading']];
        foreach (['student', 'staff'] as $persona) {
            $this->signInAs($persona);
            $this->assertError($this->send('GET', '/api/placements/unlinked'), 403, 'FORBIDDEN');
            $this->assertError($this->send('GET', '/api/placements/employers'), 403, 'FORBIDDEN');
            $this->refused('POST', '/api/placements/link-employer', $body, 403, 'FORBIDDEN');
        }
        $this->signOutLocally();
        $this->assertSame(401, $this->send('GET', '/api/placements/unlinked')->status);

        $this->signInAs('admin', 'admin');
        $this->refused('POST', '/api/placements/link-employer', ['employer_id' => $foreign] + $body, 404, 'NOT_FOUND');
        $this->refused('POST', '/api/placements/link-employer', ['employer_id' => 999999] + $body, 404, 'NOT_FOUND');
        $this->refused('POST', '/api/placements/link-employer', ['companies' => []] + $body, 400, 'VALIDATION');
        $this->refused('POST', '/api/placements/link-employer', ['companies' => [' ']] + $body, 400, 'VALIDATION');
        $many = ['companies' => array_fill(0, 101, 'X')] + $body;
        $this->refused('POST', '/api/placements/link-employer', $many, 400, 'VALIDATION');
        $this->refused('POST', '/api/placements/link-employer', ['extra' => 1] + $body, 400, 'VALIDATION');
        $this->refused('POST', '/api/placements/link-employer', ['companies' => ['Zed Trading']], 400, 'VALIDATION');
        $this->assertSame(0, $this->linkAudits());
    }

    public function testCpdcCannotLinkToAClosedEmployer(): void
    {
        $closed = $this->employer('Fake Closed Co', 1, false);
        $id = $this->signInAs('student');
        $this->savePlacement(['company' => 'Zed Trading']);
        $this->signInAs('admin', 'admin');
        $this->refused(
            'POST',
            '/api/placements/link-employer',
            ['employer_id' => $closed, 'companies' => ['Zed Trading']],
            404,
            'NOT_FOUND'
        );
        $this->assertNull($this->employerOf($id));
        $this->assertSame(0, $this->linkAudits());
    }

    public function testLinkingNeverTouchesAnotherOrganisationsPlacements(): void
    {
        $employer = $this->employer('Fake Zed Berhad');
        $other = $this->insertOrganisation('Fake Other University');
        $stranger = $this->insertUser('stranger@other.example', 'student', $other);
        $this->pdo->prepare(
            'INSERT INTO internship (organisation_id, student_id, company, supervisor_name, supervisor_email,'
            . " start_date, end_date) VALUES (?, ?, 'Zed Trading', 'X Y', 'x@company.example', '2027-01-04',"
            . " '2027-03-26')"
        )->execute([$other, $stranger]);
        $this->signInAs('admin', 'admin');
        $this->assertSame(['linked' => 0], $this->body($this->json(
            'POST',
            '/api/placements/link-employer',
            ['employer_id' => $employer, 'companies' => ['Zed Trading']]
        )));
        $this->assertNull($this->employerOf($stranger));
        $this->assertSame([], $this->body($this->send('GET', '/api/placements/unlinked'))['items']);
    }

    // ---- grouping by employer ----

    public function testSatisfactionGroupsByEmployerWhenLinkedElseByTheTypedName(): void
    {
        $this->twoStudentsAtTheSameCompany();
        $this->signInAs('graduate');
        $this->savePlacement(['company' => 'Zed Trading Sdn Bhd', 'supervisor_email' => 'c@company.example']);
        $this->json('PUT', '/api/placement/satisfaction', ['overall_rating' => 5] + self::SURVEY);
        $employer = $this->employer('Fake Zed Berhad');

        $this->signInAs('admin', 'admin');
        $before = $this->body($this->send('GET', '/api/placements/satisfaction'))['companies'];
        $this->assertSame(
            ['Zed Trading' => 2, 'Zed Trading Sdn Bhd' => 1],
            array_column($before, 'responses', 'company')
        );

        $this->json('POST', '/api/placements/link-employer', ['employer_id' => $employer,
            'companies' => ['Zed Trading', 'Zed Trading Sdn Bhd']]);
        $after = $this->body($this->send('GET', '/api/placements/satisfaction'));
        $this->assertCount(1, $after['companies'], 'three typed spellings, one employer');
        $this->assertSame('Fake Zed Berhad', $after['companies'][0]['company']);
        $this->assertSame(3, $after['companies'][0]['responses']);
        $this->assertSame(3, $after['total']['responses']);
        $linked = $this->body($this->send('GET', '/api/placements', '', ['company' => 'Zed Berhad']));
        $this->assertSame(3, $linked['total'], 'the company filter finds the employer name too');
        $this->assertSame('Fake Zed Berhad', $linked['items'][0]['employer_name']);

        $csv = $this->send('GET', '/api/placements/export/satisfaction');
        $this->assertStringContainsString('"Linked employer"', $csv->body);
        $this->assertSame(3, substr_count($csv->body, '"Fake Zed Berhad"'));
        $visits = $this->send('GET', '/api/placements/export/visits');
        $this->assertStringContainsString('"Linked employer"', $visits->body);
        $this->assertSame(3, substr_count($visits->body, '"Fake Zed Berhad"'));
    }

    public function testTheAnalyticsTopCompaniesGroupByEmployerToo(): void
    {
        $this->twoStudentsAtTheSameCompany();
        $this->signInAs('admin', 'admin');
        $top = fn (): array => array_column(
            $this->body($this->send('GET', '/api/analytics/overview'))['internship']['top_companies'],
            'count',
            'label'
        );
        $this->assertSame(['Zed Trading' => 2], $top(), 'two spellings of one lowercased name');
        $employer = $this->employer('Fake Zed Berhad');
        $this->json('POST', '/api/placements/link-employer', ['employer_id' => $employer,
            'companies' => ['Zed Trading']]);
        $this->assertSame(['Fake Zed Berhad' => 2], $top());
    }
}
