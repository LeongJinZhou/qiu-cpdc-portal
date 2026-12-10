<?php

declare(strict_types=1);

namespace Cpdc\Jobs;

use Cpdc\App;
use Cpdc\Audit\Audit;
use Cpdc\Http\ApiError;
use Cpdc\Http\Request;
use Cpdc\Http\Response;

/** The portal CV sent with an application: the applicant's own, or any for CPDC (jobs.manage, audited). */
final class CvSnapshotController
{
    /** @param array<string, string> $params */
    public static function show(Request $req, array $params, App $app): Response
    {
        $user = $req->user ?? throw new \LogicException('route is not public');
        $id = (int) $params['id'];
        $snapshots = new CvSnapshot($app->pdo());
        if ($app->access()->can($user, 'jobs.manage')) {
            $found = $snapshots->find($user['organisation_id'], $id, null);
            if ($found !== null) {
                Audit::log($app->pdo(), $user, 'application.cv_view', 'application:' . $id);
            }
        } else {
            $app->access()->require($user, 'jobs.browse');
            $found = $snapshots->find($user['organisation_id'], $id, $user['id']);
        }
        if ($found === null) {
            throw new ApiError(404, 'NOT_FOUND', 'Not found.');
        }

        return Response::json($found);
    }
}
