<?php

declare(strict_types=1);

namespace Cpdc\Skills;

use Cpdc\Http\ApiError;
use PDO;

/**
 * The skill areas a workshop or a career-path step builds (join tables workshop_skill_area and
 * career_path_step_skill_area). Callers run it inside their own transaction. An area that is already linked may stay
 * linked after it is retired; a retired area cannot be newly linked.
 */
final class SkillLinks
{
    private const TABLES = [
        'workshop' => ['table' => 'workshop_skill_area', 'key' => 'workshop_id'],
        'step' => ['table' => 'career_path_step_skill_area', 'key' => 'step_id'],
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Replaces the areas of a workshop.
     *
     * @param list<int> $areaIds
     */
    public function setForWorkshop(int $org, int $workshopId, array $areaIds): void
    {
        $this->replace('workshop', $org, $workshopId, $areaIds);
    }

    /**
     * Replaces the areas of a career-path step.
     *
     * @param list<int> $areaIds
     */
    public function setForStep(int $org, int $stepId, array $areaIds): void
    {
        $this->replace('step', $org, $stepId, $areaIds);
    }

    /**
     * @param list<int> $workshopIds
     * @return array<int, list<array{id: int, name: string}>> by workshop id; workshops without links are absent
     */
    public function forWorkshops(array $workshopIds): array
    {
        return $this->read('workshop', $workshopIds);
    }

    /**
     * @param list<int> $stepIds
     * @return array<int, list<array{id: int, name: string}>> by step id; steps without links are absent
     */
    public function forSteps(array $stepIds): array
    {
        return $this->read('step', $stepIds);
    }

    /**
     * @param 'workshop'|'step' $kind
     * @param list<int> $areaIds
     */
    private function replace(string $kind, int $org, int $ownerId, array $areaIds): void
    {
        ['table' => $table, 'key' => $key] = self::TABLES[$kind];
        $areaIds = array_values(array_unique($areaIds));
        $current = $this->pdo->prepare("SELECT area_id FROM $table WHERE $key = ?");
        $current->execute([$ownerId]);
        $linked = array_map('intval', $current->fetchAll(PDO::FETCH_COLUMN));
        if ($areaIds !== []) {
            $marks = implode(', ', array_fill(0, count($areaIds), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT id, retired_at FROM skill_area WHERE organisation_id = ? AND id IN ($marks)"
            );
            $stmt->execute([$org, ...$areaIds]);
            $found = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($found) !== count($areaIds)) {
                throw ApiError::validation('skill_area_ids', 'Choose skill areas from the list.');
            }
            foreach ($found as $area) {
                if ($area['retired_at'] !== null && !in_array((int) $area['id'], $linked, true)) {
                    throw ApiError::validation('skill_area_ids', 'A retired skill area cannot be chosen.');
                }
            }
        }
        $this->pdo->prepare("DELETE FROM $table WHERE $key = ?")->execute([$ownerId]);
        $insert = $this->pdo->prepare("INSERT INTO $table ($key, area_id, organisation_id) VALUES (?, ?, ?)");
        foreach ($areaIds as $areaId) {
            $insert->execute([$ownerId, $areaId, $org]);
        }
    }

    /**
     * @param 'workshop'|'step' $kind
     * @param list<int> $ownerIds
     * @return array<int, list<array{id: int, name: string}>>
     */
    private function read(string $kind, array $ownerIds): array
    {
        if ($ownerIds === []) {
            return [];
        }
        ['table' => $table, 'key' => $key] = self::TABLES[$kind];
        $marks = implode(', ', array_fill(0, count($ownerIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT l.$key AS owner_id, a.id, a.name FROM $table l JOIN skill_area a ON a.id = l.area_id"
            . " WHERE l.$key IN ($marks) ORDER BY a.position, a.id"
        );
        $stmt->execute($ownerIds);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['owner_id']][] = ['id' => (int) $r['id'], 'name' => (string) $r['name']];
        }

        return $out;
    }
}
