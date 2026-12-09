<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

use Cpdc\Audit\Audit;
use Cpdc\Db\Transaction;
use Cpdc\Http\ApiError;
use Cpdc\Settings\Settings;
use PDO;

/**
 * The day offsets and email limits CPDC may change on /internships (placement.manage). Only these keys; each is a
 * whole number inside its range (the same ranges as supervision.settings.json). Every change is audited with the
 * old and new values.
 */
final class SupervisionSettings
{
    /** key => [min, max] */
    public const RANGES = [
        // Never before the start date: nobody can sign before the student reports.
        'report_duty_offset_days' => [0, 60],
        'report_duty_link_days' => [1, 60],
        'report_duty_resend_days' => [1, 30],
        'report_duty_max_emails' => [1, 10],
        'visit_offset_days' => [1, 180],
        'visit_reminder_days_before' => [0, 30],
    ];

    /** @return array<string, int> */
    public static function read(Settings $settings): array
    {
        $out = [];
        foreach (array_keys(self::RANGES) as $key) {
            $out[$key] = $settings->int($key);
        }

        return $out;
    }

    /**
     * @param array{id: int, organisation_id: int, ...} $admin
     * @param array<string, mixed> $body validated supervision.settings.json
     * @return array<string, int> the values now stored
     */
    public static function save(PDO $pdo, array $admin, array $body): array
    {
        $org = $admin['organisation_id'];
        $new = [];
        foreach (self::RANGES as $key => [$min, $max]) {
            $value = $body[$key] ?? null;
            if (!is_int($value) || $value < $min || $value > $max) {
                throw ApiError::validation($key, "Enter a whole number from $min to $max.");
            }
            $new[$key] = $value;
        }

        return Transaction::run($pdo, function () use ($pdo, $admin, $org, $new): array {
            $old = self::read(Settings::load($pdo, $org));
            $changed = array_filter(
                $new,
                static fn (int $v, string $k): bool => $old[$k] !== $v,
                ARRAY_FILTER_USE_BOTH
            );
            $update = $pdo->prepare(
                'UPDATE setting SET value = ?, updated_by = ?, updated_at = UTC_TIMESTAMP(3)'
                . ' WHERE organisation_id = ? AND setting_key = ?'
            );
            foreach ($changed as $key => $value) {
                $update->execute([json_encode($value), $admin['id'], $org, $key]);
            }
            if ($changed !== []) {
                Audit::log($pdo, $admin, 'placement.settings', 'settings', [
                    'old' => array_intersect_key($old, $changed),
                    'new' => $changed,
                ]);
            }

            return array_merge($old, $new);
        });
    }
}
