<?php

declare(strict_types=1);

namespace Cpdc\Tests\Integration;

use Cpdc\Http\ApiError;
use Cpdc\Jobs\SkillRequirements;
use Cpdc\Skills\SkillAreaAdmin;
use Cpdc\Tests\RecordingPdo;
use PDO;

/** Skill area writes: lock order, and which database errors become a plain answer. */
final class SkillAreaAdminTest extends DbTestCase
{
    /** @return array{id: int, organisation_id: int} an account made on the recorder's own connection and transaction */
    private function admin(RecordingPdo $recorder): array
    {
        $recorder->exec(
            "INSERT INTO `user` (organisation_id, email, display_name, role, active)"
            . " VALUES (1, 'skill.admin@example.test', 'Fake Admin', 'admin', 1)"
        );

        return ['id' => (int) $recorder->lastInsertId(), 'organisation_id' => 1];
    }

    public function testRetiringLocksEveryActiveAreaInIdOrderBeforeTheTargetRow(): void
    {
        $recorder = RecordingPdo::begin();
        $id = (int) $this->sql('SELECT id FROM skill_area WHERE organisation_id = 1 AND retired_at IS NULL LIMIT 1')
            ->fetchColumn();
        (new SkillAreaAdmin($recorder))->setRetired($this->admin($recorder), $id, true);

        $locks = $recorder->lockStatements();
        $this->assertStringContainsString('retired_at IS NULL ORDER BY id FOR UPDATE', $locks[0] ?? '');
        $this->assertStringContainsString('WHERE id = ? AND organisation_id = ? FOR UPDATE', $locks[1] ?? '');
        $recorder->rollBack();
    }

    public function testBringingAnAreaBackLocksInTheSameOrder(): void
    {
        $recorder = RecordingPdo::begin();
        $id = (int) $this->sql('SELECT id FROM skill_area WHERE organisation_id = 1 AND retired_at IS NULL LIMIT 1')
            ->fetchColumn();
        $admin = new SkillAreaAdmin($recorder);
        $actor = $this->admin($recorder);
        $admin->setRetired($actor, $id, true);
        $recorder->log = [];
        $admin->setRetired($actor, $id, false);

        $locks = $recorder->lockStatements();
        $this->assertStringContainsString('retired_at IS NULL ORDER BY id FOR UPDATE', $locks[0] ?? '');
        $this->assertStringContainsString('WHERE id = ? AND organisation_id = ? FOR UPDATE', $locks[1] ?? '');
        $recorder->rollBack();
    }

    public function testReorderLocksTheActiveAreasInTheSameIdOrder(): void
    {
        $recorder = RecordingPdo::begin();
        $ids = array_values(array_map('intval', $this->sql(
            'SELECT id FROM skill_area WHERE organisation_id = 1 AND retired_at IS NULL ORDER BY position'
        )->fetchAll(PDO::FETCH_COLUMN)));
        (new SkillAreaAdmin($recorder))->reorder($this->admin($recorder), $ids);

        $this->assertStringContainsString(
            'retired_at IS NULL ORDER BY id FOR UPDATE',
            $recorder->lockStatements()[0] ?? ''
        );
        $recorder->rollBack();
    }

    public function testAJobsNewAreaIsReadUnderAShareLockSoItCannotBeRetiredMeanwhile(): void
    {
        $recorder = RecordingPdo::begin();
        $recorder->exec("INSERT INTO employer (organisation_id, name) VALUES (1, 'Fake Lock Co')");
        $employer = (int) $recorder->lastInsertId();
        $recorder->exec(
            'INSERT INTO job_posting (organisation_id, employer_id, title, job_type, location, closing_date,'
            . " description, status) VALUES (1, $employer, 'T', 'internship', 'Ipoh', '2030-12-31', 'D', 'open')"
        );
        $job = (int) $recorder->lastInsertId();
        $area = (int) $this->sql('SELECT id FROM skill_area WHERE organisation_id = 1 AND retired_at IS NULL LIMIT 1')
            ->fetchColumn();

        (new SkillRequirements($recorder))->replace(1, $job, [['area_id' => $area, 'level' => 2]]);

        $shared = array_values(array_filter(
            $recorder->log,
            static fn (string $q): bool => str_contains($q, 'retired_at IS NULL')
                && str_contains($q, 'LOCK IN SHARE MODE')
        ));
        $this->assertCount(1, $shared);
        $recorder->rollBack();
    }

    public function testADuplicateKeyFromTheDatabaseBecomesTheNameError(): void
    {
        $name = (string) $this->sql('SELECT name FROM skill_area WHERE organisation_id = 1 LIMIT 1')->fetchColumn();
        $refusal = null;
        try {
            $this->pdo->prepare(
                'INSERT INTO skill_area (organisation_id, name, description, position) VALUES (1, ?, ?, 99)'
            )->execute([$name, 'x']);
            $this->fail('the unique key did not refuse the duplicate');
        } catch (\PDOException $e) {
            $refusal = SkillAreaAdmin::refusal($e);
        }
        $this->assertInstanceOf(ApiError::class, $refusal);
        $this->assertSame([400, 'VALIDATION', 'name'], [$refusal->status, $refusal->errorCode, $refusal->field]);
    }

    public function testAnotherIntegrityErrorIsNotTakenForADuplicateName(): void
    {
        try {
            $this->pdo->prepare(
                'INSERT INTO skill_area (organisation_id, name, description, position) VALUES (999999, ?, ?, 99)'
            )->execute(['Orphan', 'x']);
            $this->fail('the foreign key did not refuse the row');
        } catch (\PDOException $e) {
            $this->assertSame(1452, $e->errorInfo[1] ?? 0);
            $this->assertNull(SkillAreaAdmin::refusal($e), 'a foreign key error is not a duplicate name');
        }
    }

    public function testADeadlockAnswers409TryAgain(): void
    {
        $e = new \PDOException('Deadlock found');
        $e->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
        $refusal = SkillAreaAdmin::refusal($e);
        $this->assertInstanceOf(ApiError::class, $refusal);
        $this->assertSame([409, 'TRY_AGAIN'], [$refusal->status, $refusal->errorCode]);
        $this->assertStringContainsString('Try again', $refusal->getMessage());
    }
}
