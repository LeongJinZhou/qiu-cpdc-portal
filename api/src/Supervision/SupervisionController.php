<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

use Cpdc\App;
use Cpdc\Audit\Audit;
use Cpdc\Db\Transaction;
use Cpdc\Http\ApiError;
use Cpdc\Http\Paginator;
use Cpdc\Http\Request;
use Cpdc\Http\Response;
use Cpdc\Http\Validator;
use Cpdc\Logbook\Mail\Mailers;
use Cpdc\Logbook\Weeks;
use Cpdc\Profile\ProfileController;

/**
 * Supervision of interns: a university supervisor's own interns and visit records (placement.supervise), and
 * CPDC's tracker of every intern, supervisor assignment, industry supervisor corrections, settings and the due
 * emails (placement.manage).
 *
 * @phpstan-type User array{id: int, organisation_id: int, email: string|null, display_name: string, role: string,
 *     active: int, onboarded_at: string|null, provider: string}
 */
final class SupervisionController
{
    /** Each SMTP send may take seconds: a small batch keeps the request short; CPDC presses again for more. */
    private const SEND_DUE_MAX = 10;

    /** @param array<string, string> $params */
    public static function mine(Request $req, array $params, App $app): Response
    {
        $user = self::user($req, $app, 'placement.supervise');
        $org = $user['organisation_id'];

        return Response::json([
            'interns' => self::report($app, $org)->forSupervisor($org, $user['id']),
            'today' => self::today($app, $org),
        ]);
    }

    /** @param array<string, string> $params */
    public static function saveVisit(Request $req, array $params, App $app): Response
    {
        $user = self::user($req, $app, 'placement.supervise');
        $body = (new Validator())->validate(ProfileController::SCHEMAS . 'visit.save.json', $req->json());
        self::service($app, $user['organisation_id'])->saveVisit($user, (int) $params['id'], $body);

        return self::mine($req, $params, $app);
    }

    /** @param array<string, string> $params */
    public static function list(Request $req, array $params, App $app): Response
    {
        $admin = self::user($req, $app, 'placement.manage');
        $org = $admin['organisation_id'];
        $query = (new Validator())->query(ProfileController::SCHEMAS . 'supervision.query.json', $req->query);
        $page = Paginator::fromQuery($query, $app->settings($org));

        $list = self::report($app, $org)->list($org, $query, $page);

        return Response::json($list + ['today' => self::today($app, $org)]);
    }

    /** @param array<string, string> $params */
    public static function staff(Request $req, array $params, App $app): Response
    {
        $admin = self::user($req, $app, 'placement.manage');
        $org = $admin['organisation_id'];
        $query = (new Validator())->query(ProfileController::SCHEMAS . 'supervision.staff.query.json', $req->query);

        return Response::json(['items' => self::report($app, $org)->staff($org, trim((string) ($query['q'] ?? '')))]);
    }

    /** @param array<string, string> $params */
    public static function assign(Request $req, array $params, App $app): Response
    {
        $admin = self::user($req, $app, 'placement.manage');
        $org = $admin['organisation_id'];
        $body = (new Validator())->validate(ProfileController::SCHEMAS . 'supervision.assign.json', $req->json());
        /** @var list<int> $ids */
        $ids = $body['internship_ids'];
        $supervisor = $body['supervisor_id'] ?? null;
        $changed = self::service($app, $org)->assign(
            $admin,
            $ids,
            is_int($supervisor) ? $supervisor : null,
            $app->settings($org)->int('visit_offset_days')
        );

        return Response::json(['changed' => $changed]);
    }

    /** @param array<string, string> $params */
    public static function industrySupervisor(Request $req, array $params, App $app): Response
    {
        $admin = self::user($req, $app, 'placement.manage');
        $body = (new Validator())->validate(ProfileController::SCHEMAS . 'supervision.industry.json', $req->json());
        self::service($app, $admin['organisation_id'])->changeIndustrySupervisor($admin, (int) $params['id'], $body);

        return Response::json(['ok' => true]);
    }

    /**
     * CPDC sends the report duty link now (first time, or again), whatever the day offsets say.
     *
     * @param array<string, string> $params
     */
    public static function sendReportDuty(Request $req, array $params, App $app): Response
    {
        $admin = self::user($req, $app, 'placement.manage');
        $org = $admin['organisation_id'];
        $id = (int) $params['id'];
        $service = ReportDutyController::service($app, $org);
        Transaction::run($app->pdo(), function () use ($app, $org, $id, $service, $admin): void {
            $i = Internships::find($app->pdo(), $org, $id, true) ?? throw new ApiError(404, 'NOT_FOUND', 'Not found.');
            if ($i['placement_submitted_at'] === null) {
                throw new ApiError(409, 'NO_PLACEMENT', 'The student has not sent the placement form yet.');
            }
            if ($service->signed($org, $id) !== null) {
                throw new ApiError(409, 'ALREADY_SIGNED', 'The industry supervisor already signed this form.');
            }
            $service->sendLink($i, $app->settings($org)->int('report_duty_link_days'));
            Audit::log($app->pdo(), $admin, 'report_duty.send', "internship:$id");
        });

        return Response::json(['ok' => true]);
    }

    /** @param array<string, string> $params */
    public static function settings(Request $req, array $params, App $app): Response
    {
        $admin = self::user($req, $app, 'placement.manage');

        return Response::json(SupervisionSettings::read($app->settings($admin['organisation_id'])));
    }

    /** @param array<string, string> $params */
    public static function saveSettings(Request $req, array $params, App $app): Response
    {
        $admin = self::user($req, $app, 'placement.manage');
        $body = (new Validator())->validate(ProfileController::SCHEMAS . 'supervision.settings.json', $req->json());

        return Response::json(SupervisionSettings::save($app->pdo(), $admin, $body));
    }

    /**
     * CPDC sends every email that is due now, without waiting for the next automatic run.
     *
     * @param array<string, string> $params
     */
    public static function sendDue(Request $req, array $params, App $app): Response
    {
        $admin = self::user($req, $app, 'placement.manage');
        $result = PlacementMail::fromApp($app, $admin['organisation_id'])->run(self::SEND_DUE_MAX);
        Audit::log($app->pdo(), $admin, 'placement.send_due', 'placements', $result);

        return Response::json($result);
    }

    private static function report(App $app, int $org): SupervisionReport
    {
        $settings = $app->settings($org);

        return new SupervisionReport(
            $app->pdo(),
            self::today($app, $org),
            $settings->int('visit_offset_days'),
            $settings->int('visit_reminder_days_before')
        );
    }

    private static function service(App $app, int $org): SupervisionService
    {
        return new SupervisionService(
            $app->pdo(),
            Mailers::fromEnv($app->storageDir),
            $app->appUrl,
            $app->now(),
            self::today($app, $org)
        );
    }

    private static function today(App $app, int $org): string
    {
        return Weeks::today($app->now(), $app->settings($org)->string('display_timezone'));
    }

    /** @return User */
    private static function user(Request $req, App $app, string $permission): array
    {
        $user = $req->user ?? throw new \LogicException('route is not public');
        $app->access()->require($user, $permission);

        return $user;
    }
}
