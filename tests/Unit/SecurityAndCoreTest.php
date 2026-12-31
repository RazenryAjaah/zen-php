<?php

use App\Controllers\PulseController;
use App\Core\AiContextGenerator;
use App\Core\ApiResource;
use App\Core\App;
use App\Core\Auth;
use App\Core\Cache;
use App\Core\Config;
use App\Core\Crypt;
use App\Core\DotEnv;
use App\Core\Exceptions\AuthorizationException;
use App\Core\Exceptions\HttpException;
use App\Core\Gate;
use App\Core\Http;
use App\Core\Log;
use App\Core\Model;
use App\Core\OpenApiGenerator;
use App\Core\Request;
use App\Core\Response;
use App\Core\Route;
use App\Core\Scheduler;
use App\Core\Storage;
use App\Core\Str;
use App\Core\TokenAuth;
use App\Core\UploadedFile;
use App\Core\ZenPulseComponent;
use App\Middleware\CorsMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Middleware\RequestIdMiddleware;
use App\Models\User;
use App\Repositories\UserRepository;
use Database\Database;
use Database\MigrationRunner;
use Database\Schema;

class StarterUserResource extends ApiResource
{
    public function toArray(): array
    {
        return [
            'id'    => $this->resource->id ?? null,
            'name'  => $this->resource->name ?? null,
            'email' => $this->resource->email ?? null,
        ];
    }
}

test('ORM migrations, CRUD, scoped update/delete, mass assignment, and query chaining work safely', function () {
    $runner = new MigrationRunner();
    $ran = $runner->run();

    expect($ran)->toContain('1_users_table');
    expect(Schema::hasTable('users'))->toBeTrue();
    expect(Schema::hasColumn('users', 'email'))->toBeTrue();

    $repo = new UserRepository();
    $u1 = $repo->create(['name' => 'Alpha User', 'email' => 'alpha@zen.io', 'password' => 'hash1', 'injected_col' => 'evil']);
    $u2 = $repo->create(['name' => 'Beta User', 'email' => 'beta@zen.io', 'password' => 'hash2']);

    expect($u1->name)->toBe('Alpha User');

    // Scoped update MUST NOT overwrite u2
    $repo->update($u1->id, ['name' => 'Alpha Pro']);
    expect($repo->find($u1->id)->name)->toBe('Alpha Pro');
    expect($repo->find($u2->id)->name)->toBe('Beta User');

    // Scoped delete MUST NOT wipe u2
    $repo->delete($u1->id);
    expect($repo->find($u1->id))->toBeNull();
    expect($repo->find($u2->id))->not()->toBeNull();

    // Chained where keeps BOTH clauses
    $repo->create(['name' => 'Gamma User', 'email' => 'gamma@zen.io', 'password' => 'hash2']);
    $matched = User::where('password', '=', 'hash2')->where('name', '=', 'Beta User')->get();
    expect($matched->count())->toBe(1);
    expect($matched->first()->email)->toBe('beta@zen.io');

    // Unscoped Database::delete() MUST throw LogicException
    expect(fn() => (new Database())->table('users')->delete())->toThrow(\LogicException::class);

    // SQLi identifier rejection
    expect(fn() => (new Database())->table('users')->where('id=1; DROP TABLE users;--', 1)->get())
        ->toThrow(\InvalidArgumentException::class);

    // Query log records executed SQL
    Database::enableQueryLog();
    User::all();
    expect(count(Database::getQueryLog()))->toBeGreaterThan(0);
    Database::disableQueryLog();

    // Paginator works seamlessly with ApiResource::paginated()
    $paginator = (new User())->paginate(1, 'page', 1);
    $paginated = StarterUserResource::paginated($paginator);
    expect($paginated['data'])->toHaveCount(1);
    expect($paginated['meta']['total'])->toBe(2);
    expect($paginated['meta']['last_page'])->toBe(2);
});

test('User model hides password hash on serialization', function () {
    $user = new User(['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com', 'password' => 'secret_hash']);
    $arr = $user->toArray();
    expect($arr)->toHaveKey('name', 'Alice');
    expect($arr)->not()->toHaveKey('password');
});

test('response(), jsonResponse(), and fluent str() helpers work without crashing', function () {
    $json = jsonResponse(['ok' => true, 'msg' => 'hello'], 201);
    expect(json_decode($json, true))->toBe(['ok' => true, 'msg' => 'hello']);

    $resp = response()->status(202)->header('X-Test', '1');
    expect($resp)->toBeInstanceOf(Response::class);
    expect($resp->getStatusCode())->toBe(202);

    expect((string) str('  Zen PHP v10!  ')->trim()->slug())->toBe('zen-php-v10');
});

test('Crypt AES-256-GCM encrypts, decrypts, detects tampering, and refuses empty APP_KEY', function () {
    $cipher = Crypt::encrypt('sensitive-payload');
    expect(Crypt::decrypt($cipher))->toBe('sensitive-payload');

    // Tamper with ciphertext
    $tampered = substr($cipher, 0, -4) . 'AAAA';
    expect(fn() => Crypt::decrypt($tampered))->toThrow(\Exception::class);

    // Empty APP_KEY must fail loudly
    $prev = getenv('APP_KEY');
    putenv('APP_KEY=');
    $_ENV['APP_KEY'] = '';
    $_SERVER['APP_KEY'] = '';
    expect(fn() => Crypt::encrypt('test'))->toThrow(\RuntimeException::class);
    putenv('APP_KEY=' . $prev);
    $_ENV['APP_KEY'] = $prev;
    $_SERVER['APP_KEY'] = $prev;
});

test('TokenAuth and Auth multi-guard isolation work without mutating default guard', function () {
    $token = TokenAuth::generateToken(42, null, 3600, ['role' => 'admin']);
    $payload = TokenAuth::verifyToken($token);
    expect($payload)->toBeArray();
    expect($payload['sub'])->toBe(42);
    expect($payload['role'])->toBe('admin');

    // Simulate incoming Bearer header
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    $apiUser = auth('api')->user();
    expect($apiUser)->not()->toBeNull();
    expect($apiUser->id)->toBe(42);

    // Default web guard must NOT have been mutated to 'api'
    expect(auth()->guardName())->toBe('web');
    unset($_SERVER['HTTP_AUTHORIZATION']);
});

test('Gate supports Laravel-style gate()->denies(ability, model) and throws HTTP 403 AuthorizationException', function () {
    Gate::define('edit-product', fn($user, $product) => ($user->id ?? null) === ($product->owner_id ?? -1));

    $user = (object)['id' => 7];
    $ownProduct = (object)['owner_id' => 7];
    $otherProduct = (object)['owner_id' => 99];

    Auth::setUser($user, 'web');
    expect(gate()->allows('edit-product', $ownProduct))->toBeTrue();
    expect(gate()->denies('edit-product', $otherProduct))->toBeTrue();

    expect(fn() => authorize('edit-product', $otherProduct))
        ->toThrow(AuthorizationException::class);
});

test('Http fluent client preserves token, headers, timeout, and X-Request-ID across chains', function () {
    Http::fake(['*' => ['ok' => true]]);
    RequestIdMiddleware::setId('req-trace-12345678');

    $res = Http::withToken('my-jwt-token')
        ->withHeaders(['X-Custom' => 'zen'])
        ->timeout(15)
        ->get('https://service-b.internal/orders', ['limit' => 5]);

    expect($res->ok())->toBeTrue();
    $recorded = Http::getRecordedRequests();
    expect($recorded)->toHaveCount(1);
    expect($recorded[0]['headers']['Authorization'])->toBe('Bearer my-jwt-token');
    expect($recorded[0]['headers']['X-Custom'])->toBe('zen');
    expect($recorded[0]['headers']['X-Request-ID'])->toBe('req-trace-12345678');
    expect($recorded[0]['timeout'])->toBe(15);
    expect($recorded[0]['url'])->toBe('https://service-b.internal/orders?limit=5');
});

test('Zen Pulse signs state with HMAC and verifies constant-time signatures', function () {
    $state = ['count' => 10, 'name' => 'Zen Developer'];
    $checksum = ZenPulseComponent::signState('Sample', 'zen-pulse-abc123', $state);
    expect(ZenPulseComponent::verifyStateSignature('Sample', 'zen-pulse-abc123', $state, $checksum))->toBeTrue();
    expect(ZenPulseComponent::verifyStateSignature('Sample', 'zen-pulse-abc123', ['count' => 999, 'name' => 'Hacker'], $checksum))->toBeFalse();
    expect(ZenPulseComponent::verifyStateSignature('Sample', 'zen-pulse-abc123', $state, ''))->toBeFalse();
});

test('Storage blocks path traversal and UploadedFile blocks PHP script uploads', function () {
    expect(fn() => Storage::disk('public')->get('../../.env'))
        ->toThrow(\InvalidArgumentException::class);
    expect(fn() => Storage::disk('public')->put('../evil.php', '<?php phpinfo();'))
        ->toThrow(\InvalidArgumentException::class);

    $tmp = tempnam(sys_get_temp_dir(), 'zen_test_');
    file_put_contents($tmp, '<?php echo "pwned";');

    $phpUpload = new UploadedFile([
        'name'     => 'shell.php',
        'type'     => 'application/x-php',
        'tmp_name' => $tmp,
        'error'    => UPLOAD_ERR_OK,
        'size'     => 20,
    ], true);

    expect($phpUpload->isSafeExtension())->toBeFalse();
    expect(fn() => $phpUpload->storePublicly())->toThrow(\InvalidArgumentException::class);

    @unlink($tmp);
});

test('Route executes non-static middleware on PHP 8+ and handles CORS OPTIONS preflight', function () {
    $ran = false;
    Route::use(RequestIdMiddleware::class);
    Route::group(['prefix' => '/api/v1', 'middleware' => [CorsMiddleware::class, RateLimitMiddleware::class]], function () use (&$ran) {
        Route::get('/demo', function (Request $req) use (&$ran) {
            $ran = true;
            return jsonResponse(['rid' => $req->requestId()]);
        })->name('api.demo');
    });

    // Normal GET executes both global & group non-static middlewares cleanly
    $req = new Request([], [], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/v1/demo', 'REMOTE_ADDR' => '10.0.0.5']);
    $res = Route::resolve($req);
    expect($ran)->toBeTrue();
    expect(json_decode($res, true)['rid'])->not()->toBeEmpty();

    // OPTIONS preflight succeeds instead of returning 404
    $optReq = new Request([], [], [], ['REQUEST_METHOD' => 'OPTIONS', 'REQUEST_URI' => '/api/v1/demo']);
    $optRes = Route::resolve($optReq);
    expect($optRes)->toBe('');
});

test('Scheduler evaluates cron expressions accurately', function () {
    $ranEveryMin = 0;
    $ranDaily = 0;

    Scheduler::call(function () use (&$ranEveryMin) { $ranEveryMin++; })->everyMinute();
    Scheduler::call(function () use (&$ranDaily) { $ranDaily++; })->daily();

    // At 14:30, only everyMinute should run (daily runs at 00:00)
    $count = Scheduler::runDueTasks(new \DateTimeImmutable('2026-05-01 14:30:00'));
    expect($count)->toBe(1);
    expect($ranEveryMin)->toBe(1);
    expect($ranDaily)->toBe(0);

    // At 00:00, both should run
    $countMidnight = Scheduler::runDueTasks(new \DateTimeImmutable('2026-05-01 00:00:00'));
    expect($countMidnight)->toBe(2);
    expect($ranDaily)->toBe(1);
});

test('AI-Agent tools (AiContextGenerator, doctor, OpenApiGenerator) produce structured output', function () {
    Route::get('/api/v1/orders/{id}', fn($id) => jsonResponse(['id' => $id]))->name('api.orders.show');
    Route::get('/health', fn() => jsonResponse(['status' => 'ok']))->name('health');

    $spec = OpenApiGenerator::generate();
    expect($spec['openapi'])->toBe('3.0.3');
    expect($spec['paths'])->toHaveKey('/api/v1/orders/{id}');
    expect($spec['paths'])->toHaveKey('/health');

    $ctx = AiContextGenerator::inspect();
    expect($ctx['framework']['version'])->toBe('11.0.0');
    expect($ctx['framework']['db_driver'])->toBe('sqlite');
    expect($ctx['routes'])->not()->toBeEmpty();

    $doctor = AiContextGenerator::doctor();
    expect($doctor['healthy'])->toBeTrue();
});
