<?php

declare(strict_types=1);

namespace Cpdc\Tests\Integration;

/** Part C: CPDC's survey comments and CSV hide programme and semester for groups under five. */
final class SurveyPrivacyTest extends HttpTestCase
{
    use SignsInAs;

    private int $cycle = 0;

    /** CPDC opens a round, then $big students of one programme and $few of another send a response with a comment. */
    private function respond(int $big, int $few, int $padding = 0): void
    {
        $this->signInAs('admin', 'admin');
        $round = ['title' => 'Fake Survey', 'academic_year' => '2026/2027'];
        $created = $this->json('POST', '/api/surveys/manage', $round);
        $this->cycle = (int) $this->body($created)['id'];
        $this->json('PATCH', "/api/surveys/manage/{$this->cycle}/status", ['status' => 'open']);
        $insertUser = $this->pdo->prepare(
            "INSERT INTO `user` (organisation_id, email, display_name, role, active) VALUES (1, ?, ?, 'student', 1)"
        );
        $insertResponse = $this->pdo->prepare(
            'INSERT INTO survey_response (organisation_id, cycle_id, user_id, status, faculty, programme, semester,'
            . " answers_json, comments_json, submitted_at) VALUES (1, ?, ?, 'submitted', 'Faculty of Fake Studies', ?,"
            . " ?, '{}', ?, UTC_TIMESTAMP(3))"
        );
        // Drafts first, so the ids of the sent responses do not start at 1 (a draft never reaches the CSV).
        for ($p = 0; $p < $padding; $p++) {
            $insertUser->execute(["pad$p@example.test", "Fake Pad $p"]);
            $this->pdo->prepare(
                'INSERT INTO survey_response (organisation_id, cycle_id, user_id, status, answers_json, comments_json)'
                . " VALUES (1, ?, ?, 'draft', '{}', '{}')"
            )->execute([$this->cycle, (int) $this->pdo->lastInsertId()]);
        }
        $n = 0;
        $groups = [['Bachelor of Big Programme', 3, $big], ['Diploma of Tiny Programme', 1, $few]];
        foreach ($groups as [$name, $sem, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $n++;
                $insertUser->execute(["fake$n@example.test", "Fake Student $n"]);
                $insertResponse->execute([
                    $this->cycle, (int) $this->pdo->lastInsertId(), $name, $sem, json_encode(['skills' => "wish $n"]),
                ]);
            }
        }
    }

    public function testCommentsFromASmallGroupShowSmallGroupAndALargeGroupStaysNamed(): void
    {
        $this->respond(5, 2);
        $path = "/api/surveys/manage/{$this->cycle}/comments";
        $items = $this->body($this->send('GET', $path, '', ['section' => 'skills']))['items'];
        $this->assertCount(7, $items);
        $big = array_values(array_filter($items, static fn (array $i): bool => $i['programme'] !== 'Small group'));
        $small = array_values(array_filter($items, static fn (array $i): bool => $i['programme'] === 'Small group'));
        $this->assertCount(5, $big);
        $this->assertSame(['Bachelor of Big Programme', 3], [$big[0]['programme'], $big[0]['semester']]);
        $this->assertCount(2, $small);
        $this->assertNull($small[0]['semester']);
        $this->assertStringNotContainsString('Tiny', (string) json_encode($items));
    }

    public function testTheCsvHidesProgrammeAndSemesterOfASmallGroupOnEveryRow(): void
    {
        $this->respond(5, 4);
        $csv = $this->send('GET', "/api/surveys/manage/{$this->cycle}/export");
        $this->assertSame(200, $csv->status);
        $this->assertStringNotContainsString('Tiny', $csv->body);
        $this->assertSame(5, substr_count($csv->body, '"Bachelor of Big Programme","3"'));
        $this->assertSame(4, substr_count($csv->body, '"Small group","Small group"'));
    }

    public function testASmallGroupLosesItsFacultyTimeAndIdSoItCannotBeWorkedOut(): void
    {
        $this->respond(5, 2);
        $items = $this->body($this->send(
            'GET',
            "/api/surveys/manage/{$this->cycle}/comments",
            '',
            ['section' => 'skills']
        ))['items'];
        $small = array_values(array_filter($items, static fn (array $i): bool => $i['programme'] === 'Small group'));
        $this->assertSame(
            ['Small group', 'Small group'],
            array_column($small, 'faculty'),
            'two hidden rows in one faculty would point to the two outside the big group'
        );
        $csv = $this->send('GET', "/api/surveys/manage/{$this->cycle}/export");
        $lines = explode("\r\n", trim($csv->body));
        $this->assertStringStartsWith("\u{FEFF}\"No.\",\"Submitted on (Malaysia date)\"", $lines[0]);
        $this->assertMatchesRegularExpression('/^"\d+","\d{4}-\d{2}-\d{2}","/', $lines[1], 'date only, no time');
        $this->assertSame(2, substr_count($csv->body, '"Small group","Small group","Small group"'));
    }

    public function testTheCsvRowNumberIsNeverTheResponseId(): void
    {
        $this->respond(5, 0, 7);
        $ids = array_map('intval', $this->sql(
            "SELECT id FROM survey_response WHERE cycle_id = {$this->cycle} AND status = 'submitted'"
        )->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertCount(5, $ids);
        sort($ids);
        $this->assertGreaterThan(7, $ids[0] ?? 0, 'the ids must not start at 1');

        $csv = $this->send('GET', "/api/surveys/manage/{$this->cycle}/export");
        $lines = explode("\r\n", trim($csv->body));
        array_shift($lines);
        $numbers = array_map(static fn (string $l): int => (int) trim(explode(',', $l)[0], '"'), $lines);
        sort($numbers);
        $this->assertSame([1, 2, 3, 4, 5], $numbers);
    }

    public function testAGroupOfFourBecomesVisibleOnlyWhenAFifthSendsAResponse(): void
    {
        $this->respond(4, 0);
        $csv = $this->send('GET', "/api/surveys/manage/{$this->cycle}/export");
        $this->assertSame(4, substr_count($csv->body, '"Small group","Small group"'));
        $this->assertStringNotContainsString('Big Programme', $csv->body);
        $this->pdo->prepare("INSERT INTO `user` (organisation_id, email, display_name, role, active)"
            . " VALUES (1, 'fifth@example.test', 'Fake Fifth', 'student', 1)")->execute();
        $this->pdo->prepare(
            'INSERT INTO survey_response (organisation_id, cycle_id, user_id, status, faculty, programme, semester,'
            . " answers_json, comments_json, submitted_at) VALUES (1, ?, ?, 'submitted', 'Faculty of Fake Studies',"
            . " 'Bachelor of Big Programme', 3, '{}', '{}', UTC_TIMESTAMP(3))"
        )->execute([$this->cycle, (int) $this->pdo->lastInsertId()]);
        $csv = $this->send('GET', "/api/surveys/manage/{$this->cycle}/export");
        $this->assertSame(5, substr_count($csv->body, '"Bachelor of Big Programme","3"'));
        $this->assertStringNotContainsString('Small group', $csv->body);
    }
}
