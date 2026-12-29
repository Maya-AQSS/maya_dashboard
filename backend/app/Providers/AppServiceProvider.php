<?php

declare(strict_types=1);

namespace App\Providers;

use App\Broadcasting\CloseLongLivedConnections;
use App\Models\PanelAlert;
use App\Repositories\Contracts\AlertAudienceRepositoryInterface;
use App\Repositories\Contracts\ApplicationRepositoryInterface;
use App\Repositories\Contracts\AttendanceRepositoryInterface;
use App\Repositories\Contracts\BookingRepositoryInterface;
use App\Repositories\Contracts\NotificationDefinitionRepositoryInterface;
use App\Repositories\Contracts\NotificationRepositoryInterface;
use App\Repositories\Contracts\NotificationRuleRepositoryInterface;
use App\Repositories\Contracts\PanelAlertRepositoryInterface;
use App\Repositories\Contracts\UserDashboardLayoutRepositoryInterface;
use App\Repositories\Contracts\UserFavoriteApplicationRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Eloquent\AlertAudienceRepository;
use App\Repositories\Eloquent\ApplicationRepository;
use App\Repositories\Eloquent\AttendanceRepository;
use App\Repositories\Eloquent\BookingRepository;
use App\Repositories\Eloquent\NotificationDefinitionRepository;
use App\Repositories\Eloquent\NotificationRepository;
use App\Repositories\Eloquent\NotificationRuleRepository;
use App\Repositories\Eloquent\PanelAlertRepository;
use App\Repositories\Eloquent\UserDashboardLayoutRepository;
use App\Repositories\Eloquent\UserFavoriteApplicationRepository;
use App\Repositories\Eloquent\UserRepository;
use App\Repositories\Resolvers\DashboardProfileResolver;
use App\Services\Alerts\AlertAudienceService;
use App\Services\Alerts\AlertAudienceValidator;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\OdooAttendanceClient;
use App\Services\Booking\BookingService;
use App\Services\Contracts\AlertAudienceServiceInterface;
use App\Services\Contracts\AlertAudienceValidatorInterface;
use App\Services\Contracts\ApplicationServiceInterface;
use App\Services\Contracts\AttendanceReminderServiceInterface;
use App\Services\Contracts\AttendanceServiceInterface;
use App\Services\Contracts\AttendanceWriterInterface;
use App\Services\Contracts\BookingServiceInterface;
use App\Services\Contracts\NotificationDefinitionServiceInterface;
use App\Services\Contracts\NotificationIngestionServiceInterface;
use App\Services\Contracts\NotificationRuleServiceInterface;
use App\Services\Contracts\NotificationSampleServiceInterface;
use App\Services\Contracts\NotificationServiceInterface;
use App\Services\Contracts\PanelAlertNotificationServiceInterface;
use App\Services\Contracts\PanelAlertServiceInterface;
use App\Services\Contracts\UserDashboardLayoutServiceInterface;
use App\Services\Contracts\UserFavoriteApplicationServiceInterface;
use App\Services\Dashboard\ApplicationService;
use App\Services\Dashboard\UserDashboardLayoutService;
use App\Services\Dashboard\UserFavoriteApplicationService;
use App\Services\Notifications\AttendanceReminderService;
use App\Services\Notifications\NotificationDefinitionService;
use App\Services\Notifications\NotificationIngestionService;
use App\Services\Notifications\NotificationRuleService;
use App\Services\Notifications\NotificationSampleService;
use App\Services\Notifications\NotificationService;
use App\Services\PanelAlerts\PanelAlertNotificationService;
use App\Services\PanelAlerts\PanelAlertService;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Maya\Auth\Models\BaseJwtUser;
use Maya\Auth\Support\JwtSubject;
use Maya\Messaging\Publishers\ResilientLogPublisher;
use Maya\Platform\Support\RegistersFdwBootstrap;
use Maya\Profile\Migrations as ProfileMigrations;
use Maya\Profile\Repositories\Contracts\UserProfileResolverInterface;
use Maya\Translations\Migrations as TranslationMigrations;
use React\EventLoop\Loop;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ResilientLogPublisher::class);
        $this->app->singleton(CloseLongLivedConnections::class);

        // Dashboard area — applications, favorites, layout.
        $this->app->singleton(ApplicationRepositoryInterface::class, ApplicationRepository::class);
        $this->app->singleton(UserFavoriteApplicationRepositoryInterface::class, UserFavoriteApplicationRepository::class);
        $this->app->singleton(UserDashboardLayoutRepositoryInterface::class, UserDashboardLayoutRepository::class);
        $this->app->singleton(UserRepositoryInterface::class, UserRepository::class);

        $this->app->singleton(ApplicationServiceInterface::class, ApplicationService::class);
        $this->app->singleton(UserFavoriteApplicationServiceInterface::class, UserFavoriteApplicationService::class);
        $this->app->singleton(UserDashboardLayoutServiceInterface::class, UserDashboardLayoutService::class);

        // Notifications.
        $this->app->singleton(NotificationRepositoryInterface::class, NotificationRepository::class);
        $this->app->singleton(NotificationDefinitionRepositoryInterface::class, NotificationDefinitionRepository::class);
        $this->app->singleton(NotificationRuleRepositoryInterface::class, NotificationRuleRepository::class);
        $this->app->singleton(NotificationServiceInterface::class, NotificationService::class);
        $this->app->singleton(NotificationIngestionServiceInterface::class, NotificationIngestionService::class);
        $this->app->singleton(NotificationDefinitionServiceInterface::class, NotificationDefinitionService::class);
        $this->app->singleton(NotificationRuleServiceInterface::class, NotificationRuleService::class);
        $this->app->singleton(AttendanceReminderServiceInterface::class, AttendanceReminderService::class);
        $this->app->singleton(NotificationSampleServiceInterface::class, NotificationSampleService::class);

        // Audience targeting (shared by panel alerts and notification definitions).
        $this->app->singleton(AlertAudienceRepositoryInterface::class, AlertAudienceRepository::class);
        $this->app->singleton(AlertAudienceValidatorInterface::class, AlertAudienceValidator::class);
        $this->app->singleton(AlertAudienceServiceInterface::class, AlertAudienceService::class);

        // Panel Alerts (manual alerts for the dashboard widget + bell).
        $this->app->singleton(PanelAlertRepositoryInterface::class, PanelAlertRepository::class);
        $this->app->singleton(PanelAlertNotificationServiceInterface::class, PanelAlertNotificationService::class);
        $this->app->singleton(PanelAlertServiceInterface::class, PanelAlertService::class);

        // Odoo-sourced widgets (read-only via postgres_fdw). Los fichajes se escriben por el
        // endpoint de maya_attendance (D21), nunca por FDW.
        $this->app->singleton(AttendanceRepositoryInterface::class, AttendanceRepository::class);
        $this->app->singleton(AttendanceWriterInterface::class, fn (): OdooAttendanceClient => new OdooAttendanceClient(
            baseUrl: config('services.odoo.url'),
            apiKey: config('services.odoo.attendance_api_key'),
            timeout: (float) config('services.odoo.timeout', 5),
        ));
        $this->app->singleton(AttendanceServiceInterface::class, fn ($app): AttendanceService => new AttendanceService(
            $app->make(AttendanceRepositoryInterface::class),
            $app->make(AttendanceWriterInterface::class),
            (string) config('services.odoo.attendance_terminal_id', 'dashboard'),
        ));
        $this->app->singleton(BookingRepositoryInterface::class, BookingRepository::class);
        $this->app->singleton(BookingServiceInterface::class, BookingService::class);

        // Resolver de perfil enriquecido cross-app: el shared MeController consume
        // este binding para devolver /me con permissions/study_type_ids/study_ids/
        // module_ids/team_ids/teams enriquecidos desde las FDW locales (mismas
        // vistas que el resto de apps Maya proyectan localmente — sin
        // dependencias cruzadas en runtime).
        $this->app->singleton(UserProfileResolverInterface::class, DashboardProfileResolver::class);
    }

    public function boot(): void
    {
        $this->ensureSecretsAreSet();

        // Bootstrap FDW/broadcast/guard compartido (shared-platform-laravel):
        //   - Migraciones FDW de `shared-profile-laravel`:
        //       · academicAssignments: user_study_types, user_studies, user_course_modules
        //       · teams: teams, team_members
        //       · userPermissions: user_resolved_permissions (la vista remota se
        //         configura por app en `database.fdw.user_permissions.remote_view`).
        //       · languages: catálogo de idiomas activos (Odoo res.lang) para
        //         GET /api/v1/languages — extra de dashboard.
        //       · translations: tabla polimórfica de traducciones (alertas
        //         multiidioma) — extra de dashboard, de shared-translations-laravel.
        //   - Limpieza FDW antes de migrate:fresh/db:wipe (db:wipe no elimina
        //     vistas ni foreign tables FDW; sin esto el rewrite de la vista
        //     `teams` falla con «cannot drop columns from view»).
        //   - Broadcasting auth endpoint protegido por JWT bajo /api/v1 (anula el
        //     `/broadcasting/auth` por defecto con middleware `web` de sesión).
        //   - Guard JWT stateless `jwt-token`: resuelve App\Models\User desde el
        //     atributo 'jwt_user' que JwtMiddleware deposita tras validar el token.
        RegistersFdwBootstrap::register($this, [
            'broadcastMiddleware' => ['api', 'auth.keycloak'],
            'profileMigrations' => [
                ProfileMigrations::users(),
                ProfileMigrations::academicAssignments(),
                ProfileMigrations::academicCatalogs(),
                ProfileMigrations::teams(),
                ProfileMigrations::userPermissions(),
                ProfileMigrations::languages(),
                TranslationMigrations::translations(),
            ],
        ]);

        // Guard `jwt-claims` (config/auth.php): el usuario son los claims que JwtMiddleware deja
        // en `jwt_user`, sin buscarlo en la vista FDW `users`. Autoriza los canales de
        // notificaciones (routes/channels.php), que piden las 5 apps con su propio token (D37:
        // audiencia maya-dashboard): el canal depende solo del `sub` del token, no de la app ni de
        // que el usuario esté ya en Odoo.
        Auth::viaRequest('jwt-claims', static function (Request $request): ?BaseJwtUser {
            return JwtSubject::fromRequest($request) !== null
                ? new BaseJwtUser(JwtSubject::claims($request))
                : null;
        });

        // En el bucle del propio Reverb, el único proceso que tiene las conexiones. Un error aquí lo pararía.
        Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
            if ($event->command === 'reverb:start') {
                Loop::addPeriodicTimer(30, static fn () => rescue(static fn () => app(CloseLongLivedConnections::class)()));
            }
        });

        // Morph alias estable para la tabla `translations` (evita guardar el FQCN).
        Relation::enforceMorphMap([
            'panel_alert' => PanelAlert::class,
        ]);
    }

    /**
     * Sin una clave de cifrado válida o sin el secreto de Reverb, cualquiera puede hacer las firmas
     * que comprueba la app: mejor que no arranque. En local los rellena up.sh, que ya usa artisan.
     */
    private function ensureSecretsAreSet(): void
    {
        if ($this->app->environment('local', 'testing')) {
            return;
        }

        // Falla también con una clave que no mide lo que debe, como «base64:».
        $this->app->make('encrypter');

        if (config('broadcasting.default') === 'reverb' && blank(config('reverb.apps.apps.0.secret'))) {
            throw new RuntimeException('REVERB_APP_SECRET is not configured.');
        }
    }
}
