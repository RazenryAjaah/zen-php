# AI Agent Guidelines — Zen PHP Framework (v11.0.0)

Welcome AI Coding Assistant! This document is the single source of truth for **Zen PHP Framework v11.0.0** — designed to be ultra-lightweight, beginner-friendly, AI-agent-native, production-ready as both a **Fullstack Framework** and a **Dedicated REST API Backend**, and ready to evolve from **Modular Monolith → Microservices**.

---

## Instant Project Introspection (Run First!)

Before scanning dozens of files manually, use these deterministic JSON CLI commands:

```bash
php zen ai:context          # Full JSON map of routes, models, services, Pulse, React pages & modules
php zen route:list --json   # All registered routes, names, methods, handlers & middleware
php zen doctor --json       # Environment, APP_KEY, DB, storage & Vite diagnostics
```

---

## Project Architecture

### Classic Monolith & Dedicated API Structure
- `app/controllers/` — Web, API (`Api/AuthApiController`, `Api/ProductApiController`), File (`FileController`), Pulse (`PulseController`), and Health (`HealthController`) controllers.
- `app/core/` — Framework core (`App`, `Container`, `Route`, `Request`, `FormRequest`, `Response`, `ApiResponse`, `ApiResource`, `ApiQuery`, `Http`, `Webhook`, `Model`, `Auth`, `TokenAuth`, `Gate`, `Crypt`, `Cookie`, `Session`, `Hash`, `Cache`, `Queue`, `Scheduler`, `Storage`, `FileManager`, `Log`, `Mail`, `ViewCompiler`, `ViewSection`, `ZenPulseComponent`, `Compiler`, `UiSwitcher`, `ModuleLoader`, `PluginManager`, `OpenApiGenerator`, `AiContextGenerator`) + PHP 8 Attributes (`Attributes/On`, `Attributes/ApiDoc`).
- `app/requests/` — `FormRequest` validation classes (`Auth/RegisterRequest`, `Auth/LoginRequest`, `Auth/RefreshTokenRequest`, `Product/StoreProductRequest`, `Product/UpdateProductRequest`) auto-reflected by `OpenApiGenerator`.
- `app/helpers/helpers.php` — Global helpers: `app()`, `view()`, `react()`, `inertia()`, `pulse()`, `response()`, `jsonResponse()`, `route()`, `request()`, `config()`, `env()`, `auth()`, `gate()`, `authorize()`, `http()`, `str()`, `e()`, `abort()`, `logger()`, `file_upload()`, `file_preview()`, `file_download()`.
- `app/middleware/` — `ForceJsonMiddleware`, `RequestIdMiddleware`, `SecurityHeadersMiddleware`, `CorsMiddleware`, `CsrfMiddleware`, `RateLimitMiddleware` (`throttle:N,M`), `AuthMiddleware` (`auth`), `AbilityMiddleware` (`role:...`, `ability:...`), `ApiKeyMiddleware` (`apikey`), `IdempotencyMiddleware` (`idempotent`), `ETagMiddleware` (`etag`), `ApiAccessLogMiddleware` (`accesslog`).
- `app/models/` — Active Record models with `$fillable`, `$hidden`, `$casts`, relationships (`hasOne`, `hasMany`, `belongsTo`, `belongsToMany`), eager loading (`with`), observers, and `SoftDeletes`.
- `app/repositories/` & `app/services/` — Clean Service-Repository pattern (`Controller -> Service -> Repository -> Model`) with automatic IoC Container Constructor/Method Auto-Wiring.
- `app/pulse/` — Signed server-driven reactive Zen Pulse components (`Counter`, `CounterSummary`) supporting `<zen:Component :prop="$val">slot</zen:Component>`, `$this->dispatch()`, `#[On('event')]`, and `updated<Prop>()` watchers.
- `config/` — `frontend.php` (`pulse` | `inertia` | `hybrid` | `api`) and `api.php` (JWT TTLs, pagination caps, API keys, idempotency TTL, webhook tolerance).
- `plugins/` — Extensible plugin bundles (`php zen make:plugin <Name>`).
- `routes/web.php`, `routes/api.php`, `routes/console.php` — Web, versioned REST API (`Route::apiVersion('v1', ...)`), and scheduled console definitions.

### Modular Monolith → Microservices (`app/Modules/<Name>/`)
Create isolated domain modules with `php zen make:module Orders`. Each module holds its own `module.json`, `routes.php`, `api.php`, `Controllers/`, `Services/`, `Repositories/`, `Models/`, and `Database/Migrations/`. Modules are auto-discovered by `ModuleLoader` & `MigrationRunner`.

---

## Core Conventions for Code Generation

### 1. Standardized REST API Responses (CRITICAL!)
- Always use `ApiResponse` trait methods (`$this->sendSuccess()`, `sendCreated()`, `sendPaginated()`, `sendNoContent()`, `sendError()`, `sendValidationError()`, `sendUnauthorized()`, `sendForbidden()`, `sendNotFound()`, `sendConflict()`) or `Response::apiSuccess()` / `Response::apiError()`.
- **Never call `echo ...; exit;` inside API controllers** — always return a `Response` object so Onion Middleware (`ETag`, `Idempotency`, `RateLimit`, `ApiAccessLog`, `RequestId`) execute cleanly!
- Standard envelope:
  - Success: `{ success: true, status_code: 200, message: "...", data: ..., [links: ...], meta: { request_id, timestamp, ... } }`
  - Error: `{ success: false, status_code: 4xx/5xx, error_code: "MACHINE_CODE", message: "...", [errors: ...], meta: { request_id, timestamp } }`
- Register API routes inside `Route::apiVersion('v1', function () { ... })` so `ForceJsonMiddleware`, `CorsMiddleware`, and `X-API-Version` are applied automatically.
- Inject `FormRequest` subclasses + annotate actions with `#[ApiDoc(...)]` so `/docs`, `/docs/scalar`, `/docs/openapi.json`, `/docs/postman.json`, and `php zen api:export types` stay 100% accurate automatically.

### 2. Dynamic Frontend & Zen Pulse Components
- Switch UI modes via `php zen ui:switch <pulse|inertia|hybrid|api>`.
- In Zen Pulse views, prefer React-like tags `<zen:Component :prop="$val">slot</zen:Component>`, Blade syntax `{{ $var }}` / `@if` / `@foreach` / `@extends`, and cross-component communication via `$this->dispatch('event', $payload)` + `#[On('event')]`.

### 3. Safe ORM, IoC Auto-Wiring & Security Rules
- Always define `protected $fillable = [...]` and `protected $hidden = [...]` on models (keep base properties untyped when extending `Model`).
- Prefer constructor/method typehints (`ProductService`, `StoreProductRequest`, `Product $product` for Route Model Binding) — `Container` auto-wires them automatically.
- Always escape HTML output with `{{ $var }}` or `<?= e($var) ?>`.
- Never bypass `ZenPulseComponent` HMAC state checksum verification or `Webhook::verify()` signature verification.
- Never hardcode secrets; always derive from `APP_KEY` (`php zen key:generate`).
- Use `authorize('ability', $model)`, `role:...`, or `ability:...` middleware for authorization checks.

---

## Essential CLI & Docker Commands

- `php zen init` — Interactive setup wizard (UI mode, DB driver, APP_KEY, migrations).
- `php zen dev` / `php zen serve` / `php zen tinker` — Local server, Vite HMR, and interactive REPL.
- `php zen api:export <openapi|postman|types> [--out=file]` — Export API contracts for frontend/QA.
- `php zen compile [--analyze] [--prune]` — Dead-code analyzer + production bundle compiler.
- `php zen make:crud Product` / `php zen make:module Orders` / `php zen make:plugin Audit` — Generators.
- `php zen migrate` / `php zen db:seed` / `php zen test` — Migrations, seeding, and Pest PHP tests.
- `php zen docker:up` / `docker compose up --build` — Launch Nginx + PHP 8.3 FPM.
