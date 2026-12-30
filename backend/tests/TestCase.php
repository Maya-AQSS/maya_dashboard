<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maya\Messaging\Contracts\MessagePublisher;

abstract class TestCase extends BaseTestCase
{
    /**
     * La comprobación va aquí y no en setUp(): RefreshDatabase, que borra la base entera, se ejecuta
     * dentro de parent::setUp(). Se mira la conexión y no el entorno porque, con la configuración en
     * caché, no cuenta phpunit.xml: la suite recibiría la base de desarrollo, y con otro APP_ENV.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();
        $database = DB::connection()->getDatabaseName();

        if (! str_ends_with($database, '_test')) {
            $this->fail("Los tests no deben usar la base [{$database}]. Ejecuta antes `php artisan config:clear`.");
        }
    }

    /**
     * Ninguna prueba habla con RabbitMQ. Sin esto, cada publicación sin simular intentaba conectar:
     * la suite tardaba de segundos a dos minutos según cómo fallara la conexión.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(MessagePublisher::class, new class implements MessagePublisher
        {
            public function publish(string $exchange, string $routingKey, array $payload, array $properties = []): void {}
        });
    }

    /**
     * Injects a fake Keycloak JWT user profile into the next test request.
     * This simulates the attribute that JwtMiddleware writes, without needing a real JWT.
     *
     * Usage:
     *   $this->withJwtUser($user->id)->postJson('/api/v1/alerts/1/acknowledge')
     */
    protected function withJwtUser(string $keycloakUuid): static
    {
        $this->app->resolving(Request::class, function (Request $request) use ($keycloakUuid): void {
            $request->attributes->set('jwt_user', ['id' => $keycloakUuid, 'sub' => $keycloakUuid]);
        });

        return $this;
    }

    /**
     * Evalúa config/<name>.php con las variables de entorno dadas y las restaura después: los
     * ficheros de configuración se cargan al arrancar, con el entorno de las pruebas.
     *
     * @param  array<string, string|null>  $env  Con null, la variable no existe.
     * @return array<string, mixed>
     */
    protected function configWithEnv(string $name, array $env): array
    {
        $previous = [];
        foreach ($env as $key => $value) {
            $previous[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv($key);
        }

        try {
            return require config_path("{$name}.php");
        } finally {
            foreach ($previous as $key => [$server, $envConst, $process]) {
                putenv($process === false ? $key : "{$key}={$process}");
                if ($server === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $server;
                }
                if ($envConst === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $envConst;
                }
            }
        }
    }
}
