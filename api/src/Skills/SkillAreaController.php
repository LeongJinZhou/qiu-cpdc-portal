<?php

declare(strict_types=1);

namespace Cpdc\Skills;

use Cpdc\App;
use Cpdc\Http\Request;
use Cpdc\Http\Response;
use Cpdc\Http\Validator;
use Cpdc\Profile\ProfileController;
use Cpdc\Http\Router;

/** CPDC keeps the skill areas (skills.manage): list, add, rename, reorder, retire. Every change is audited. */
final class SkillAreaController
{
    public static function routes(Router $router): Router
    {
        return $router
            ->add('GET', '/api/skills/manage', self::list(...))
            ->add('POST', '/api/skills/manage', self::create(...))
            ->add('PUT', '/api/skills/manage/order', self::reorder(...))
            ->add('PUT', '/api/skills/manage/{id}', self::update(...))
            ->add('PATCH', '/api/skills/manage/{id}', self::retire(...));
    }

    /** @param array<string, string> $params */
    public static function list(Request $req, array $params, App $app): Response
    {
        $admin = self::admin($req, $app);

        return Response::json(['items' => (new SkillAreaAdmin($app->pdo()))->list($admin['organisation_id'])]);
    }

    /** @param array<string, string> $params */
    public static function create(Request $req, array $params, App $app): Response
    {
        $admin = self::admin($req, $app);
        $body = (new Validator())->validate(ProfileController::SCHEMAS . 'skill-area.save.json', $req->json());
        $service = new SkillAreaAdmin($app->pdo());
        $service->create($admin, (string) $body['name'], (string) ($body['description'] ?? ''));

        return Response::json(['items' => $service->list($admin['organisation_id'])], 201);
    }

    /** @param array<string, string> $params */
    public static function update(Request $req, array $params, App $app): Response
    {
        $admin = self::admin($req, $app);
        $body = (new Validator())->validate(ProfileController::SCHEMAS . 'skill-area.save.json', $req->json());
        $service = new SkillAreaAdmin($app->pdo());
        $service->rename($admin, (int) $params['id'], (string) $body['name'], (string) ($body['description'] ?? ''));

        return Response::json(['items' => $service->list($admin['organisation_id'])]);
    }

    /** @param array<string, string> $params */
    public static function retire(Request $req, array $params, App $app): Response
    {
        $admin = self::admin($req, $app);
        $body = (new Validator())->validate(ProfileController::SCHEMAS . 'skill-area.retire.json', $req->json());
        $service = new SkillAreaAdmin($app->pdo());
        $service->setRetired($admin, (int) $params['id'], (bool) $body['retired']);

        return Response::json(['items' => $service->list($admin['organisation_id'])]);
    }

    /** @param array<string, string> $params */
    public static function reorder(Request $req, array $params, App $app): Response
    {
        $admin = self::admin($req, $app);
        $body = (new Validator())->validate(ProfileController::SCHEMAS . 'skill-area.order.json', $req->json());
        /** @var list<int> $ids */
        $ids = array_map('intval', (array) $body['ids']);
        $service = new SkillAreaAdmin($app->pdo());
        $service->reorder($admin, $ids);

        return Response::json(['items' => $service->list($admin['organisation_id'])]);
    }

    /**
     * @return array{id: int, organisation_id: int, email: string|null, display_name: string, role: string,
     *     active: int, onboarded_at: string|null, provider: string}
     */
    private static function admin(Request $req, App $app): array
    {
        $user = $req->user ?? throw new \LogicException('route is not public');
        $app->access()->require($user, 'skills.manage');

        return $user;
    }
}
