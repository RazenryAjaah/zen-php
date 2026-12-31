<?php

use App\Core\App;
use App\Core\Cookie;
use App\Core\FormRequest;
use App\Core\Http;
use App\Core\HttpResponse;
use App\Core\Job;
use App\Core\Queue;
use App\Core\Request;
use App\Core\Route;
use App\Core\TokenAuth;
use App\Core\Validator;
use App\Core\Model;
use Database\Blueprint;
use Database\Database;
use Database\Schema;

class StarterTestItem extends Model
{
    protected $table = 'test_items';
    protected $fillable = ['name', 'price', 'description'];
    protected $casts = ['price' => 'integer'];
}

function createStarterTestItemsTable(): void
{
    Schema::create('test_items', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->integer('price');
        $t->string('description')->nullable();
    });
}

// --- Fixture FormRequest, Onion Middleware & Failing Job ---
class StoreDemoProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'     => 'required|string|min:3|max:50',
            'price'    => 'required|integer|between:100,1000000',
            'email'    => 'nullable|email',
            'role'     => 'sometimes|in:admin,editor,user',
            'password' => 'sometimes|min:6|confirmed',
        ];
    }
}

class ZenTimingOnionMiddleware
{
    public static array $trace = [];

    public function handle(Request $request, callable $next): mixed
    {
        self::$trace[] = 'before';
        $response = $next($request);
        self::$trace[] = 'after';
        if (is_string($response)) {
            return $response . '|wrapped';
        }
        return $response;
    }
}

class ZenFlakyTestJob extends Job
{
    public static int $runs = 0;

    public function handle(): void
    {
        self::$runs++;
        throw new \RuntimeException('Simulated failure #' . self::$runs);
    }
}

test('Validator supports 25+ rules, nested wildcards, unique ignoreId, exists, and custom messages', function () {
    $this->refreshDatabase();
    createStarterTestItemsTable();
    $p = StarterTestItem::create(['name' => 'UniqueBoard', 'price' => 10000]);

    $v = Validator::make([
        'email'                 => 'sima@zen.dev',
        'url'                   => 'https://zenphp.dev',
        'uuid'                  => '550e8400-e29b-41d4-a716-446655440000',
        'age'                   => 25,
        'role'                  => 'admin',
        'password'              => 'secret123',
        'password_confirmation' => 'secret123',
        'nickname'              => null,
        'product_name'          => 'UniqueBoard',
        'product_id'            => $p->id,
        'items'                 => [['price' => 500], ['price' => 1200]],
    ], [
        'email'        => 'required|email',
        'url'          => 'required|url',
        'uuid'         => 'required|uuid',
        'age'          => 'required|integer|between:18,99',
        'role'         => 'required|in:admin,user',
        'password'     => 'required|min:6|confirmed',
        'nickname'     => 'nullable|string|min:3',
        'product_name' => "required|unique:test_items,name,{$p->id}",
        'product_id'   => 'required|exists:test_items,id',
        'items.*.price'=> 'required|integer|min:100',
    ]);

    expect($v->passes())->toBeTrue();
    expect($v->validated()['email'])->toBe('sima@zen.dev');

    // Failing validation with custom message
    $bad = Validator::make(['role' => 'hacker', 'items' => [['price' => 5]]], [
        'role'          => 'in:admin,user',
        'items.*.price' => 'integer|min:100',
    ], ['role.in' => 'Role tidak valid!']);

    expect($bad->fails())->toBeTrue();
    expect($bad->errors()['role'][0])->toBe('Role tidak valid!');
    expect($bad->errors())->toHaveKey('items.0.price');
});

test('FormRequest auto-validates in Route and returns HTTP 422 JSON via TestResponse DX', function () {
    $this->refreshDatabase();
    createStarterTestItemsTable();

    Route::post('/api/v1/demo-products', function (StoreDemoProductRequest $req) {
        $p = StarterTestItem::create($req->validated());
        return jsonResponse(['status' => true, 'data' => $p->toArray()], 201);
    });

    // Invalid payload -> automatic HTTP 422 ValidationException!
    $this->postJson('/api/v1/demo-products', ['name' => 'ab', 'price' => 10])
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('error_code', 'VALIDATION_ERROR');

    // Valid payload -> HTTP 201 + DB assertion!
    $this->postJson('/api/v1/demo-products', ['name' => 'Zen Keycap', 'price' => 50000])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Zen Keycap');

    $this->assertDatabaseHas('test_items', ['name' => 'Zen Keycap', 'price' => 50000]);
});

test('Implicit Route Model Binding auto-resolves Model and throws 404 when missing', function () {
    $this->refreshDatabase();
    createStarterTestItemsTable();
    $p = StarterTestItem::create(['name' => 'Bound Mouse', 'price' => 75000]);

    Route::get('/api/v1/bound/{item}', fn(StarterTestItem $item) => jsonResponse(['name' => $item->name]));

    $this->getJson("/api/v1/bound/{$p->id}")
        ->assertOk()
        ->assertJson(['name' => 'Bound Mouse']);

    $this->getJson('/api/v1/bound/999999')
        ->assertNotFound();
});

test('Onion Middleware wraps request & response (before and after controller)', function () {
    ZenTimingOnionMiddleware::$trace = [];
    Route::get('/onion', function () {
        ZenTimingOnionMiddleware::$trace[] = 'controller';
        return 'hello';
    })->middleware(ZenTimingOnionMiddleware::class);

    $res = $this->get('/onion');
    expect($res->content())->toBe('hello|wrapped');
    expect(ZenTimingOnionMiddleware::$trace)->toBe(['before', 'controller', 'after']);
});

test('Blade layout inheritance (@extends, @section, @yield, @push, @stack) works seamlessly', function () {
    $baseDir = dirname(__DIR__, 2) . '/app/views';
    $layoutFile = $baseDir . '/_test_layout.zen.php';
    $childFile = $baseDir . '/_test_child.zen.php';

    file_put_contents($layoutFile, "<!doctype html><title>@yield('title', 'Default')</title><main>@yield('content')</main>@stack('scripts')");
    file_put_contents($childFile, "@extends('_test_layout')@section('title', 'Halo Layout')@section('content')<h1>{{ \$msg }}</h1>@endsection@push('scripts')<script>console.log(1)</script>@endpush");

    try {
        ob_start();
        App::View('_test_child', ['msg' => 'Berhasil!']);
        $html = (string) ob_get_clean();

        expect($html)->toContain('<title>Halo Layout</title>');
        expect($html)->toContain('<main><h1>Berhasil!</h1></main>');
        expect($html)->toContain('<script>console.log(1)</script>');
    } finally {
        @unlink($layoutFile);
        @unlink($childFile);
    }
});

test('Advanced Query Builder & ORM (nested where, groupBy/having, aggregates, insertBatch, firstOrCreate, updateOrCreate, observers, multi-conn)', function () {
    $this->refreshDatabase();
    createStarterTestItemsTable();

    // Bulk insertBatch
    (new Database())->table('test_items')->insertBatch([
        ['name' => 'Mouse A', 'price' => 100, 'description' => 'cat1'],
        ['name' => 'Mouse B', 'price' => 200, 'description' => 'cat1'],
        ['name' => 'Keyboard C', 'price' => 500, 'description' => 'cat2'],
    ]);

    // Aggregates
    expect((new StarterTestItem())->sum('price'))->toBe(800);
    expect((new StarterTestItem())->min('price'))->toBe(100);
    expect((new StarterTestItem())->max('price'))->toBe(500);
    expect(round((new StarterTestItem())->avg('price'), 1))->toBe(266.7);

    // GroupBy + Having
    $grouped = (new Database())->table('test_items')
        ->select('description, SUM(price) as total')
        ->groupBy('description')
        ->having('SUM(price)', '>=', 300)
        ->get();
    expect($grouped)->toHaveCount(2);

    // Nested grouped WHERE closure
    $nested = StarterTestItem::where('description', '=', 'cat1')
        ->where(fn($q) => $q->where('price', '=', 100)->orWhere('price', '=', 999))
        ->get();
    expect($nested->count())->toBe(1);
    expect($nested->first()->name)->toBe('Mouse A');

    // firstOrCreate & updateOrCreate
    $p1 = StarterTestItem::firstOrCreate(['name' => 'Mouse A'], ['price' => 9999]);
    expect($p1->price)->toBe(100); // Existing untouched

    $p2 = StarterTestItem::updateOrCreate(['name' => 'Mouse A'], ['price' => 150]);
    expect($p2->price)->toBe(150);

    // Model Lifecycle Hooks
    $events = [];
    StarterTestItem::creating(function ($m) use (&$events) { $events[] = 'creating:' . $m->name; });
    StarterTestItem::created(function ($m) use (&$events) { $events[] = 'created:' . $m->name; });
    StarterTestItem::create(['name' => 'Observed Item', 'price' => 300]);
    expect($events)->toBe(['creating:Observed Item', 'created:Observed Item']);
    StarterTestItem::clearObservers();

    // Multi-connection DB
    Database::addConnection('secondary', ['driver' => 'sqlite', 'database' => ':memory:']);
    $sec = Database::connection('secondary');
    $sec->query('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)')->execute();
    $sec->table('notes')->insert(['body' => 'isolated db']);
    expect($sec->table('notes')->count())->toBe(1);
});

test('Http retry() recovers on 503 and Http::pool() runs concurrent requests', function () {
    $calls = 0;
    Http::fake([
        '*/flaky' => function () use (&$calls) {
            $calls++;
            return $calls < 3 ? new HttpResponse(503, '{"err":"busy"}') : new HttpResponse(200, '{"ok":true}');
        },
        '*/svc-a' => ['service' => 'A'],
        '*/svc-b' => ['service' => 'B'],
    ]);

    $res = Http::retry(3, 1)->get('https://api.internal/flaky');
    expect($res->ok())->toBeTrue();
    expect($calls)->toBe(3);

    $pool = Http::pool([
        'a' => ['method' => 'GET', 'url' => 'https://api.internal/svc-a'],
        'b' => ['method' => 'GET', 'url' => 'https://api.internal/svc-b'],
    ]);
    expect($pool['a']->json('service'))->toBe('A');
    expect($pool['b']->json('service'))->toBe('B');
});

test('TokenAuth refresh token rotation, revocation blacklist, and encrypted Cookie work securely', function () {
    $pair = TokenAuth::generateTokenPair(55, ['role' => 'admin']);
    expect(TokenAuth::verifyToken($pair['access_token'])['sub'])->toBe(55);

    // Refresh rotates tokens & revokes old refresh token
    $nextPair = TokenAuth::refreshToken($pair['refresh_token']);
    expect($nextPair)->toBeArray();
    expect(TokenAuth::refreshToken($pair['refresh_token']))->toBeFalse();

    // Direct access token revocation
    TokenAuth::revokeToken($nextPair['access_token']);
    expect(TokenAuth::verifyToken($nextPair['access_token']))->toBeFalse();

    // Encrypted cookie
    Cookie::set('pref', 'dark-mode', 60, true);
    expect($_COOKIE['pref'])->not()->toBe('dark-mode'); // Actually AES-256-GCM encrypted
    expect(cookie('pref'))->toBe('dark-mode');
    Cookie::forget('pref');
    expect(cookie('pref'))->toBeNull();
});

test('Queue supports named queues, delayed jobs, retries with backoff, and failed_jobs retry', function () {
    $qName = 'test_q_' . bin2hex(random_bytes(3));
    Queue::clear($qName);
    ZenFlakyTestJob::$runs = 0;

    try {
        // Delayed job not popped before available_at
        Queue::push(new ZenFlakyTestJob(), $qName, delaySeconds: 60, maxTries: 2, backoffSeconds: 10);
        expect(Queue::popAndWork($qName, time()))->toBeNull();

        // Advance virtual clock -> attempt 1 fails & re-queues ('retrying')
        $t1 = time() + 61;
        $r1 = Queue::popAndWork($qName, $t1);
        expect($r1['status'])->toBe('retrying');
        expect($r1['attempts'])->toBe(1);

        // Advance virtual clock past backoff -> attempt 2 fails & moves to failed_jobs
        $t2 = $t1 + 15;
        $r2 = Queue::popAndWork($qName, $t2);
        expect($r2['status'])->toBe('failed');
        expect(Queue::getFailedJobs())->toHaveCount(1);

        // Retry failed jobs moves it back to pending queue
        expect(Queue::retryFailed())->toBe(1);
        expect(Queue::getFailedJobs())->toHaveCount(0);
        expect(Queue::getPendingJobs($qName))->toHaveCount(1);
    } finally {
        Queue::clear($qName);
    }
});
