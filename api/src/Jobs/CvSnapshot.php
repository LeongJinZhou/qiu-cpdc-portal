<?php

declare(strict_types=1);

namespace Cpdc\Jobs;

use Cpdc\Cv\CvService;
use Cpdc\Http\ApiError;
use PDO;

/**
 * The portal CV frozen on an application: what the CV builder held (and the profile parts the sheet prints) at the
 * moment the student applied. Later edits to the CV never change an application already sent.
 *
 * @phpstan-type User array{id: int, organisation_id: int, ...}
 */
final class CvSnapshot
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * The JSON to store for this student. The CV must have been saved at least once: an unsaved CV is only the
     * profile's defaults, not something the student chose to send.
     *
     * @param User $user
     */
    public function capture(array $user): string
    {
        $saved = (new CvService($this->pdo))->get($user);
        if ($saved['saved_at'] === null) {
            throw new ApiError(
                409,
                'CV_NOT_SAVED',
                'Save your CV in the CV builder first, then apply with it.'
            );
        }

        return json_encode(
            ['profile' => $saved['profile'], 'cv' => $saved['cv']],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * The snapshot of one application in the organisation, or null when it has none.
     *
     * @return array{application_id: int, user_id: int, job_title: string, captured_at: string, profile: mixed,
     *     cv: mixed}|null
     * @throws ApiError 404 when the application is not in the organisation (or, with $ownerId, not that person's)
     */
    public function find(int $org, int $applicationId, ?int $ownerId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.id, a.user_id, a.cv_snapshot_json, a.cv_snapshot_at, j.title FROM job_application a'
            . ' JOIN job_posting j ON j.id = a.job_id'
            . ' WHERE a.id = ? AND a.organisation_id = ? AND (? IS NULL OR a.user_id = ?)'
        );
        $stmt->execute([$applicationId, $org, $ownerId, $ownerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiError(404, 'NOT_FOUND', 'Not found.');
        }
        if ($row['cv_snapshot_json'] === null) {
            return null;
        }
        /** @var array{profile?: mixed, cv?: mixed} $data */
        $data = json_decode((string) $row['cv_snapshot_json'], true, 32, JSON_THROW_ON_ERROR);

        return [
            'application_id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'job_title' => (string) $row['title'],
            'captured_at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $row['cv_snapshot_at'] . ' UTC')),
            'profile' => $data['profile'] ?? null,
            'cv' => $data['cv'] ?? null,
        ];
    }
}
