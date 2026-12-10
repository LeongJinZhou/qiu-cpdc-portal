<?php

declare(strict_types=1);

namespace Cpdc\Placement;

use Cpdc\Http\Middleware\RateLimit;
use Cpdc\Http\Router;

/** Routes of slice A's placement part: the student's form and survey, CPDC's list, history and exports. */
final class PlacementRoutes
{
    public static function add(Router $router): Router
    {
        $export = ['name' => 'export', 'setting' => 'rate_export_per_user_per_min', 'by' => 'user'];
        // A save can email the industry supervisor: as many per hour as logbook sends.
        $save = ['name' => 'placement-save', 'setting' => 'rate_logbook_send_per_user_per_hour', 'by' => 'user',
            'window' => RateLimit::HOUR];

        return $router
            ->add('GET', '/api/placement', PlacementController::mine(...))
            ->add('PUT', '/api/placement', PlacementController::save(...), rate: $save)
            ->add('GET', '/api/placement/companies', PlacementController::companies(...))
            ->add('GET', '/api/placement/employers', PlacementController::employers(...))
            ->add('PUT', '/api/placement/satisfaction', PlacementController::saveSurvey(...))
            ->add('GET', '/api/placements/unlinked', PlacementAdminController::unlinked(...))
            ->add('GET', '/api/placements/employers', PlacementAdminController::employers(...))
            ->add('POST', '/api/placements/link-employer', PlacementAdminController::linkEmployer(...))
            ->add('GET', '/api/placements', PlacementAdminController::list(...))
            ->add('GET', '/api/placements/filters', PlacementAdminController::filters(...))
            ->add('GET', '/api/placements/satisfaction', PlacementAdminController::satisfaction(...))
            ->add('GET', '/api/placements/export/visits', PlacementAdminController::exportVisits(...), rate: $export)
            ->add(
                'GET',
                '/api/placements/export/satisfaction',
                PlacementAdminController::exportSatisfaction(...),
                rate: $export
            )
            ->add('GET', '/api/placements/{id}/changes', PlacementAdminController::changes(...));
    }
}
