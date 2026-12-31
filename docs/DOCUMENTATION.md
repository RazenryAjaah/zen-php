# 📘 Dokumentasi Lengkap — Zen PHP Framework (v11.0.0)

Panduan menyeluruh dari **instalasi, routing, template engine + layouts, Zen Pulse React-like components & Inertia React, Enterprise REST API Backend, CRUD + relasi ORM, File Management, Security Playbook, IoC Auto-Wiring & Plugins, Production Compiler, hingga Deployment (Laragon, VPS, Docker, Kubernetes)**.

---

## Daftar Isi
1. [Instalasi & Quick Start](#1-instalasi--quick-start)
2. [Struktur Proyek (Monolith & Modular Microservices)](#2-struktur-proyek-monolith--modular-microservices)
3. [Routing, Request, Response & Middleware](#3-routing-request-response--middleware)
4. [Template Engine (`{{ }}`, `@if`, `@php`, `@extends`, `@section`)](#4-template-engine)
5. [Dynamic Frontend: Zen Pulse React-Like Components vs Inertia React](#5-dynamic-frontend-zen-pulse-react-like-components-vs-inertia-react)
6. [Enterprise REST API Backend (Response Standar, Auth JWT, ApiQuery, OpenAPI/Scalar, Idempotency, ETag & Webhook)](#6-enterprise-rest-api-backend)
7. [Database, Migrasi, ORM & Full CRUD End-to-End](#7-database-migrasi-orm--full-crud-end-to-end)
8. [File Management (Upload Semua Jenis, Sortir, Preview & Download)](#8-file-management)
9. [Security Playbook (Auth, JWT, Gate, CSRF, CORS, Crypt, Rate Limit)](#9-security-playbook)
10. [AI-Agent Tools, Compiler & Optimasi Produksi](#10-ai-agent-tools-compiler--optimasi-produksi)
11. [IoC Container (Auto-Wiring) & Sistem Plugin](#11-ioc-container-auto-wiring--sistem-plugin)
12. [Testing (Pest PHP) & Tinker REPL](#12-testing-pest-php--tinker-repl)
13. [Deployment Guide (Laragon, VPS Nginx, Docker & Kubernetes)](#13-deployment-guide)

---

## 1. Instalasi & Quick Start

### Prasyarat
- **Lokal**: PHP >= 8.0 (disarankan PHP 8.3/8.4, termasuk Laragon), Composer 2, Node.js 20+ (opsional jika menggunakan Tailwind/Vite).
- **Docker**: Docker Desktop / Docker Engine (tidak perlu install PHP/MySQL/Node di host).

### Cara 1 — Lokal (Laragon / Zero-Config SQLite)
```bash
cd C:\laragon\www\zen-fr
composer install
php zen init          # Wizard interaktif: pilih UI (pulse/inertia/hybrid/api), DB (sqlite/mysql/pgsql), APP_KEY & migrate
php zen dev           # Jalankan PHP (:8000) + Vite HMR (:5173)
# atau tanpa Vite (pakai CSS hasil build):
php zen serve
```

### Cara 2 — Docker (Langsung Jalan)
```bash
# Minimal (Nginx :8000 + PHP 8.3 FPM + SQLite)
docker compose up --build

# Tambahkan layanan opsional lewat profiles:
docker compose --profile frontend up          # + Vite HMR (:5173)
docker compose --profile mysql up             # + MySQL 8 (:3306)
docker compose --profile postgres up          # + PostgreSQL 16 (:5432)
docker compose --profile redis up             # + Redis 7 (:6379)
docker compose --profile mail up              # + Mailpit Inbox (:8025)
docker compose --profile full up --build      # Semua layanan sekaligus
```

### Diagnosa Awal
```bash
php zen doctor        # Cek PHP, ekstensi, .env, APP_KEY, DB, storage & Vite
php zen route:list    # Lihat seluruh rute yang terdaftar
```

---

## 2. Struktur Proyek (Monolith & Modular Microservices)

```text
zen-fr/
├── app/
│   ├── controllers/        # Controller Web, Api/, HealthController, PulseController, FileController
│   ├── core/               # Inti framework (Route, Model, ViewCompiler, FileManager, Compiler, UiSwitcher, dll.)
│   ├── helpers/            # Global helpers (view, pulse, react, file_upload, file_preview, e, flash, dll.)
│   ├── middleware/         # Cors, Csrf, RateLimit, SecurityHeaders, RequestId, Auth
│   ├── models/             # Active Record models ($fillable, $hidden, $casts, relasi)
│   ├── pulse/              # Komponen reaktif server-driven Zen Pulse
│   ├── repositories/       # Layer akses data (BaseRepository)
│   ├── resources/          # API Resource transformers (ApiResource)
│   ├── services/           # Layer business logic (BaseService)
│   ├── views/              # Template Tailwind v4 (.zen.php / .php)
│   └── Modules/            # (Opsional) Modular Monolith -> siap dipecah jadi Microservices
├── config/                 # frontend.php
├── database/               # Lazy PDO Database (SQLite/MySQL/PgSQL), Schema, Blueprint, Migrations, Seeders
├── docker/                 # Nginx, PHP dev/prod ini, entrypoint.sh
├── public/                 # Front controller (index.php, router.php), uploads/, js/, build/
├── resources/              # css/app.css (Tailwind v4), lang/ (id/en/ja), [js/ pada mode inertia/hybrid]
├── routes/                 # web.php, api.php, console.php
├── storage/                # app/ (private disk), framework/ (cache, queue, views, compiled), logs/
└── tests/                  # Unit & Feature tests (Pest PHP)
```

### Membuat Domain Module (Modular Monolith → Microservices)
```bash
php zen make:module Orders
```
Otomatis membuat folder terisolasi `app/Modules/Orders/` lengkap dengan `module.json`, `api.php`, `Controllers/`, `Services/`, `Repositories/`, `Models/`, dan `Database/Migrations/`. `ModuleLoader` & `MigrationRunner` mendeteksi modul secara otomatis. Ketika domain `Orders` ingin dipisah menjadi microservice tersendiri, cukup pindahkan satu folder tersebut ke deployment Zen PHP terpisah.

---

## 3. Routing, Request, Response & Middleware

### Mendefinisikan Rute (`routes/web.php` & `routes/api.php`)
```php
use App\Core\Route;
use App\Core\Request;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\CorsMiddleware;
use App\Middleware\RateLimitMiddleware;

// Route dasar + Named route
Route::get('/articles', [ArticleController::class, 'index'])->name('articles.index');
Route::get('/articles/{id}', [ArticleController::class, 'show'])->name('articles.show');

// Route dengan middleware per-route
Route::post('/articles', [ArticleController::class, 'store'])
    ->middleware([AuthMiddleware::class, CsrfMiddleware::class])
    ->name('articles.store');

// Route Group (prefix + middleware)
Route::group(['prefix' => '/api/v1', 'middleware' => [CorsMiddleware::class, RateLimitMiddleware::class]], function () {
    Route::get('/articles', [ArticleApiController::class, 'index'])->name('api.articles.index');
    Route::post('/articles', [ArticleApiController::class, 'store'])->middleware(AuthMiddleware::class);
});
```

### Mengakses Request & Mengembalikan Response
```php
public function store(Request $request)
{
    // Ambil input terfilter (mencegah Mass Assignment!)
    $data = $request->only(['title', 'body', 'price']);

    // Validasi input
    $validator = $request->validate([
        'title' => 'required|string|min:3|max:150',
        'price' => 'required|numeric',
    ]);
    if ($validator->fails()) {
        return jsonResponse(['status' => false, 'errors' => $validator->errors()], 422);
    }

    // Response JSON / HTML / Redirect
    return response()->status(201)->header('X-App', 'Zen')->json([
        'status' => true,
        'data'   => $data,
    ], 201);
}
```
> **Catatan Method Spoofing**: Untuk form HTML `PUT`/`PATCH`/`DELETE`, gunakan method `POST` disertai direktif `@method('PUT')` dan `@csrf`. Method override hanya diterima pada request `POST`.

---

## 4. Template Engine

Zen PHP mendukung sintaks bersih ala Blade di file `.zen.php` maupun `.php` biasa ([ViewCompiler.php](file:///c:/laragon/www/zen-fr/app/core/ViewCompiler.php)), dikompilasi sekali ke PHP murni dan di-cache di `storage/framework/views/`.

```html
{{-- Komentar (dihapus saat compile) --}}
<h1>{{ $title }}</h1>                {{-- Auto-escaped anti-XSS --}}
<div>{!! $trustedHtml !!}</div>      {{-- Raw HTML --}}

@php
    $total = count($items);
@endphp
@php($tax = $price * 0.11)

@if($total > 0)
    <p>Ditemukan {{ $total }} data:</p>
    <ul>
    @forelse($items as $item)
        <li @class(['p-3 rounded-xl', 'bg-sky-500/10' => $item->featured])>
            {{ $item->name }} — Rp {{ number_format($item->price) }}
            @file($item->thumbnail, ['class' => 'w-20 rounded-lg'])
        </li>
    @empty
        <li>Data kosong.</li>
    @endforelse
    </ul>
@else
    <p>Belum ada data.</p>
@endif

@auth
    <form action="{{ route('logout') }}" method="POST">
        @csrf
        <button type="submit">Keluar</button>
    </form>
@endauth

@can('edit-product', $product)
    <a href="{{ route('products.edit', ['id' => $product->id]) }}" zen-navigate>Edit</a>
@endcan

{{-- Komponen Zen Pulse & JSON aman untuk JS --}}
@pulse('Counter', ['count' => 5])
<script>const appData = @json($payload);</script>
```

---

## 5. Dynamic Frontend: Zen Pulse SPA vs Inertia React

Ganti mode frontend kapan saja — Zen PHP otomatis **membersihkan file & dependensi UI sebelumnya** agar proyek tetap ringan:

```bash
php zen ui:switch pulse      # Server-driven PHP reactive + SPA zen-navigate (tanpa React)
php zen ui:switch inertia    # Fullstack React 18 SPA + Inertia.js + Vite HMR + TailwindCSS v4
php zen ui:switch hybrid     # Pakai Zen Pulse & Inertia React bersamaan
php zen ui:switch api        # Zero-UI REST API murni + Swagger UI di /docs
```

### A. Membuat Komponen Zen Pulse (Realtime + DOM Morphing)
```bash
php zen make:pulse TodoList
```
Contoh `app/pulse/TodoList.php`:
```php
<?php

namespace App\Pulse;

use App\Core\App;
use App\Core\ZenPulseComponent;

class TodoList extends ZenPulseComponent
{
    public array $todos = [];
    public string $newTodo = '';

    public function add(): void
    {
        $text = trim($this->newTodo);
        if ($text !== '') {
            $this->todos[] = ['text' => $text, 'done' => false];
            $this->newTodo = '';
        }
    }

    public function remove(int $index): void
    {
        unset($this->todos[$index]);
        $this->todos = array_values($this->todos);
    }

    public function render(): string
    {
        ob_start();
        App::View('pulse/todo_list', ['todos' => $this->todos, 'newTodo' => $this->newTodo]);
        return (string) ob_get_clean();
    }
}
```
View `app/views/pulse/todo_list.php`:
```html
<div class="max-w-md mx-auto bg-slate-900 p-6 rounded-2xl border border-slate-800 space-y-4">
    <form zen-submit="add" class="flex gap-2">
        <input zen-model="newTodo" value="{{ $newTodo }}" placeholder="Tugas baru..."
               class="flex-1 px-3 py-2 rounded-xl bg-slate-950 border border-slate-700 text-white text-sm">
        <button type="submit" class="px-4 py-2 rounded-xl bg-sky-500 text-slate-950 font-bold text-sm">Tambah</button>
    </form>
    <span zen-loading class="text-xs text-sky-400 font-mono">Menyimpan...</span>
    <ul class="space-y-2">
        @forelse($todos as $i => $todo)
            <li class="flex justify-between items-center bg-slate-950 px-3 py-2 rounded-lg text-sm">
                <span>{{ $todo['text'] }}</span>
                <button zen-click="remove({{ $i }})" class="text-rose-400 text-xs">Hapus</button>
            </li>
        @empty
            <li class="text-xs text-slate-500">Belum ada tugas.</li>
        @endforelse
    </ul>
</div>
```
- **SPA Navigation tanpa Reload**: Tambahkan atribut `zen-navigate` pada `<a href="/about" zen-navigate>` untuk navigasi SPA instan dengan *hover prefetching* dan DOM morphing.
- **Realtime Polling**: Tambahkan `zen-poll="3s" zen-poll-action="refresh"` pada elemen komponen (otomatis berhenti saat tab disembunyikan).

### B. Komponen ala React (`<zen:Component />`), Props, Slot & Komunikasi Antar-Komponen
Zen Pulse mendukung sintaks komponen deklaratif mirip React JSX lengkap dengan **props**, **slot (`children`)**, **reactive watchers**, dan **event bus antar-komponen**:

```html
{{-- Self-closing dengan static prop & dynamic PHP prop (:count) --}}
<zen:Counter :count="$start" name="Sima" />

{{-- Paired tag dengan inner children ($slot) --}}
<zen:CounterSummary title="Panel Sync Real-Time">
    Slot untuk <strong>{{ $user }}</strong>
</zen:CounterSummary>
```

**Mengirim data dari satu komponen ke komponen lain (`dispatch` / `dispatchTo` + `#[On]`):**
```php
// Pengirim (app/pulse/Counter.php)
public function increment(int $step = 1): void
{
    $this->count += $step;
    $this->dispatch('counter-updated', ['count' => $this->count, 'name' => $this->name]);
    // Atau khusus ke satu komponen target:
    // $this->dispatchTo('CounterSummary', 'counter-updated', ['count' => $this->count]);
}

// Watcher otomatis saat input zen-model="name" berubah
public function updatedName(string $value): void
{
    $this->dispatch('counter-updated', ['count' => $this->count, 'name' => $value]);
}
```
```php
// Penerima (app/pulse/CounterSummary.php)
use App\Core\Attributes\On;

#[On('counter-updated')]
public function syncFromCounter(array $payload = []): void
{
    $this->lastCount  = (int) ($payload['count'] ?? 0);
    $this->lastSender = (string) ($payload['name'] ?? 'Guest');
    $this->updates++;
}
```
- Di sisi browser, setiap event juga dipancarkan sebagai `CustomEvent('zen:<event>')` dan dapat dipicu dari HTML via `zen-dispatch="nama-event"` atau JS via `window.ZenPulse.dispatch('event', payload)`.
- `$slot` ikut ditandatangani HMAC-SHA256 saat terisi sehingga aman dan bertahan saat komponen re-render.

### C. Menggunakan Inertia React 18
```php
// routes/web.php
Route::get('/dashboard', fn() => react('Pages/Dashboard', ['title' => 'Dashboard', 'user' => auth()->user()]));
```

---

## 6. Enterprise REST API Backend

Zen PHP dirancang agar dapat dijalankan sebagai **Dedicated REST API Backend** yang cepat, stateless (otomatis melewati `Session::start()` di `/api/*` dan mode `ZEN_FRONTEND=api`), dan mengikuti standar industri.

### A. Standar Format Response (`ApiResponse` & `Response`)
Semua endpoint di dalam `Route::apiVersion('v1', ...)` otomatis dilindungi `ForceJsonMiddleware`, `CorsMiddleware`, dan header `X-API-Version: v1`. Semua controller mengembalikan objek `Response` (bukan `exit;`) agar Onion Middleware berjalan penuh:

```json
// Success Envelope (200 / 201)
{
  "success": true,
  "status_code": 200,
  "message": "Products retrieved successfully",
  "data": [ { "id": 1, "name": "Zen Keyboard", "price": 250000 } ],
  "links": { "first": "...", "last": "...", "prev": null, "next": "..." },
  "meta": {
    "request_id": "req-uuid",
    "timestamp": "2026-12-31T13:13:31Z",
    "pagination": { "current_page": 1, "last_page": 3, "per_page": 15, "total": 42 }
  }
}

// Error Envelope (400 / 401 / 403 / 404 / 405 / 409 / 422 / 429 / 500)
{
  "success": false,
  "status_code": 422,
  "error_code": "VALIDATION_ERROR",
  "message": "Validation failed",
  "errors": { "email": ["The email field must be a valid email address."] },
  "meta": { "request_id": "req-uuid", "timestamp": "2026-12-31T13:13:31Z" }
}
```

Method helper `ApiResponse`:
`sendSuccess()`, `sendCreated()`, `sendPaginated()`, `sendNoContent()` (204), `sendError()`, `sendValidationError()` (422), `sendUnauthorized()` (401), `sendForbidden()` (403), `sendNotFound()` (404), `sendConflict()` (409), `sendTooManyRequests()` (429).

### B. Stateless JWT Auth API, RBAC, API Key & Per-Route Rate Limit
Endpoint Auth bawaan di `routes/api.php`:
- `POST /api/v1/auth/register` — registrasi + langsung mengeluarkan `access_token` & `refresh_token`
- `POST /api/v1/auth/login` — verifikasi password + token pair (`throttle:10,1`)
- `POST /api/v1/auth/refresh` — **Refresh Token Rotation** (token lama langsung direvoke)
- `POST /api/v1/auth/logout` — revoke `jti` access token & refresh token ke Cache/Redis
- `GET /api/v1/auth/me` — profil user aktif + token claims

Proteksi route dengan alias middleware ringkas:
```php
Route::apiVersion('v1', function () {
    Route::get('/admin/stats', [AdminController::class, 'stats'])->middleware(['auth', 'role:admin,manager']);
    Route::post('/orders', [OrderController::class, 'store'])->middleware(['auth', 'ability:orders:write', 'idempotent']);
    Route::get('/internal/sync', [SyncController::class, 'run'])->middleware('apikey');
    Route::post('/auth/login', [AuthApiController::class, 'login'])->middleware('throttle:5,1');
});
```
- Konfigurasi API Key (`API_KEYS` di `.env` atau `config/api.php`) mendukung format plain, named client (`billing-svc:secret`), maupun hash SHA-256 (`billing-svc:sha256:<hex>`).

### C. Smart `ApiQuery` Engine (Filter, Sort, Search, Sparse Fields, Offset & Cursor Pagination)
```php
$paginated = ApiQuery::for(Product::class, $request)
    ->allowedFilters(['id', 'name', 'price'])
    ->allowedSorts(['id', 'name', 'price', 'created_at'])
    ->searchable(['name', 'description'])
    ->allowedFields(['id', 'name', 'price', 'description'])
    ->defaultSort('-id')
    ->autoPaginate(ProductResource::class);

return $this->sendPaginated($paginated, 'Products retrieved successfully');
```
Contoh pemanggilan dari client:
```http
GET /api/v1/products?search=Zen&price_gte=100000&sort=-price,name&fields=id,name,price&per_page=20&page=1
GET /api/v1/products?pagination=cursor&per_page=20&cursor=<next_cursor>
```
Operator filter didukung: `=` (exact), `_gte`, `_lte`, `_gt`, `_lt`, `_ne`, `_like`, `_in`.

### D. Auto-OpenAPI ala FastAPI, Scalar UI & Export Kontrak (`api:export`)
Cukup inject `FormRequest` di controller & tambahkan atribut `#[ApiDoc(...)]` — Zen otomatis menyusun schema request/response, keamanan `BearerAuth`/`ApiKeyAuth`, dan parameter header `Idempotency-Key`:
- **Swagger UI**: `GET /docs`
- **Scalar API Reference (Modern UI)**: `GET /docs/scalar`
- **OpenAPI 3.0.3 JSON**: `GET /docs/openapi.json`
- **Postman Collection v2.1**: `GET /docs/postman.json`
- **CLI Export**:
  ```bash
  php zen api:export openapi --out=auto
  php zen api:export postman --out=auto
  php zen api:export types --out=api-types.ts
  ```

### E. Idempotency, ETag, Structured Access Log & Signed Webhooks
- **Idempotency (`->middleware('idempotent')`)**: Client mengirim header `Idempotency-Key: <uuid>`. Retry dengan payload sama membalas response asli (`X-Idempotent-Replayed: true`) tanpa duplikasi DB; payload berbeda ditolak `409 IDEMPOTENCY_CONFLICT`.
- **ETag (`->middleware('etag')`)**: Menghitung `ETag` stabil (mengabaikan `meta.timestamp`/`request_id`) dan membalas `304 Not Modified` jika cocok dengan `If-None-Match`.
- **Access Log (`ApiAccessLogMiddleware`)**: Mencatat log JSON (`request_id`, `method`, `path`, `status`, `duration_ms`, `user_id`, `ip`) + header `X-Response-Time`.
- **Signed Webhooks (`App\Core\Webhook`)**:
  ```php
  // Kirim webhook ber-HMAC-SHA256 dengan auto-retry
  Webhook::send('https://partner.app/hook', 'order.paid', ['order_id' => 99], $secret);

  // Verifikasi webhook masuk (constant-time + anti-replay timestamp 5 menit)
  if (!Webhook::verify($rawBody, $request->header('X-Zen-Signature'), $secret)) {
      abort(401, 'Invalid webhook signature');
  }
  ```

---

## 7. Database, Migrasi, ORM & Full CRUD End-to-End

### Konfigurasi Database (`.env`)
```env
# Default pemula (Zero-Config SQLite):
DB_CONNECTION=sqlite
DB_DATABASE=database/database.sqlite

# Atau MySQL / PostgreSQL:
# DB_CONNECTION=mysql   # (atau pgsql)
# DB_HOST=127.0.0.1
# DB_PORT=3306          # (5432 untuk pgsql)
# DB_NAME=zen_db
# DB_USER=root
# DB_PASS=
```

### Scaffolding CRUD 1-Perintah
```bash
php zen make:crud Article
```
Otomatis menghasilkan `Model`, `Migration`, `Repository`, `Service`, `ApiController`, dan `ApiResource`!

### Contoh Lengkap CRUD End-to-End

**1. Migration (`database/migrations/2026_01_01_000000_create_articles_table.php`)**
```php
use Database\Schema;
use Database\Blueprint;

class CreateArticlesTable
{
    public function up(): void
    {
        Schema::create('articles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title');
            $table->text('body')->nullable();
            $table->integer('views')->default(0);
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('articles');
    }
}
```
Jalankan: `php zen migrate` (atau `php zen migrate:rollback`, `php zen migrate:status`).

**2. Model (`app/models/Article.php`)**
```php
<?php

namespace App\Models;

use App\Core\Model;
use App\Core\SoftDeletes;

class Article extends Model
{
    use SoftDeletes;

    protected $table = 'articles';
    protected $fillable = ['user_id', 'title', 'body', 'views'];
    protected $casts = ['views' => 'integer'];

    public function author()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
```

**3. Query ORM, Chaining, Relasi, Search & Pagination**
```php
// Create (hanya atribut di $fillable yang diizinkan!)
$article = Article::create([
    'user_id' => 1,
    'title'   => 'Belajar Zen PHP',
    'body'    => 'Ringan dan cepat!',
]);

// Read + Multi-WHERE chaining + Search + Eager Loading
$list = Article::with('author')
    ->where('views', '>=', 10)
    ->search(['title', 'body'], 'Zen')
    ->orderBy('created_at', 'DESC')
    ->paginate(15);

// Update & Delete (aman: otomatis terikat WHERE id = $article->id)
$article->update(['title' => 'Zen PHP v10']);
$article->delete();          // Soft delete karena trait SoftDeletes
$article->restore();         // Kembalikan data
$article->forceDelete();     // Hapus permanen

// Transaksi Database
\Database\Database::transaction(function () use ($article) {
    $article->update(['views' => $article->views + 1]);
});
```

---

## 7. File Management

Zen PHP menyertakan **File Manager lengkap** ([FileManager.php](file:///c:/laragon/www/zen-fr/app/core/FileManager.php)): UI Drag-and-Drop di **`/files`**, REST API di **`/api/v1/files`**, dan helper 1-baris.

### Helper 1-Baris di Controller / View
```php
// Upload 1 file dari form (mendukung semua jenis file secara aman)
$file = file_upload('attachment', 'dokumen');
// Return: ['name', 'path', 'disk', 'category', 'extension', 'mime', 'size_human', 'url', 'preview_url', 'download_url', 'quarantined']

// Upload banyak file sekaligus (<input type="file" name="files[]" multiple>)
$batch = \App\Core\FileManager::uploadMany($request->files('files'), 'galeri');

// List + Filter + Search + Sortir
$result = file_list([
    'folder'   => 'dokumen',
    'category' => 'document', // all|image|document|video|audio|archive|code|other
    'search'   => 'laporan',
    'sort'     => 'size',     // date|name|size|type
    'order'    => 'desc',     // asc|desc
]);

// Tampilkan di View (otomatis <img>, <video>, <audio>, atau kartu download PDF/ZIP)
echo file_preview('galeri/banner.png', ['class' => 'w-64 rounded-xl']);
// atau di Blade syntax: @file('galeri/banner.png', ['class' => 'w-64 rounded-xl'])

// URL & Download
$viewUrl = file_url('galeri/banner.png');
$dlUrl   = file_download_url('dokumen/kontrak.pdf');
file_download('dokumen/kontrak.pdf', 'Kontrak-2026.pdf');

// Hapus & Folder
\App\Core\FileManager::createFolder('dokumen/2026');
\App\Core\FileManager::rename('dokumen/a.pdf', 'dokumen/b.pdf');
file_delete('dokumen/b.pdf');
```

> **Symlink?** Tidak wajib karena disk `'public'` langsung menyimpan di `public/uploads/`. Jika ingin gaya Laravel (`public/storage -> storage/app/public`), jalankan `php zen storage:link`.

---

## 8. Security Playbook

| Ancaman | Perlindungan Bawaan Zen PHP | Cara Menggunakan dengan Benar |
| :--- | :--- | :--- |
| **SQL Injection** | PDO Prepared Statements + validasi identifier/operator ketat di `Database.php` | Selalu gunakan `where($col, $op, $val)` / `Model::search()`. Hindari memasukkan input user mentah ke `whereRaw()`. |
| **Mass Assignment** | `$fillable` & `$guarded` di `Model.php` | Definisikan `protected $fillable = [...]` di setiap Model dan kirim `$request->only([...])` dari Controller. |
| **Data Loss (Unscoped Update/Delete)** | `Database::update()`/`delete()` menolak query tanpa `WHERE` (`LogicException`) | Panggil `$model->update(...)` pada model terhidrasi atau `Model::where('id', $id)->update(...)`. |
| **XSS (Cross-Site Scripting)** | `{{ $var }}` otomatis memanggil `e()` (`htmlspecialchars ENT_QUOTES UTF-8`) | Selalu pakai `{{ }}` untuk data user; pakai `{!! !!}` hanya untuk HTML tepercaya. |
| **CSRF** | `CsrfMiddleware` + `hash_equals` + token di `Zen Pulse` | Pasang `CsrfMiddleware::class` di route POST/PUT/DELETE web dan sertakan `@csrf` di form. |
| **State Tampering (Zen Pulse)** | HMAC-SHA256 `zen-checksum` berbasis subkey `APP_KEY` + allowlist method | Jangan mematikan `frontend.pulse.sign_state` di produksi; pastikan `APP_KEY` unik per server. |
| **Upload RCE & Path Traversal** | `Storage::resolveSafePath()` blokir `..` & symlink escape; file `.php`/skrip dikarantina ke disk privat `local` + `.htaccess`/Nginx blokir eksekusi di `public/uploads/` | Gunakan `FileManager::upload()` atau `UploadedFile::store()` untuk upload user. |
| **Enkripsi & Password** | `Crypt` memakai **AES-256-GCM** dengan HKDF subkey dari `APP_KEY`; `Hash` memakai **Argon2id** (fallback Bcrypt) | Wajib jalankan `php zen key:generate` sebelum produksi; simpan `APP_KEY` hanya di environment server. |
| **JWT & Auth Multi-Guard** | `TokenAuth` HS256 dengan secret dari `APP_KEY`/`JWT_SECRET` + `hash_equals()`; `Auth::login()` memanggil `session_regenerate_id(true)` | Gunakan `auth('web')` untuk sesi browser, `auth('api')` + `AuthMiddleware::class` untuk API Bearer token. |
| **Otorisasi (IDOR)** | `Gate::define()`, `Gate::policy()`, `authorize('ability', $model)` melempar HTTP 403 `AuthorizationException` | Selalu cek kepemilikan resource dengan `authorize('update', $item)` sebelum mengubah/menghapus data. |
| **Brute Force & CORS** | `RateLimitMiddleware` (fixed window, anti query-string bypass) & `CorsMiddleware` (origin configurable via `CORS_ALLOWED_ORIGINS`) | Di produksi, set `CORS_ALLOWED_ORIGINS=https://domainanda.com` dan `CACHE_DRIVER=redis`. |
| **Deserialization (POI)** | `Cache` memakai JSON murni (bukan `unserialize`); `Queue` membatasi `allowed_classes` khusus subclass `Job` | Pastikan semua background job meng-extend `App\Core\Job`. |

### Contoh Auth API (JWT) & Gate Authorization
```php
use App\Core\TokenAuth;
use App\Core\Gate;

// 1. Login API -> terbitkan JWT
$token = TokenAuth::generateToken($user->id, null, 86400, ['role' => 'admin']);

// 2. Proteksi Route API
Route::put('/api/v1/articles/{id}', [ArticleApiController::class, 'update'])
    ->middleware(\App\Middleware\AuthMiddleware::class);

// 3. Definisikan Gate & Otorisasi di Controller
Gate::define('update-article', fn($user, $article) => (int)$user->id === (int)$article->user_id);

public function update(Request $request, $id)
{
    $article = Article::find($id);
    authorize('update-article', $article); // Otomatis 403 JSON jika bukan pemilik!
    // ...
}
```

---

## 9. AI-Agent Tools, Compiler & Optimasi Produksi

### Intropeksi Proyek untuk AI Agent
```bash
php zen ai:context          # Peta JSON lengkap: routes, models, services, Pulse, React pages, modules
php zen ai:context --save   # Simpan ke .zen/context.json
php zen doctor --json       # Diagnosa lingkungan dalam format JSON
php zen route:list --json   # Daftar rute deterministik dalam format JSON
```

### Zen Production Compiler (`php zen compile`)
Sebelum deploy ke produksi, jalankan compiler untuk mengaudit kode mati & membundle inti framework:
```bash
php zen compile --analyze        # Audit: unused imports, unused local vars, orphan resources & heavy assets
php zen compile --prune          # Hapus unused imports/source maps + compile core bundle (-29%), OPcache preload, minify views, freeze config/routes & Vite tree-shaking
php zen compile:clear            # Bersihkan cache kompilasi saat kembali ke development
```

---

## 10. IoC Container (Auto-Wiring) & Sistem Plugin

### A. IoC Container & Recursive Auto-Wiring (`app()`)
Zen PHP dilengkapi **IoC Container** ([Container.php](file:///c:/laragon/www/zen-fr/app/core/Container.php)) yang secara otomatis menyelesaikan seluruh dependensi constructor & method di Controller, Service, Repository, Middleware, Event Listener, dan Zen Pulse!

```php
// 1. Zero-Config Recursive Auto-Wiring (tanpa perlu menulis `new ...`!)
class OrderController extends Controller
{
    public function __construct(private OrderService $orders) {}

    // Method Injection: Request, Service lain, dan parameter rute `{id}` otomatis disuntikkan!
    public function show(Request $request, ProductService $products, int $id)
    {
        return jsonResponse(['order_id' => $id, 'products' => $products->getAllProducts()]);
    }
}

// 2. Binding Interface -> Implementasi & Singleton
app()->bind(PaymentGatewayInterface::class, MidtransGateway::class);
app()->singleton(AnalyticsService::class, fn($app) => new AnalyticsService(config('app_name')));

// 3. Resolve langsung di mana saja
$gateway = app(PaymentGatewayInterface::class);
```

### B. Sistem Plugin Ekstensibel (`plugins/<NamaPlugin>/`)
Buat plugin yang dapat menambah **service IoC, routes, namespaced views (`slug::view`), migrasi database, event listener, dan perintah CLI `php zen` baru** tanpa perlu mengedit `composer.json`!

```bash
php zen make:plugin AuditLog     # Scaffold plugin lengkap di plugins/AuditLog/
php zen plugin:list              # Lihat daftar plugin & statusnya
php zen plugin:disable AuditLog  # Nonaktifkan plugin
php zen plugin:enable AuditLog   # Aktifkan kembali
php zen audit-log:info           # Jalankan custom CLI command bawaan plugin!
```

---

## 12. Testing (Pest PHP) & Tinker REPL

Jalankan seluruh test suite (otomatis memakai SQLite `:memory:` sehingga berjalan ~2 detik tanpa setup DB):
```bash
php zen test
# Buat test baru:
php zen make:test OrderTest
# Jalankan REPL interaktif untuk mencoba Model, Container & helper langsung:
php zen tinker
```
HTTP API Feature Test DX (`TestResponse`) mendukung `getJson()`, `postJson()`, `actingAs()`, `assertCreated()`, `assertJsonStructure()`, `assertJsonPath()`, `assertHeader()`, `assertDatabaseHas()`:
```php
test('produk dapat dibuat dan dipaginasi', function () {
    $this->refreshDatabase();

    $this->postJson('/api/v1/products', ['name' => 'Zen Mouse', 'price' => 99000])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Zen Mouse');

    $this->assertDatabaseHas('products', ['name' => 'Zen Mouse']);
});
```

---

## 13. Deployment Guide

### Checklist Sebelum Produksi
1. Set `APP_ENV=production` dan `APP_DEBUG=false` di `.env`.
2. Pastikan `APP_KEY` terisi acak 32-byte (`php zen key:generate`).
3. Set `CORS_ALLOWED_ORIGINS` ke domain frontend Anda (jangan `*` jika butuh kredensial).
4. Jalankan `php zen compile --prune` dan `php zen migrate`.
5. Pastikan web server menunjuk **Document Root ke folder `public/`** (bukan root proyek!).

### Opsi A — Deploy dengan Docker Production (Disarankan untuk VPS / Cloud / Microservices)
Multi-stage `Dockerfile` otomatis membangun aset Vite, meng-install `--no-dev`, menjalankan `php zen compile --no-vite`, mengaktifkan OPcache + `preload.php`, dan berjalan sebagai user non-root `www-data`:
```bash
export APP_KEY="base64:$(openssl rand -base64 32)"
docker compose -f docker-compose.prod.yml up -d --build
```
- Liveness probe: `GET /health`
- Readiness probe (cek DB + Cache): `GET /ready`
- Log JSON terstruktur otomatis keluar ke `stderr` (`LOG_CHANNEL=stderr`) dengan `X-Request-ID` untuk integrasi Grafana Loki / ELK / Datadog.

### Opsi B — VPS Linux (Nginx + PHP 8.3 FPM)
1. Clone repositori, jalankan `composer install --no-dev -o`, `npm ci && npm run build`, `php zen compile --no-vite`, `php zen migrate`.
2. Gunakan konfigurasi [docker/nginx/default.conf](file:///c:/laragon/www/zen-fr/docker/nginx/default.conf) (ubah `fastcgi_pass app:9000` ke `unix:/run/php/php8.3-fpm.sock`).
3. Tambahkan cron setiap menit untuk `Scheduler`:
   ```cron
   * * * * * cd /var/www/zen-app && php zen schedule:run >> /dev/null 2>&1
   ```

### Opsi C — Laragon / Shared Hosting Apache
1. Arahkan Virtual Host ke `public/` (atau root proyek dengan `.htaccess` bawaan yang sudah memblokir `.env`, `app/`, `storage/logs/`, dan eksekusi PHP di `public/uploads/`).
2. Jalankan `php zen compile --no-vite` sebelum upload ke server.
