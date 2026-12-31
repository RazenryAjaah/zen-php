<?php

use App\Core\ApiQuery;
use App\Core\Config;
use App\Core\Http;
use App\Core\OpenApiGenerator;
use App\Core\Request;
use App\Core\Response;
use App\Core\Route;
use App\Core\TokenAuth;
use App\Core\Webhook;
use App\Models\User;

function loadZenStarterApiRoutes(): void
{
    require dirname(__DIR__, 2) . '/routes/api.php';
}

test('Standardized API response envelope, ForceJson, X-API-Version, 404 and 405 errors work consistently', function () {
    loadZenStarterApiRoutes();

    $this->get('/api/v1/ping')
        ->assertOk()
        ->assertHeader('X-API-Version', 'v1')
        ->assertHeader('Content-Type', 'application/json; charset=utf-8')
        ->assertHeader('X-Response-Time')
        ->assertJsonStructure([
            'success',
            'status_code',
            'message',
            'data' => ['service', 'version', 'status'],
            'meta' => ['timestamp'],
        ])
        ->assertJsonPath('success', true)
        ->assertJsonPath('status_code', 200)
        ->assertJsonPath('data.status', 'online');

    $this->get('/api/v1/does-not-exist')
        ->assertNotFound()
        ->assertJsonPath('success', false)
        ->assertJsonPath('error_code', 'ENDPOINT_NOT_FOUND');

    $this->deleteJson('/api/v1/ping')
        ->assertStatus(405)
        ->assertHeader('Allow', 'GET')
        ->assertJsonPath('error_code', 'METHOD_NOT_ALLOWED');
});

test('Stateless JWT Auth API supports register, login, me, refresh rotation, and logout revocation', function () {
    $this->refreshDatabase();
    loadZenStarterApiRoutes();

    $reg = $this->postJson('/api/v1/auth/register', [
        'name'     => 'Zen User',
        'email'    => 'user@zenphp.dev',
        'password' => 'StrongPass123!',
    ])->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.user.email', 'user@zenphp.dev');

    expect($reg->json('data.user'))->not->toHaveKey('password');
    $accessToken = $reg->json('data.tokens.access_token');
    $refreshToken = $reg->json('data.tokens.refresh_token');

    $this->getJson('/api/v1/auth/me')
        ->assertUnauthorized()
        ->assertJsonPath('error_code', 'UNAUTHORIZED');

    $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$accessToken}"])
        ->assertOk()
        ->assertJsonPath('data.user.email', 'user@zenphp.dev');

    $this->postJson('/api/v1/auth/login', [
        'email'    => 'user@zenphp.dev',
        'password' => 'WrongPassword!',
    ])->assertUnauthorized()
        ->assertJsonPath('error_code', 'INVALID_CREDENTIALS');

    $refreshed = $this->postJson('/api/v1/auth/refresh', [
        'refresh_token' => $refreshToken,
    ])->assertOk();

    $newAccess = $refreshed->json('data.tokens.access_token');
    expect($newAccess)->toBeString()->not->toBe($accessToken);

    $this->postJson('/api/v1/auth/refresh', [
        'refresh_token' => $refreshToken,
    ])->assertUnauthorized()
        ->assertJsonPath('error_code', 'INVALID_REFRESH_TOKEN');

    $this->postJson('/api/v1/auth/logout', [], ['Authorization' => "Bearer {$newAccess}"])
        ->assertOk();

    \App\Core\Auth::reset();
    $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$newAccess}"])
        ->assertUnauthorized();
});

test('RBAC role/ability middleware, ApiKey auth, and per-route throttle work accurately', function () {
    Route::apiVersion('v1', function () {
        Route::get('/admin-only', fn() => Response::apiSuccess(['secret' => true]))
            ->middleware(['auth', 'role:admin']);
        Route::post('/orders-write', fn() => Response::apiSuccess(['created' => true], 'OK', 201))
            ->middleware(['auth', 'ability:orders:write']);
        Route::get('/internal/sync', fn(Request $r) => Response::apiSuccess(['client' => $r->getAttribute('api_key_client')]))
            ->middleware('apikey');
        Route::get('/limited', fn() => Response::apiSuccess(['ok' => true]))
            ->middleware('throttle:2,1');
    });

    $userToken = TokenAuth::generateToken(10, null, 3600, ['role' => 'user', 'abilities' => ['orders:read']]);
    $adminToken = TokenAuth::generateToken(1, null, 3600, ['role' => 'admin', 'abilities' => ['orders:write']]);

    $this->getJson('/api/v1/admin-only', ['Authorization' => "Bearer {$userToken}"])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'INSUFFICIENT_ROLE');

    \App\Core\Auth::reset();
    $this->getJson('/api/v1/admin-only', ['Authorization' => "Bearer {$adminToken}"])
        ->assertOk();

    \App\Core\Auth::reset();
    $this->postJson('/api/v1/orders-write', [], ['Authorization' => "Bearer {$userToken}"])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'INSUFFICIENT_ABILITY');

    \App\Core\Auth::reset();
    $this->postJson('/api/v1/orders-write', [], ['Authorization' => "Bearer {$adminToken}"])
        ->assertCreated();

    $rawKey = 'zen_service_secret_key_999';
    Config::set('api.keys', ['billing-svc:sha256:' . hash('sha256', $rawKey)]);

    $this->getJson('/api/v1/internal/sync')->assertUnauthorized();
    $this->getJson('/api/v1/internal/sync', ['X-API-Key' => $rawKey])
        ->assertOk()
        ->assertJsonPath('data.client', 'billing-svc');

    \App\Core\Auth::reset();
    $this->getJson('/api/v1/limited')->assertOk()->assertHeader('X-RateLimit-Remaining', '1');
    $this->getJson('/api/v1/limited')->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
    $this->getJson('/api/v1/limited')->assertTooManyRequests()->assertJsonPath('error_code', 'RATE_LIMITED');
});

test('ApiQuery, IdempotencyMiddleware, and ETagMiddleware work cleanly on REST endpoints', function () {
    $this->refreshDatabase();

    User::create(['name' => 'Alice Zen', 'email' => 'alice@zen.dev', 'password' => 'hash1']);
    User::create(['name' => 'Bob Zen', 'email' => 'bob@zen.dev', 'password' => 'hash2']);
    User::create(['name' => 'Charlie Dev', 'email' => 'charlie@other.dev', 'password' => 'hash3']);

    Route::apiVersion('v1', function () {
        Route::get('/users', function (Request $req) {
            $paginated = ApiQuery::for(User::class, $req)
                ->allowedFilters(['id', 'name', 'email'])
                ->allowedSorts(['id', 'name'])
                ->searchable(['name', 'email'])
                ->allowedFields(['id', 'name', 'email'])
                ->defaultSort('id')
                ->autoPaginate();
            return Response::apiSuccess($paginated['data'], 'OK', 200, isset($paginated['pagination']) ? ['pagination' => $paginated['pagination']] : ['cursor' => $paginated['meta']]);
        })->middleware('etag');

        Route::post('/users', function (Request $req) {
            $u = User::create([
                'name'     => (string) $req->input('name'),
                'email'    => (string) $req->input('email'),
                'password' => 'hash_new',
            ]);
            return Response::apiSuccess($u->toArray(), 'Created', 201);
        })->middleware('idempotent');
    });

    // Search + sort + sparse fields + ETag
    $res = $this->getJson('/api/v1/users?search=Zen&sort=-name&fields=id,name&per_page=1&page=1')
        ->assertOk()
        ->assertHeader('ETag')
        ->assertJsonPath('meta.pagination.total', 2)
        ->assertJsonPath('data.0.name', 'Bob Zen');

    $etag = (string) $res->header('ETag');
    $this->getJson('/api/v1/users?search=Zen&sort=-name&fields=id,name&per_page=1&page=1', ['If-None-Match' => $etag])
        ->assertNotModified();

    // Cursor pagination
    $c1 = $this->getJson('/api/v1/users?pagination=cursor&per_page=2')->assertOk()->assertJsonPath('meta.cursor.has_more', true);
    $next = (string) $c1->json('meta.cursor.next_cursor');
    $c2 = $this->getJson('/api/v1/users?pagination=cursor&per_page=2&cursor=' . urlencode($next))->assertOk()->assertJsonPath('meta.cursor.has_more', false);
    expect($c2->json('data'))->toHaveCount(1);

    // Idempotency
    $idemKey = 'idem-' . bin2hex(random_bytes(4));
    $payload = ['name' => 'Idem User', 'email' => 'idem@zen.dev'];
    $first = $this->postJson('/api/v1/users', $payload, ['Idempotency-Key' => $idemKey])->assertCreated();
    $replay = $this->postJson('/api/v1/users', $payload, ['Idempotency-Key' => $idemKey])
        ->assertCreated()
        ->assertHeader('X-Idempotent-Replayed', 'true');
    expect($replay->json('data.id'))->toBe($first->json('data.id'));

    $this->postJson('/api/v1/users', ['name' => 'Other', 'email' => 'other@zen.dev'], ['Idempotency-Key' => $idemKey])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');
});

test('Webhook signs, verifies, blocks replay attacks, and OpenApiGenerator exports Postman & TypeScript', function () {
    loadZenStarterApiRoutes();

    $secret = 'whsec_test_123';
    $raw = '{"event":"order.paid","id":42}';
    $now = 1700000500;
    $sig = Webhook::sign($raw, $secret, $now);

    expect(Webhook::verify($raw, $sig, $secret, 300, $now + 10))->toBeTrue();
    expect(Webhook::verify($raw . 'x', $sig, $secret, 300, $now + 10))->toBeFalse();
    expect(Webhook::verify($raw, $sig, $secret, 300, $now + 999))->toBeFalse();

    Http::fake(['https://hooks.partner.test/*' => ['status' => 200, 'body' => ['ok' => true]]]);
    expect(Webhook::send('https://hooks.partner.test/hook', 'order.paid', ['id' => 42], $secret)->ok())->toBeTrue();

    $spec = OpenApiGenerator::generate();
    expect($spec['components']['schemas'])->toHaveKey('RegisterRequest');
    expect($spec['paths']['/api/v1/auth/me']['get']['security'])->toBe([['BearerAuth' => []]]);

    $postman = OpenApiGenerator::exportPostman();
    expect($postman['info']['schema'])->toContain('v2.1.0');

    $ts = OpenApiGenerator::exportTypeScript();
    expect($ts)->toContain('export interface ApiResponse<T = unknown>');
    expect($ts)->toContain('export interface RegisterRequest');
});
