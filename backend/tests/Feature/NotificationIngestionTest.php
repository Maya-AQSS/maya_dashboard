<?php

declare(strict_types=1);

use App\Events\NotificationCreated;
use App\Models\Notification;
use App\Models\NotificationDefinition;
use App\Models\User;
use App\Services\Contracts\NotificationIngestionServiceInterface;
use Database\Seeders\NotificationDefinitionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

/*
| De mensaje de la cola a fila en `notifications`: qué se guarda, qué se descarta y qué rastro deja.
*/
beforeEach(function () {
    $this->freezeSecond();
    $this->signIn('dashboard.notifications.index', 'dashboard.notifications.update');
    $this->ingest = fn (array $payload = [], string $messageId = 'm-1'): bool => app(NotificationIngestionServiceInterface::class)
        ->ingest([...['app' => 'maya-dms', 'type' => 'x', 'recipient_keycloak_id' => $this->userId, 'title' => 'Título'], ...$payload], $messageId);
});

// ─── Avisos que antes se perdían ──────────────────────────────────────────────

it('guarda el aviso aunque falle la caché', function () {
    Exceptions::fake();
    Cache::shouldReceive('get', 'put', 'remember')->andThrow(new RuntimeException('Redis caído'));

    expect(($this->ingest)())->toBeTrue();

    $this->assertDatabaseCount('notifications', 1);
    Exceptions::assertReported(RuntimeException::class);
});

it('conserva la fecha original del mensaje y usa la actual si no vale', function (mixed $sent, ?string $saved) {
    expect(($this->ingest)(['created_at' => $sent]))->toBeTrue();

    expect(Notification::sole()->created_at->toIso8601ZuluString())->toBe($saved ?? now()->toIso8601ZuluString());
})->with([
    'válida' => ['2020-01-02T03:04:05Z', '2020-01-02T03:04:05Z'],
    'con zona horaria' => ['2020-01-02T03:04:05+02:00', '2020-01-02T01:04:05Z'],
    'mal escrita' => ['31/12/2026 10:00', null],
    'año imposible' => ['0000-00-00 00:00:00', null],
    'no es texto' => [['a'], null],
]);

it('avisa a un usuario desde el momento de su alta', function () {
    $id = '6555faeb-aad4-468c-9d8b-a3917c118af5';
    expect(($this->ingest)(['recipient_keycloak_id' => $id], 'antes'))->toBeFalse();

    User::forceCreate(['id' => $id, 'email' => 'nueva@maya.test', 'name' => 'Nueva', 'is_active' => true]);

    expect(($this->ingest)(['recipient_keycloak_id' => $id], 'después'))->toBeTrue();
});

it('recorta un título largo en vez de perder el aviso', function () {
    expect(($this->ingest)(['title' => str_repeat('á', 300)]))->toBeTrue();

    expect(mb_strlen(Notification::sole()->title))->toBe(200);
});

it('un mensaje con un id repetido no duplica el aviso ya guardado, no lo cambia y no vuelve a sonar', function () {
    Event::fake([NotificationCreated::class]);
    ($this->ingest)(['url' => '/uno'], 'mismo');
    $saved = Notification::sole()->getAttributes();
    $this->travel(5)->minutes();

    expect(($this->ingest)([
        'app' => 'maya-logs', 'type' => 'y', 'title' => 'Otro', 'body' => 'Otro', 'url' => '/otro',
        'severity' => 'critical', 'recipient_keycloak_id' => $this->createUser(),
    ], 'mismo'))->toBeTrue();

    expect(Notification::sole()->getAttributes())->toBe($saved);
    Event::assertDispatchedTimes(NotificationCreated::class, 1);
});

// ─── Parámetros ───────────────────────────────────────────────────────────────

it('un parámetro que no es texto no rompe la bandeja', function () {
    expect(($this->ingest)([
        'title_key' => 'notifications.document.published.body',
        'params' => ['document_title' => ['Acta', 'Anexo'], 'extra' => ['a' => ['b' => 1]], 'count' => 3],
    ]))->toBeTrue();

    expect(Notification::sole()->params)->toEqual(['document_title' => 'Acta, Anexo', 'count' => 3]);
    $this->getJson('/api/v1/notifications', ['Accept-Language' => 'es'])->assertOk()->assertJsonPath('data.0.title', 'El documento Acta, Anexo ha sido publicado.');
});

it('la bandeja se abre y el aviso se marca aunque ya estuviera guardado con un parámetro ilegible', function () {
    $saved = Notification::factory()->create([
        'recipient_id' => $this->userId, 'title' => null, 'read_at' => null,
        'title_key' => 'notifications.document.published.body', 'params' => ['document_title' => ['a', 'b']],
    ]);

    $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1, 'data');
    $this->postJson("/api/v1/notifications/{$saved->id}/read")->assertOk();
});

it('sin un parámetro del enlace, guarda el aviso sin enlace y lo registra', function () {
    NotificationDefinition::factory()->create(['key' => 'document.x', 'url_template' => '/documents/{document_id}']);

    expect(($this->ingest)(['type' => 'document.x']))->toBeTrue();

    expect(Notification::sole()->url)->toBeNull()
        ->and($this->publishedLogs)->toHaveCount(1)
        ->and($this->publishedLogs[0]['errorCode'])->toBe('LAR-DASH-007')
        ->and($this->publishedLogs[0]['metadata']['url_template'])->toBe('/documents/{document_id}');
});

// ─── Quién avisa y a dónde lleva ──────────────────────────────────────────────

it('descarta un tipo de aviso que envía otra aplicación', function () {
    NotificationDefinition::factory()->create(['key' => 'role.assigned', 'source_app' => 'maya-authorization']);

    expect(($this->ingest)(['type' => 'role.assigned', 'app' => 'maya-dms']))->toBeFalse()
        ->and(($this->ingest)(['type' => 'role.assigned', 'app' => 'maya-authorization'], 'm-2'))->toBeTrue();

    expect(Notification::sole()->message_id)->toBe('m-2')
        ->and($this->publishedLogs)->toHaveCount(1)
        ->and($this->publishedLogs[0]['errorCode'])->toBe('LAR-DASH-003')
        ->and($this->publishedLogs[0]['metadata'])->toMatchArray(['message_id' => 'm-1', 'app' => 'maya-dms', 'type' => 'role.assigned']);
});

it('admite los avisos de cada aplicación tal como los firma', function (string $app, string $type) {
    $this->seed(NotificationDefinitionSeeder::class);

    expect(($this->ingest)(['app' => $app, 'type' => $type]))->toBeTrue();

    $this->assertDatabaseCount('notifications', 1);
})->with([
    'regla de documentos' => ['dms', 'dms.generic_condition'],
    'evento de documentos' => ['maya-dms', 'document.published'],
    'permisos' => ['maya-authorization', 'role.assigned'],
    'registros' => ['maya-logs', 'logs.error_spike'],
    'fichaje' => ['maya-dashboard', 'attendance.not_clocked_in'],
    'tipo sin catálogo' => ['maya-template', 'item.created'],
]);

it('solo guarda enlaces a una ruta o a una dirección http(s)', function (string $url, bool $valid) {
    expect(($this->ingest)(['url' => $url]))->toBeTrue();

    expect(Notification::sole()->url)->toBe($valid ? $url : null)
        ->and(array_column($this->publishedLogs, 'errorCode'))->toBe($valid ? [] : ['LAR-DASH-007']);
})->with([
    'ruta' => ['/documents/7?tab=a b#c', true],
    'raíz' => ['/', true],
    'https' => ['https://dms.maya.test/documents/7', true],
    'http en mayúsculas' => ['HTTP://dms.maya.test', true],
    'javascript' => ['javascript:alert(1)', false],
    'javascript con espacios' => [" \tjavascript:alert(1)", false],
    'data' => ['data:text/html,x', false],
    'otro sitio sin esquema' => ['//sitio.test/x', false],
    'otro sitio con barra invertida' => ['/\\sitio.test/x', false],
    'otro sitio con un salto' => ["/\n/sitio.test/x", false],
    'salto al final' => ["/x\n", false],
    'texto suelto' => ['documents/7', false],
]);

it('un enlace que no se admite deja el de su tipo', function () {
    NotificationDefinition::factory()->create(['key' => 'document.x', 'source_app' => 'maya-dms', 'url_template' => '/documents/{document_id}']);

    expect(($this->ingest)(['type' => 'document.x', 'url' => 'javascript:alert(1)', 'params' => ['document_id' => 7]]))->toBeTrue();

    expect(Notification::sole()->url)->toBe('/documents/7');
});

// ─── Mensajes que no se pueden guardar ────────────────────────────────────────

it('descarta con registro lo que no se puede guardar, en vez de reintentarlo', function (array $payload, string $messageId = 'm-1') {
    expect(($this->ingest)($payload, $messageId))->toBeFalse();

    $this->assertDatabaseCount('notifications', 0);
    expect($this->publishedLogs)->toHaveCount(1)
        ->and($this->publishedLogs[0]['severity'])->toBe('medium')
        ->and($this->publishedLogs[0]['errorCode'])->toBe('LAR-DASH-003')
        ->and($this->publishedLogs[0]['metadata'])->toMatchArray(['message_id' => $messageId, 'app' => $payload['app'] ?? 'maya-dms']);
})->with([
    'gravedad desconocida' => [['severity' => 'urgent']],
    'ámbito desconocido' => [['scope' => 'planeta']],
    'aplicación larga' => [['app' => str_repeat('a', 65)]],
    'clave larga' => [['title_key' => str_repeat('k', 201)]],
    'enlace largo' => [['url' => '/'.str_repeat('u', 2048)]],
    'título que no es texto' => [['title' => ['a']]],
    'sin destinatario' => [['recipient_keycloak_id' => null]],
    'destinatario vacío' => [['recipient_keycloak_id' => '']],
    'both sin destinatario' => [['recipient_keycloak_id' => '', 'scope' => 'both']],
    'sin texto y de tipo desconocido' => [['title' => '']],
    'message_id vacío' => [[], ''],
    'message_id largo' => [[], str_repeat('i', 256)],
]);

it('quita el carácter nulo, que PostgreSQL no admite', function () {
    expect(($this->ingest)(['title' => "Tí\0tulo", 'metadata' => ['a' => ['b' => "c\0d"]]]))->toBeTrue();

    expect(Notification::sole())->title->toBe('Título')->metadata->toBe(['a' => ['b' => 'cd']]);
});

it('quita el carácter nulo también de las claves', function (array $payload) {
    expect(($this->ingest)($payload))->toBeTrue();

    expect(Notification::sole())->metadata->toBe(['a' => ['bc' => 1]])->params->toEqual(['total' => 3]);
})->with([[['metadata' => ['a' => ["b\0c" => 1]], 'params' => ["to\0tal" => 3]]]]);

it('descarta un message_id que la base no admite, y el registro se puede publicar', function (string $messageId, string $logged) {
    expect(($this->ingest)(["cla\0ve" => 1], $messageId))->toBeFalse();

    $this->assertDatabaseCount('notifications', 0);
    expect($this->publishedLogs[0]['errorCode'])->toBe('LAR-DASH-003')
        ->and($this->publishedLogs[0]['metadata']['message_id'])->toBe($logged)
        ->and($this->publishedLogs[0]['metadata']['payload_keys'])->toContain('clave')
        ->and(json_encode($this->publishedLogs[0]))->toBeString()->not->toContain('\\u0000');
})->with([
    'no es UTF-8' => ["m-\xFF", 'm-?'],
    'lleva un nulo' => ["m-\0-1", 'm--1'],
]);

it('registra qué mensaje era cuando el destinatario no existe', function () {
    expect(($this->ingest)(['recipient_keycloak_id' => 'nadie']))->toBeFalse();

    expect($this->publishedLogs)->toHaveCount(1)
        ->and($this->publishedLogs[0]['severity'])->toBe('medium')
        ->and($this->publishedLogs[0]['errorCode'])->toBe('LAR-DASH-004')
        ->and($this->publishedLogs[0]['metadata'])->toBe(['message_id' => 'm-1', 'app' => 'maya-dms', 'type' => 'x', 'recipient_keycloak_id' => 'nadie']);
});

// ─── Emisión en tiempo real ───────────────────────────────────────────────────

it('un fallo de Reverb no pierde el aviso y queda registrado con su id', function () {
    Event::listen(NotificationCreated::class, fn () => throw new RuntimeException('Reverb caído'));

    expect(($this->ingest)())->toBeTrue();

    $saved = Notification::sole();
    expect($this->publishedLogs)->toHaveCount(1)
        ->and($this->publishedLogs[0]['severity'])->toBe('medium')
        ->and($this->publishedLogs[0]['errorCode'])->toBe('LAR-DASH-006')
        ->and($this->publishedLogs[0]['metadata'])->toMatchArray(['message_id' => 'm-1', 'notification_id' => $saved->id]);
});

it('un aviso con destinatario solo sale por su canal', function (string $user, string $scope, array $channels) {
    expect(array_map(fn ($c) => $c->name, (new NotificationCreated([], $user, $scope))->broadcastOn()))->toBe($channels);
})->with([
    'personal' => ['u1', 'user', ['private-notifications.u1']],
    'común' => ['', 'dashboard', ['private-notifications.dashboard']],
    'personal, con ámbito both' => ['u1', 'both', ['private-notifications.u1']],
    'personal, con ámbito dashboard' => ['u1', 'dashboard', ['private-notifications.u1']],
]);

it('un aviso largo en varios idiomas cabe en lo que admite Reverb', function () {
    $texts = array_fill_keys(['es', 'va', 'en'], '<p>'.str_repeat('Añadido ', 600).'</p>');
    $event = new NotificationCreated(['id' => 7, 'title' => 'T', 'body' => $texts['es'], 'metadata' => ['panel_alert_id' => 3, 'i18n' => ['body' => $texts]]], 'u1');

    $sent = $event->broadcastWith();

    expect(strlen(json_encode(json_encode($sent))))->toBeLessThan(10_000)
        ->and($sent['id'])->toBe(7)
        ->and($sent['metadata']['panel_alert_id'])->toBe(3)
        ->and($sent['metadata']['i18n']['body']['va'])->toStartWith('Añadido Añadido');

    $short = ['id' => 7, 'body' => '<p>Corto</p>', 'metadata' => []];
    expect((new NotificationCreated($short, 'u1'))->broadcastWith())->toBe($short);
});

// ─── Auditoría del alta ───────────────────────────────────────────────────────

it('audita el alta aunque Odoo no diga el nombre del destinatario', function () {
    Exceptions::fake();
    User::retrieved(fn () => throw new RuntimeException('Odoo caído'));

    expect(($this->ingest)())->toBeTrue();

    expect(array_column($this->audits, 'action'))->toBe(['created'])
        ->and($this->audits[0]['newValue']['_context']['recipient'])->toBe($this->userId);
    Exceptions::assertReported(RuntimeException::class);
    User::flushEventListeners();
});

it('el alta no busca a un usuario vacío', function () {
    DB::enableQueryLog();
    ($this->ingest)();

    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => in_array('', $q['bindings'], true)))->toBeEmpty();
});
