<?php

declare(strict_types=1);

namespace Cpdc\Placement;

use Cpdc\App;
use Cpdc\Http\Request;
use Cpdc\Http\Response;
use Cpdc\Http\Validator;
use Cpdc\Logbook\Weeks;
use Cpdc\Profile\ProfileController;
use Cpdc\Supervision\PlacementMail;
use Cpdc\Supervision\SupervisionReport;

/** The student's own placement form and satisfaction survey (logbook.own). */
final class PlacementController
{
    /** At most this many emails right after a save (only this student's due emails). */
    private const DUE_NOW_MAX = 3;

    /** @param array<string, string> $params */
    public static function mine(Request $req, array $params, App $app): Response
    {
        $user = self::student($req, $app);

        return Response::json(self::withSupervision($app, $user, (new PlacementService($app->pdo(), $app->now()))
            ->mine($user['organisation_id'], $user['id'])));
    }

    /**
     * Saves the form; when the report duty email is already due (the internship has started), it goes now.
     *
     * @param array<string, string> $params
     */
    public static function save(Request $req, array $params, App $app): Response
    {
        $user = self::student($req, $app);
        $body = (new Validator())->validate(ProfileController::SCHEMAS . 'placement.save.json', $req->json());
        $mine = (new PlacementService($app->pdo(), $app->now()))->save($user, $body);
        $id = is_array($mine['placement']) ? (int) $mine['placement']['id'] : 0;
        try {
            PlacementMail::fromApp($app, $user['organisation_id'])->run(self::DUE_NOW_MAX, $id);
        } catch (\Throwable $e) {
            error_log('placement: due email after save not sent (' . $e::class . ')');
        }

        return Response::json(self::withSupervision($app, $user, $mine));
    }

    /**
     * Companies earlier interns sent (name, nature of business, address), so a student going to the same company
     * fills the address in one tap. Company details only: never who interned there.
     *
     * @param array<string, string> $params
     */
    public static function companies(Request $req, array $params, App $app): Response
    {
        $user = self::student($req, $app);
        $query = (new Validator())->query(ProfileController::SCHEMAS . 'placement.companies.query.json', $req->query);

        return Response::json(['items' => (new PlacementService($app->pdo(), $app->now()))
            ->companies($user['organisation_id'], trim((string) $query['q']))]);
    }

    /**
     * @param array{id: int, organisation_id: int, ...} $user
     * @param array<string, mixed> $mine
     * @return array<string, mixed>
     */
    private static function withSupervision(App $app, array $user, array $mine): array
    {
        $org = $user['organisation_id'];
        $settings = $app->settings($org);
        $report = new SupervisionReport(
            $app->pdo(),
            Weeks::today($app->now(), $settings->string('display_timezone')),
            $settings->int('visit_offset_days'),
            $settings->int('visit_reminder_days_before')
        );

        $end = is_array($mine['placement'] ?? null) ? (string) ($mine['placement']['end_date'] ?? '') : '';

        return $mine + ['supervision' => $report->forStudent($org, $user['id']), 'survey' => [
            'open' => $end !== '' && $end <= self::today($app, $org),
            'opens_on' => $end === '' ? null : $end,
        ]];
    }

    /** The Malaysia date (the organisation's display time zone). */
    private static function today(App $app, int $org): string
    {
        return Weeks::today($app->now(), $app->settings($org)->string('display_timezone'));
    }

    /** @param array<string, string> $params */
    public static function saveSurvey(Request $req, array $params, App $app): Response
    {
        $user = self::student($req, $app);
        $body = (new Validator())->validate(ProfileController::SCHEMAS . 'placement.satisfaction.json', $req->json());
        $today = self::today($app, $user['organisation_id']);

        return Response::json(self::withSupervision($app, $user, (new PlacementService($app->pdo(), $app->now()))
            ->saveSurvey($user, $body, $today)));
    }

    /**
     * Employers of CPDC's list whose name holds what the student typed (name only: no private details).
     *
     * @param array<string, string> $params
     */
    public static function employers(Request $req, array $params, App $app): Response
    {
        $user = self::student($req, $app);
        $query = (new Validator())->query(ProfileController::SCHEMAS . 'placement.companies.query.json', $req->query);

        return Response::json(['items' => (new EmployerLink($app->pdo()))
            ->search($user['organisation_id'], trim((string) $query['q']))]);
    }

    /**
     * @return array{id: int, organisation_id: int, email: string|null, display_name: string, role: string,
     *     active: int, onboarded_at: string|null, provider: string}
     */
    private static function student(Request $req, App $app): array
    {
        $user = $req->user ?? throw new \LogicException('route is not public');
        $app->access()->require($user, 'logbook.own');

        return $user;
    }
}
