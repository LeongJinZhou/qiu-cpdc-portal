<?php

declare(strict_types=1);

namespace Cpdc\Skills;

use Cpdc\Workshops\WorkshopService;
use Cpdc\Workshops\WorkshopTime;
use PDO;

/**
 * For one person, per skill area: the workshops they attended (checked in) and the upcoming ones that build it, and
 * the career-path steps that build it. Upcoming workshops are the published ones open to the person's group that have
 * not ended. Every query is scoped to the organisation and, for attendance, to the person.
 */
final class SkillGrowth
{
    public function __construct(private readonly PDO $pdo, private readonly string $zone)
    {
    }

    /**
     * @param array{id: int, organisation_id: int, role: string, ...} $user
     * @return array<int, array{attended: list<array<string, mixed>>, upcoming: list<array<string, mixed>>,
     *     steps: list<array<string, mixed>>}> by area id, only areas with something to show
     */
    public function forUser(array $user, int $now): array
    {
        $out = [];
        $attended = $this->pdo->prepare(
            'SELECT l.area_id, w.id, w.title, w.starts_at FROM workshop_skill_area l'
            . ' JOIN workshop w ON w.id = l.workshop_id JOIN workshop_rsvp r ON r.workshop_id = w.id AND r.user_id = ?'
            . " WHERE l.organisation_id = ? AND r.checked_in_at IS NOT NULL AND r.status <> 'cancelled'"
            . " AND w.status = 'published' ORDER BY w.starts_at DESC, w.id DESC"
        );
        $attended->execute([$user['id'], $user['organisation_id']]);
        foreach ($attended->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['area_id']]['attended'][] = $this->workshop($r);
        }
        $group = WorkshopService::group($user['role']);
        if ($group !== null) {
            $upcoming = $this->pdo->prepare(
                'SELECT l.area_id, w.id, w.title, w.starts_at FROM workshop_skill_area l'
                . ' JOIN workshop w ON w.id = l.workshop_id'
                . " WHERE l.organisation_id = ? AND w.status = 'published' AND FIND_IN_SET(?, w.audience) > 0"
                . ' AND w.ends_at > ? ORDER BY w.starts_at, w.id'
            );
            $upcoming->execute([$user['organisation_id'], $group, WorkshopTime::sql($now)]);
            foreach ($upcoming->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['area_id']]['upcoming'][] = $this->workshop($r);
            }
        }
        $steps = $this->pdo->prepare(
            'SELECT l.area_id, s.id, s.title, p.title AS path_title, d.done_at FROM career_path_step_skill_area l'
            . ' JOIN career_path_step s ON s.id = l.step_id JOIN career_path p ON p.id = s.path_id'
            . ' LEFT JOIN career_path_progress d ON d.step_id = s.id AND d.user_id = ?'
            . ' WHERE l.organisation_id = ? AND TRIM(p.programme) = (SELECT TRIM(programme) FROM career_profile'
            . ' WHERE user_id = ? AND organisation_id = ?) ORDER BY p.title, s.position, s.id'
        );
        $steps->execute([$user['id'], $user['organisation_id'], $user['id'], $user['organisation_id']]);
        foreach ($steps->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['area_id']]['steps'][] = [
                'id' => (int) $r['id'],
                'title' => (string) $r['title'],
                'path_title' => (string) $r['path_title'],
                'done' => $r['done_at'] !== null,
            ];
        }

        return array_map(static fn (array $a): array => [
            'attended' => $a['attended'] ?? [],
            'upcoming' => $a['upcoming'] ?? [],
            'steps' => $a['steps'] ?? [],
        ], $out);
    }

    /**
     * @param array<string, mixed> $r
     * @return array{id: int, title: string, starts_at: string, starts_local: string}
     */
    private function workshop(array $r): array
    {
        $starts = (string) $r['starts_at'];

        return [
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'starts_at' => WorkshopTime::iso($starts),
            'starts_local' => WorkshopTime::local($starts, $this->zone),
        ];
    }
}
