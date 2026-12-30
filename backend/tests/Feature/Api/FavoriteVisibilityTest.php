<?php

declare(strict_types=1);

use App\Models\Application;
use App\Models\UserFavoriteApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

beforeEach(function () {
    $this->signIn();
    $this->url = "/api/v1/dashboard/user/{$this->userId}/favorites";
    $this->app_ = fn (array $attributes = []): Application => Application::create(['name' => 'App', 'slug' => fake()->unique()->slug(), 'traefik_url' => 'https://app.maya.test', ...$attributes]);
});

it('no deja marcar una aplicación que no se puede ver ni devuelve su dirección', function (array $hidden) {
    $app = ($this->app_)($hidden);

    $this->postJson($this->url, ['application_id' => $app->id])
        ->assertNotFound()
        ->assertDontSee('app.maya.test');

    $this->assertDatabaseCount('user_favorite_applications', 0);
})->with(['sin su permiso' => [['view_permission_slug' => 'otra.app']], 'inactiva' => [['is_active' => false]]]);

it('deja marcar una aplicación con permiso propio', function () {
    $this->grant('dms.login');
    $app = ($this->app_)(['view_permission_slug' => 'dms.login']);

    $this->postJson($this->url, ['application_id' => $app->id])->assertOk()->assertJsonPath('data.traefik_url', 'https://app.maya.test');
});

it('una favorita desaparece de la lista si se desactiva o se pierde el permiso, y se puede quitar', function (array $change) {
    $app = ($this->app_)();
    $this->postJson($this->url, ['application_id' => $app->id])->assertOk();

    $app->update($change);

    $this->getJson($this->url)->assertOk()->assertJsonCount(0, 'data');
    $this->deleteJson("{$this->url}/{$app->id}")->assertNoContent();
})->with(['desactivada' => [['is_active' => false]], 'sin permiso' => [['view_permission_slug' => 'otra.app']]]);

it('audita que se marca y se desmarca una favorita', function () {
    $app = ($this->app_)();

    $this->postJson($this->url, ['application_id' => $app->id])->assertOk();
    $this->postJson($this->url, ['application_id' => $app->id])->assertOk();
    $this->deleteJson("{$this->url}/{$app->id}")->assertNoContent();

    expect(array_column($this->audits, 'action'))->toBe(['created', 'deleted'])
        ->and($this->audits[0]['entityType'])->toBe('user_favorite_application')
        ->and($this->audits[0]['userId'])->toBe($this->userId)
        ->and($this->audits[0]['newValue']['application_id'])->toBe($app->id);
});

it('dos peticiones a la vez para la misma favorita acaban bien', function () {
    $app = ($this->app_)();
    $raced = false;
    // La otra petición guarda la fila entre la lectura y la escritura de esta.
    DB::listen(function ($query) use (&$raced, $app): void {
        if (! $raced && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"user_favorite_applications"')) {
            $raced = true;
            DB::table('user_favorite_applications')->insert(['user_id' => $this->userId, 'application_id' => $app->id]);
        }
    });

    $this->postJson($this->url, ['application_id' => $app->id])->assertOk();

    expect($raced)->toBeTrue()->and(UserFavoriteApplication::count())->toBe(1);
});

it('responde lo mismo a una aplicación oculta que a una que no existe', function () {
    $hidden = ($this->app_)(['view_permission_slug' => 'otra.app']);
    $missing = $hidden->id + 1000;

    $answers = array_map(function (int $id): string {
        $response = $this->postJson($this->url, ['application_id' => $id])->assertNotFound();

        return str_replace((string) $id, 'ID', $response->content());
    }, [$hidden->id, $missing]);

    expect($answers[0])->toBe($answers[1]);
});
