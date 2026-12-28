<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\DTOs\AlertAudienceDto;
use App\Models\PanelAlert;
use App\Models\User;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maya\Auth\Middleware\JwtMiddleware;
use Maya\Messaging\Publishers\AuditPublisher;
use Maya\Messaging\Publishers\LogPublisher;
use Maya\Messaging\Publishers\NotificationPublisher;
use Mockery;
use ReflectionMethod;

/**
 * Sesión de un usuario del dashboard con los permisos que se le den. Solo se salta la firma del
 * JWT: el middleware de permisos corre de verdad. Los publicadores AMQP guardan lo que se les
 * pide publicar, con el nombre de cada argumento.
 */
trait ActsAsDashboardUser
{
    public string $userId;

    /** @var list<array<string, mixed>> */
    public array $sentNotifications = [];

    /** @var list<array<string, mixed>> */
    public array $audits = [];

    /** @var list<array<string, mixed>> */
    public array $publishedLogs = [];

    protected function signIn(string ...$permissions): void
    {
        config(['broadcasting.default' => 'null', 'messaging.app' => 'maya-dashboard']);
        $this->withoutMiddleware(JwtMiddleware::class);

        $this->recordCalls(NotificationPublisher::class, 'send', $this->sentNotifications);
        $this->recordCalls(AuditPublisher::class, 'publish', $this->audits);
        $this->recordCalls(LogPublisher::class, 'publish', $this->publishedLogs);

        $this->userId = $this->createUser();
        $this->grant(...$permissions);

        $this->app['events']->listen(RouteMatched::class, function (RouteMatched $event): void {
            $event->request->attributes->set('jwt_user', ['id' => $this->userId, 'sub' => $this->userId]);
        });
    }

    protected function createUser(bool $active = true): string
    {
        $id = (string) Str::uuid();
        User::forceCreate(['id' => $id, 'email' => "{$id}@maya.test", 'name' => 'Usuario', 'is_active' => $active]);

        return $id;
    }

    protected function grant(string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            DB::table('user_resolved_permissions')->insert(['user_id' => $this->userId, 'permission_slug' => $permission]);
        }
        Cache::flush();
    }

    protected function joinTeam(string $userId, string $teamId): void
    {
        DB::table('teams')->insertOrIgnore(['id' => $teamId, 'name' => $teamId, 'is_department' => false]);
        DB::table('team_members')->insert(['id' => (string) Str::uuid(), 'team_id' => $teamId, 'user_id' => $userId]);
    }

    protected function teamAudience(string $teamId): AlertAudienceDto
    {
        return AlertAudienceDto::fromArray(['notify_all' => false, 'audience_kind' => 'team', 'audience_team_id' => $teamId]);
    }

    /**
     * Alerta ya guardada; lo que se publica al crearla no cuenta para la prueba.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function createAlert(array $overrides = []): PanelAlert
    {
        $alert = PanelAlert::forceCreate(array_merge([
            'text' => 'Aviso',
            'severity' => 'high',
            'visible_from' => now()->subHour(),
            'visible_until' => now()->addDay(),
            'source' => 'manual',
            'created_by' => $this->userId,
            'audience' => AlertAudienceDto::allRecipients(),
        ], $overrides));

        $this->sentNotifications = $this->audits = $this->publishedLogs = [];

        return $alert;
    }

    /**
     * @param  class-string  $class
     * @param  list<array<string, mixed>>  $calls
     */
    private function recordCalls(string $class, string $method, array &$calls): void
    {
        $names = array_map(fn ($p) => $p->getName(), (new ReflectionMethod($class, $method))->getParameters());

        $mock = Mockery::mock($class);
        $mock->shouldReceive($method)->andReturnUsing(function (...$args) use ($names, &$calls): void {
            // Mockery entrega los argumentos con nombre por posición.
            $calls[] = array_combine(array_slice($names, 0, count($args)), $args);
        });
        $this->app->instance($class, $mock);
    }
}
