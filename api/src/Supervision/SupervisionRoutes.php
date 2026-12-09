<?php

declare(strict_types=1);

namespace Cpdc\Supervision;

use Cpdc\Http\Middleware\RateLimit;
use Cpdc\Http\Router;

/** Routes of the report duty form, the university supervisor's visits and CPDC's supervision tracker. */
final class SupervisionRoutes
{
    public static function add(Router $router): Router
    {
        $link = ['name' => 'report-duty-link', 'setting' => 'rate_report_duty_per_ip_per_min', 'by' => 'ip'];
        $send = ['name' => 'report-duty-send', 'setting' => 'rate_logbook_send_per_user_per_hour', 'by' => 'user',
            'window' => RateLimit::HOUR];

        return $router
            ->add('GET', '/api/report-duty/{token}', ReportDutyController::view(...), true, $link)
            ->add('POST', '/api/report-duty/{token}', ReportDutyController::sign(...), true, $link)
            ->add('GET', '/api/internships/{id}/report-duty', ReportDutyController::signed(...))
            ->add('GET', '/api/supervision/mine', SupervisionController::mine(...))
            ->add('PUT', '/api/supervision/visits/{id}', SupervisionController::saveVisit(...))
            ->add('GET', '/api/supervision', SupervisionController::list(...))
            ->add('GET', '/api/supervision/staff', SupervisionController::staff(...))
            ->add('POST', '/api/supervision/assign', SupervisionController::assign(...))
            ->add('GET', '/api/supervision/settings', SupervisionController::settings(...))
            ->add('PUT', '/api/supervision/settings', SupervisionController::saveSettings(...))
            ->add('POST', '/api/supervision/send-due', SupervisionController::sendDue(...), rate: $send)
            ->add('PATCH', '/api/supervision/{id}/industry-supervisor', SupervisionController::industrySupervisor(...))
            ->add('POST', '/api/supervision/{id}/report-duty', SupervisionController::sendReportDuty(...), rate: $send);
    }
}
