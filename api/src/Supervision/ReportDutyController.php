<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

use Cpdc\App;
use Cpdc\Audit\Audit;
use Cpdc\Http\ApiError;
use Cpdc\Http\Request;
use Cpdc\Http\Response;
use Cpdc\Http\Validator;
use Cpdc\Logbook\Mail\Mailers;
use Cpdc\Profile\ProfileController;

/**
 * The report duty form: the industry supervisor's page (public, by the link's token) and the signed form for
 * printing (the student, their university supervisor, CPDC).
 */
final class ReportDutyController
{
    /** @param array<string, string> $params */
    public static function view(Request $req, array $params, App $app): Response
    {
        return Response::json(self::service($app, $app->defaultOrganisationId)->view($params['token']));
    }

    /** @param array<string, string> $params */
    public static function sign(Request $req, array $params, App $app): Response
    {
        $body = (new Validator())->validate(ProfileController::SCHEMAS . 'report-duty.sign.json', $req->json());
        $service = self::service($app, $app->defaultOrganisationId);

        return Response::json($service->sign($params['token'], $body, $req->remoteAddr));
    }

    /**
     * The signed form. The student sees their own; a university supervisor their intern's; CPDC every one (audited).
     *
     * @param array<string, string> $params
     */
    public static function signed(Request $req, array $params, App $app): Response
    {
        $user = $req->user ?? throw new \LogicException('route is not public');
        $org = $user['organisation_id'];
        $id = (int) $params['id'];
        $i = Internships::find($app->pdo(), $org, $id);
        $manager = $app->access()->can($user, 'placement.manage');
        $own = $i !== null && ($i['student_id'] === $user['id']
            || ($i['uni_supervisor_id'] === $user['id'] && $app->access()->can($user, 'placement.supervise')));
        if ($i === null || (!$own && !$manager)) {
            throw new ApiError(404, 'NOT_FOUND', 'Not found.');
        }
        $form = self::service($app, $org)->signed($org, $id)
            ?? throw new ApiError(404, 'NOT_SIGNED', 'The industry supervisor has not signed this form yet.');
        if (!$own) {
            Audit::log($app->pdo(), $user, 'report_duty.view', "internship:$id");
        }

        return Response::json($form);
    }

    public static function service(App $app, int $org): ReportDutyService
    {
        return new ReportDutyService(
            $app->pdo(),
            Mailers::fromEnv($app->storageDir),
            $app->appUrl,
            $app->now(),
            $app->settings($org)->string('display_timezone')
        );
    }
}
