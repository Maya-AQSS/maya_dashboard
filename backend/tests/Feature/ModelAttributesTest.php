<?php

declare(strict_types=1);

use App\Models\Notification;
use App\Models\NotificationDefinition;
use App\Models\NotificationRule;
use App\Models\PanelAlert;
use App\Models\User;
use App\Services\Contracts\NotificationIngestionServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

it('no serializa los datos personales del usuario', function () {
    $user = (new User)->forceFill(['id' => 'x', 'name' => 'Ana', 'dni' => '1', 'employee_id' => '2', 'employee_type' => '3']);

    expect($user->toArray())->toBe(['id' => 'x', 'name' => 'Ana']);
});

it('toda columna propia se puede asignar: una que falte se pierde al guardar sin avisar', function (string $model) {
    $columns = array_diff(Schema::getColumnListing((new $model)->getTable()), ['id', 'created_at', 'updated_at']);

    expect(array_diff($columns, (new $model)->getFillable()))->toBe([]);
})->with([Notification::class, NotificationDefinition::class, NotificationRule::class, PanelAlert::class]);

it('el aviso guarda todo lo que trae el mensaje y lo que pone el catálogo', function () {
    $this->signIn();
    NotificationDefinition::factory()->create(['key' => 'document.x', 'target_app' => 'dms', 'default_severity' => 'high', 'url_template' => '/documents/{id}']);

    app(NotificationIngestionServiceInterface::class)->ingest([
        'app' => 'maya-dms', 'type' => 'document.x', 'recipient_keycloak_id' => $this->userId, 'title' => 'Título', 'body' => 'Cuerpo',
        'params' => ['id' => 7], 'channels' => ['app', 'email'], 'metadata' => ['origen' => 'prueba'], 'created_at' => '2026-01-02T03:04:05Z',
    ], 'm-1');

    expect(Notification::sole())
        ->message_id->toBe('m-1')->app->toBe('maya-dms')->type->toBe('document.x')->recipient_id->toBe($this->userId)
        ->title->toBe('Título')->body->toBe('Cuerpo')->params->toBe(['id' => 7])->severity->toBe('high')
        ->url->toBe('/documents/7')->target_app->toBe('dms')->scope->toBe('user')->channels->toBe(['app', 'email'])
        ->metadata->toBe(['origen' => 'prueba'])->created_at->toIso8601ZuluString()->toBe('2026-01-02T03:04:05Z');
});
