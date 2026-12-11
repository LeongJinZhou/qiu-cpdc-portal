<?php

declare(strict_types=1);

namespace Cpdc\Skills;

use Cpdc\Audit\Audit;
use Cpdc\Db\Transaction;
use Cpdc\Http\ApiError;
use PDO;

/**
 * CPDC's list of skill areas: add, rename, reorder and retire. An area is never deleted: a retired one stays in old
 * ratings, job requirements and links, and leaves the new-rating form and the pickers. Every change is audited in
 * the same transaction.
 *
 * @phpstan-type Admin array{id: int, organisation_id: int, ...}
 */
final class SkillAreaAdmin
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Active areas in their order, then retired ones, each with how much points at it.
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $org): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.id, a.name, a.description, a.position, a.retired_at,'
            . ' (SELECT COUNT(*) FROM skill_rating r WHERE r.area_id = a.id) AS ratings,'
            . ' (SELECT COUNT(*) FROM job_skill j WHERE j.area_id = a.id) AS jobs,'
            . ' (SELECT COUNT(*) FROM workshop_skill_area w WHERE w.area_id = a.id) AS workshops,'
            . ' (SELECT COUNT(*) FROM career_path_step_skill_area s WHERE s.area_id = a.id) AS steps'
            . ' FROM skill_area a WHERE a.organisation_id = ?'
            . ' ORDER BY a.retired_at IS NOT NULL, a.position, a.id'
        );
        $stmt->execute([$org]);

        return array_values(array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'description' => (string) $r['description'],
            'retired' => $r['retired_at'] !== null,
            'ratings' => (int) $r['ratings'],
            'jobs' => (int) $r['jobs'],
            'workshops' => (int) $r['workshops'],
            'steps' => (int) $r['steps'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @param Admin $admin */
    public function create(array $admin, string $name, string $description): int
    {
        $name = self::name($name);

        return Transaction::run($this->pdo, function () use ($admin, $name, $description): int {
            $org = $admin['organisation_id'];
            $this->assertNameFree($org, $name, null);
            $next = $this->pdo->prepare(
                'SELECT COALESCE(MAX(position), 0) + 1 FROM skill_area WHERE organisation_id = ?'
            );
            $next->execute([$org]);
            try {
                $this->pdo->prepare(
                    'INSERT INTO skill_area (organisation_id, name, description, position) VALUES (?, ?, ?, ?)'
                )->execute([$org, $name, trim($description), (int) $next->fetchColumn()]);
            } catch (\PDOException $e) {
                throw self::refusal($e) ?? $e; // two saves of the same name at once: the unique key refused one
            }
            $id = (int) $this->pdo->lastInsertId();
            Audit::log($this->pdo, $admin, 'skills.area_create', "skill_area:$id", ['name' => $name]);

            return $id;
        });
    }

    /** @param Admin $admin */
    public function rename(array $admin, int $id, string $name, string $description): void
    {
        $name = self::name($name);
        Transaction::run($this->pdo, function () use ($admin, $id, $name, $description): void {
            $org = $admin['organisation_id'];
            $before = $this->locked($org, $id);
            $this->assertNameFree($org, $name, $id);
            try {
                $this->pdo->prepare(
                    'UPDATE skill_area SET name = ?, description = ? WHERE id = ? AND organisation_id = ?'
                )->execute([$name, trim($description), $id, $org]);
            } catch (\PDOException $e) {
                throw self::refusal($e) ?? $e;
            }
            Audit::log($this->pdo, $admin, 'skills.area_update', "skill_area:$id", [
                'name_before' => $before['name'], 'name_after' => $name,
            ]);
        });
    }

    /**
     * Retires an area, or brings it back (at the end of the list). The last active area cannot be retired: the
     * rating form would be empty.
     *
     * @param Admin $admin
     */
    public function setRetired(array $admin, int $id, bool $retired): void
    {
        try {
            $this->changeRetired($admin, $id, $retired);
        } catch (\PDOException $e) {
            throw self::refusal($e) ?? $e; // a deadlock with another change: ask the person to try again
        }
    }

    /** @param Admin $admin */
    private function changeRetired(array $admin, int $id, bool $retired): void
    {
        Transaction::run($this->pdo, function () use ($admin, $id, $retired): void {
            $org = $admin['organisation_id'];
            // Every lock in the same order as reorder(): all active areas by id, then the target row. Two changes at
            // once then wait for each other instead of deadlocking, and two retirements cannot both pass the count.
            $active = $this->lockActive($org);
            $area = $this->locked($org, $id);
            if ($retired && $area['retired_at'] === null) {
                if (count($active) <= 1) {
                    throw new ApiError(409, 'LAST_SKILL_AREA', 'Keep at least one skill area in use.');
                }
                $this->pdo->prepare('UPDATE skill_area SET retired_at = UTC_TIMESTAMP(3) WHERE id = ?')->execute([$id]);
            } elseif (!$retired && $area['retired_at'] !== null) {
                $this->pdo->prepare(
                    'UPDATE skill_area SET retired_at = NULL,'
                    . ' position = (SELECT m FROM (SELECT COALESCE(MAX(position), 0) + 1 AS m FROM skill_area'
                    . ' WHERE organisation_id = ?) x) WHERE id = ?'
                )->execute([$org, $id]);
            } else {
                return; // already in that state: nothing to log
            }
            Audit::log($this->pdo, $admin, $retired ? 'skills.area_retire' : 'skills.area_restore', "skill_area:$id", [
                'name' => $area['name'],
            ]);
        });
    }

    /**
     * Sets the order of the active areas. $ids must be exactly the active areas, each once.
     *
     * @param Admin $admin
     * @param list<int> $ids
     */
    public function reorder(array $admin, array $ids): void
    {
        try {
            $this->reorderLocked($admin, $ids);
        } catch (\PDOException $e) {
            throw self::refusal($e) ?? $e; // a deadlock answers 409 "try again", like the other writes
        }
    }

    /**
     * @param Admin $admin
     * @param list<int> $ids
     */
    private function reorderLocked(array $admin, array $ids): void
    {
        Transaction::run($this->pdo, function () use ($admin, $ids): void {
            $org = $admin['organisation_id'];
            $active = $this->lockActive($org);
            $sorted = $ids;
            sort($sorted);
            sort($active);
            if ($sorted !== $active) {
                throw ApiError::validation('ids', 'Send every skill area in use, each once.');
            }
            $update = $this->pdo->prepare('UPDATE skill_area SET position = ? WHERE id = ? AND organisation_id = ?');
            foreach ($ids as $i => $id) {
                $update->execute([$i + 1, $id, $org]);
            }
            Audit::log($this->pdo, $admin, 'skills.area_reorder', 'skill_area', ['ids' => $ids]);
        });
    }

    private static function name(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            throw ApiError::validation('name', 'Enter a name.');
        }

        return $name;
    }

    /**
     * The plain answer for the two database errors this class expects: MySQL's duplicate key (1062, two saves of one
     * name at once) and a deadlock (1213). Any other database error is not ours to explain: null, so it goes on.
     */
    public static function refusal(\PDOException $e): ?ApiError
    {
        return match ($e->errorInfo[1] ?? null) {
            1062 => ApiError::validation('name', 'A skill area with this name already exists.'),
            1213 => new ApiError(409, 'TRY_AGAIN', 'Another change was saving at the same moment. Try again.'),
            default => null,
        };
    }

    /**
     * Locks every active area of the organisation, lowest id first.
     *
     * @return list<int> their ids
     */
    private function lockActive(int $org): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM skill_area WHERE organisation_id = ? AND retired_at IS NULL ORDER BY id FOR UPDATE'
        );
        $stmt->execute([$org]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function assertNameFree(int $org, string $name, ?int $except): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM skill_area WHERE organisation_id = ? AND name = ? AND id <> ?'
        );
        $stmt->execute([$org, $name, $except ?? 0]);
        if ($stmt->fetchColumn() !== false) {
            throw ApiError::validation('name', 'A skill area with this name already exists.');
        }
    }

    /** @return array{id: mixed, name: string, retired_at: mixed} */
    private function locked(int $org, int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, retired_at FROM skill_area WHERE id = ? AND organisation_id = ? FOR UPDATE'
        );
        $stmt->execute([$id, $org]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiError(404, 'NOT_FOUND', 'Not found.');
        }

        return ['id' => $row['id'], 'name' => (string) $row['name'], 'retired_at' => $row['retired_at']];
    }
}
