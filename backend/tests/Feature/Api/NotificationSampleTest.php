<?php

declare(strict_types=1);

use App\Events\NotificationCreated;
use App\Models\Notification;
use App\Models\NotificationDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Maya\Auth\Middleware\RequirePermissionMiddleware;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

beforeEach(function () {
    $this->signIn('dashboard.panel_alerts.update');
});

it('fires a sample notification of a type to the current user', function () {
    NotificationDefinition::factory()->create([
        'key' => 'document.published',
        'category' => 'event',
        'default_severity' => 'info',
        'url_template' => '/documents/{document_id}',
        'title_key' => 'notifications.document.published.title',
        'body_key' => 'notifications.document.published.body',
        'enabled' => true,
    ]);

    $response = $this->postJson('/api/v1/notifications/fire-sample', ['key' => 'document.published']);

    $response->assertOk();
    expect($response->json('data.delivered'))->toBeTrue();

    $n = Notification::where('type', 'document.published')->where('recipient_id', $this->userId)->latest('id')->first();
    expect($n)->not->toBeNull();
    expect($n->severity)->toBe('info');
    expect($n->url)->toBe('/documents/DOC-123'); // url_template filled from sample params
    expect($n->params['document_title'])->toBe('Acta de ejemplo');
});

it('validates that key is required', function () {
    $this->postJson('/api/v1/notifications/fire-sample', [])->assertStatus(422);
});

it('respects the gate — disabled type is not delivered', function () {
    NotificationDefinition::factory()->disabled()->create(['key' => 'document.rejected', 'category' => 'event']);

    $response = $this->postJson('/api/v1/notifications/fire-sample', ['key' => 'document.rejected']);

    $response->assertOk();
    // The sample service short-circuits disabled types so the UI can warn instead of
    // showing success (the AMQP ingest path would ACK them with true).
    expect($response->json('data.delivered'))->toBeFalse();
    expect(Notification::where('type', 'document.rejected')->count())->toBe(0); // nothing persisted
});

it('envía la muestra solo a quien la pide, también la de los tipos que van a todos', function () {
    Event::fake([NotificationCreated::class]);
    NotificationDefinition::factory()->scheduled()->create(['key' => 'logs.error_spike', 'default_severity' => 'critical']);

    $this->postJson('/api/v1/notifications/fire-sample', ['key' => 'logs.error_spike'])->assertOk();

    $sample = Notification::where('type', 'logs.error_spike')->sole();
    expect($sample->scope)->toBe('user')
        ->and($sample->recipient_id)->toBe($this->userId)
        ->and($sample->params['count'])->toBe(42);
    Event::assertDispatchedTimes(NotificationCreated::class, 1);
    Event::assertDispatched(
        NotificationCreated::class,
        fn (NotificationCreated $e): bool => array_map(fn ($c) => $c->name, $e->broadcastOn()) === ["private-notifications.{$this->userId}"],
    );
});

it('solo deja pedir muestras a quien puede editar las alertas', function (bool $withMiddleware) {
    if (! $withMiddleware) {
        $this->withoutMiddleware(RequirePermissionMiddleware::class);
    }
    DB::table('user_resolved_permissions')->delete();
    $this->grant('dashboard.notifications.index');
    NotificationDefinition::factory()->create(['key' => 'document.published']);

    $this->postJson('/api/v1/notifications/fire-sample', ['key' => 'document.published'])->assertForbidden();

    $this->assertDatabaseCount('notifications', 0);
})->with(['en la ruta' => true, 'en la petición' => false]);

it('rechaza un tipo que no está en el catálogo', function () {
    $this->postJson('/api/v1/notifications/fire-sample', ['key' => 'no.existe'])
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor('key');

    $this->assertDatabaseCount('notifications', 0);
});

it('limita las muestras por minuto', function () {
    NotificationDefinition::factory()->create(['key' => 'document.published']);

    foreach (range(1, 30) as $_) {
        $this->postJson('/api/v1/notifications/fire-sample', ['key' => 'document.published'])->assertOk();
    }
    $this->postJson('/api/v1/notifications/fire-sample', ['key' => 'document.published'])->assertTooManyRequests();
});
