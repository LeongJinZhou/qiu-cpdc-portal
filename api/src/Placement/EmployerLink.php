<?php

declare(strict_types=1);

namespace Cpdc\Placement;

use Cpdc\Audit\Audit;
use Cpdc\Db\Transaction;
use Cpdc\Http\ApiError;
use PDO;

/**
 * The link between a placement's company and an employer of CPDC's list (internship.employer_id). A student picks
 * an employer on the placement form; CPDC merges the names students typed into an employer afterwards. Every query
 * is scoped to the organisation.
 */
final class EmployerLink
{
    /** Companies are grouped by employer when linked, else by the lowercased, trimmed name students typed. */
    public const GROUP_KEY = "CASE WHEN i.employer_id IS NULL THEN CONCAT('n:', LOWER(TRIM(i.company)))"
        . " ELSE CONCAT('e:', i.employer_id) END";

    /** The company as shown for a group: the employer's name when linked, else the typed text. */
    public const GROUP_NAME = 'COALESCE(MAX(e.name), MIN(i.company))';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Active employers whose name contains $q, for the picker.
     *
     * @return list<array{id: int, name: string, industry: string|null, location: string|null}>
     */
    public function search(int $org, string $q, int $limit = 8): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, industry, location FROM employer WHERE organisation_id = ? AND active = 1'
            . ' AND name LIKE ? ORDER BY name LIMIT ' . max(1, min($limit, 50))
        );
        $stmt->execute([$org, '%' . addcslashes($q, '%_\\') . '%']);

        return array_values(array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'industry' => $r['industry'] === null ? null : (string) $r['industry'],
            'location' => $r['location'] === null ? null : (string) $r['location'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * An active employer of this organisation, for a student's pick.
     *
     * @return array{id: int, name: string}
     */
    public function pick(int $org, int $employerId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name FROM employer WHERE id = ? AND organisation_id = ? AND active = 1'
        );
        $stmt->execute([$employerId, $org]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw ApiError::validation('employer_id', 'Choose an employer from the list, or type the company name.');
        }

        return ['id' => (int) $row['id'], 'name' => mb_substr((string) $row['name'], 0, 200)];
    }

    /**
     * Company names typed by students with no employer yet, one row per lowercased trimmed name.
     *
     * @return list<array{company: string, internships: int}>
     */
    public function unlinked(int $org, string $q): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT MIN(company) AS company, COUNT(*) AS internships FROM internship'
            . ' WHERE organisation_id = ? AND employer_id IS NULL AND company LIKE ?'
            . ' GROUP BY LOWER(TRIM(company)) ORDER BY internships DESC, company LIMIT 200'
        );
        $stmt->execute([$org, '%' . addcslashes($q, '%_\\') . '%']);

        return array_values(array_map(static fn (array $r): array => [
            'company' => (string) $r['company'],
            'internships' => (int) $r['internships'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Links every unlinked placement whose company is one of $names (lowercased, trimmed) to the employer, in one
     * audited step. A name that matches nothing (or only placements already linked) links nothing.
     *
     * @param array{id: int, organisation_id: int, ...} $admin
     * @param list<string> $names
     * @return array{linked: int}
     */
    public function link(array $admin, int $employerId, array $names): array
    {
        $org = $admin['organisation_id'];
        $keys = array_values(array_unique(array_map(
            static fn (string $n): string => mb_strtolower(trim($n)),
            $names
        )));

        return Transaction::run($this->pdo, function () use ($admin, $org, $employerId, $keys): array {
            $employer = $this->pdo->prepare(
                'SELECT id FROM employer WHERE id = ? AND organisation_id = ? AND active = 1'
            );
            $employer->execute([$employerId, $org]);
            if ($employer->fetchColumn() === false) {
                throw new ApiError(404, 'NOT_FOUND', 'Not found.');
            }
            $marks = implode(', ', array_fill(0, count($keys), '?'));
            $update = $this->pdo->prepare(
                'UPDATE internship SET employer_id = ?, updated_at = UTC_TIMESTAMP(3)'
                . " WHERE organisation_id = ? AND employer_id IS NULL AND LOWER(TRIM(company)) IN ($marks)"
            );
            $update->execute([$employerId, $org, ...$keys]);
            $linked = $update->rowCount();
            if ($linked > 0) {
                Audit::log($this->pdo, $admin, 'placement.link_employer', 'employer:' . $employerId, [
                    'companies' => $keys, 'internships' => $linked,
                ]);
            }

            return ['linked' => $linked];
        });
    }
}
