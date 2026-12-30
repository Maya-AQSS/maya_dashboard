<?php

declare(strict_types=1);

use App\Models\NotificationDefinition;
use App\Models\User;
use App\Services\Contracts\NotificationIngestionServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;

/**
 * El almacén `array` de las pruebas no serializa y oculta los objetos que en Redis vuelven como
 * `__PHP_Incomplete_Class` (`cache.serializable_classes`). Aquí se serializa, como en producción,
 * y las peticiones pasan por JwtMiddleware con un token firmado.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'cache.default' => 'array',
        'cache.stores.array.serialize' => true,
        'auth.jwks_url' => 'https://keycloak.test/certs',
        'auth.jwt_issuer' => 'https://keycloak.test/realms/maya',
        'auth.jwt_audience' => 'maya-dashboard',
        'broadcasting.default' => 'null',
        // El perfil de empleado se guarda cifrado.
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
    ]);
    Cache::purge('array');

    $this->user = User::factory()->create(['is_active' => true]);

    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $privateKey);
    $rsa = openssl_pkey_get_details(openssl_pkey_get_private($privateKey))['rsa'];
    $base64Url = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

    Http::fake(['keycloak.test/certs' => Http::response(['keys' => [[
        'kid' => 'k1', 'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256',
        'n' => $base64Url($rsa['n']), 'e' => $base64Url($rsa['e']),
    ]]])]);

    $jwt = Configuration::forAsymmetricSigner(new Sha256, InMemory::plainText($privateKey), InMemory::plainText($privateKey));
    $token = $jwt->builder()
        ->issuedBy('https://keycloak.test/realms/maya')
        ->permittedFor('maya-dashboard')
        ->relatedTo($this->user->id)
        ->issuedAt(new DateTimeImmutable('-1 minute'))
        ->expiresAt(new DateTimeImmutable('+1 hour'))
        ->withHeader('kid', 'k1')
        ->withClaim('typ', 'Bearer')
        ->withClaim('email', 'cache@maya.test')
        ->withClaim('realm_access', ['roles' => ['user']])
        ->getToken($jwt->signer(), $jwt->signingKey());

    $this->withToken($token->toString());
});

/**
 * Claves guardadas en la caché, tras comprobar que ningún valor ha perdido su clase al leerlo.
 *
 * @return list<string>
 */
function cachedKeysWithoutLostClasses(): array
{
    $entries = Cache::store('array')->getStore()->all();

    foreach ($entries as $key => $entry) {
        $values = [$entry['value']];
        array_walk_recursive($values, function (mixed $value) use ($key): void {
            expect($value)->not->toBeInstanceOf(__PHP_Incomplete_Class::class, "La clave {$key} guarda un objeto");
        });
    }

    return array_keys($entries);
}

it('sirve los idiomas desde la caché en la segunda petición', function () {
    $first = $this->getJson('/api/v1/languages')->assertOk()->json();

    expect($first['data'])->not->toBeEmpty();
    expect(implode(' ', cachedKeysWithoutLostClasses()))->toContain('languages:active');

    DB::table('languages')->delete();

    $this->getJson('/api/v1/languages')->assertOk()->assertExactJson($first);
});

it('sirve el perfil y los permisos desde la caché en la segunda petición', function () {
    $userId = $this->user->id;
    DB::table('user_resolved_permissions')->insert([
        ['user_id' => $userId, 'permission_slug' => 'profile.update'],
    ]);
    DB::table('teams')->insert(['id' => 'T1', 'name' => 'Equipo', 'is_department' => false]);
    DB::table('team_members')->insert(['id' => 'tm-1', 'team_id' => 'T1', 'user_id' => $userId]);

    $this->patchJson('/api/v1/me/employee', ['personal_email' => 'casa@maya.test'])->assertOk();
    $first = $this->getJson('/api/v1/me')->assertOk()->json();

    expect($first['data']['permissions'])->toBe(['profile.update'])
        ->and($first['data']['team_ids'])->toBe(['T1'])
        ->and($first['data']['employee']['personal_email'])->toBe('casa@maya.test');

    $keys = implode("\n", cachedKeysWithoutLostClasses());
    expect($keys)
        ->toContain('jwks_keys')
        ->toContain("jwt_user:{$userId}:")
        ->toContain("perm:{$userId}:profile.update")
        ->toContain("me_perms:{$userId}")
        ->toContain("me_employee:v2:{$userId}");

    DB::table('user_resolved_permissions')->delete();
    DB::table('team_members')->delete();

    $this->getJson('/api/v1/me')->assertOk()->assertExactJson($first);
    $this->patchJson('/api/v1/me/employee', ['personal_email' => 'casa@maya.test'])->assertOk();
    Http::assertSentCount(1);
});

it('sirve el contexto académico desde la caché en la segunda petición', function () {
    $userId = $this->user->id;
    DB::table('studies')->insert(['id' => 'S1', 'code' => 'DAW', 'name' => 'Desarrollo web', 'study_type_id' => 'ST1']);
    DB::table('user_studies')->insert(['id' => 'us-1', 'user_id' => $userId, 'study_id' => 'S1']);

    $first = $this->getJson('/api/v1/me/academic-context')->assertOk()->json();

    expect(json_encode($first))->toContain('Desarrollo web');
    expect(cachedKeysWithoutLostClasses())->toContain("me_academic_detailed:{$userId}");

    $this->getJson('/api/v1/me/academic-context')->assertOk()->assertExactJson($first);
});

it('conserva en la caché los tipos desactivados y los destinatarios al ingerir', function () {
    $userId = $this->user->id;
    NotificationDefinition::factory()->create(['key' => 'cache.on']);
    NotificationDefinition::factory()->disabled()->create(['key' => 'cache.off']);

    $ingest = fn (string $type): bool => app(NotificationIngestionServiceInterface::class)->ingest([
        'app' => 'maya-dms',
        'type' => $type,
        'recipient_keycloak_id' => $userId,
        'title' => 'T',
        'body' => 'B',
        'channels' => ['app'],
    ], (string) Str::uuid());

    foreach (range(1, 2) as $ignored) {
        expect($ingest('cache.on'))->toBeTrue()
            ->and($ingest('cache.off'))->toBeTrue();
    }

    expect(cachedKeysWithoutLostClasses())
        ->toContain(NotificationDefinition::ENABLED_KEYS_CACHE)
        ->toContain("notification_user_exists:{$userId}");
    $this->assertDatabaseCount('notifications', 2);
});
