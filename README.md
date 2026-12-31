# ⚡ Zen PHP Framework (v11.0.0)

**Zen PHP Framework** adalah starter framework PHP 8.1+ yang **bersih (tanpa file demo)**, ultra-ringan, ramah pemula, AI-agent-native, dan siap produksi untuk membangun **Fullstack App** (Zen Pulse / Inertia React) maupun **Dedicated REST API Backend** hingga **Microservices**.

> 📘 Dokumentasi lengkap: [docs/DOCUMENTATION.md](docs/DOCUMENTATION.md)

---

## 🚀 Instalasi via Composer

```bash
composer create-project razenryajaah/zen-php my-app
cd my-app
php zen init          # Pilih mode UI (pulse | inertia | hybrid | api), DB & migrasi
php zen serve         # Jalankan server lokal di http://localhost:8000
```

> Saat instalasi lewat `composer create-project`, `.env` otomatis disalin dari `.env.example` dan `APP_KEY` 32-byte langsung di-generate!

### Atau Jalankan dengan Docker
```bash
docker compose up --build                     # Nginx :8000 + PHP 8.3 FPM + SQLite
docker compose --profile mysql up             # + MySQL 8
docker compose --profile redis up             # + Redis 7
```

---

## ✨ Fitur Inti Framework

- **🚀 Enterprise REST API Backend**:
  - Standardized JSON Response Envelope (`success`, `status_code`, `message`, `data`, `error_code`, `errors`, `links`, `meta`) + `ForceJsonMiddleware` + `Route::apiVersion('v1', ...)`.
  - Stateless JWT Auth API bawaan (`/api/v1/auth/register`, `/login`, `/refresh`, `/logout`, `/me`) + RBAC (`role:`, `ability:`), `ApiKeyMiddleware` (`X-API-Key`), dan per-route `throttle:N,M`.
  - `ApiQuery` Engine (filtering, sorting, search, sparse fieldsets, offset & cursor pagination).
  - Auto-OpenAPI 3.0 dari `FormRequest::rules()` & `#[ApiDoc]` → **Scalar UI (`/docs/scalar`)**, **Swagger UI (`/docs`)**, **Postman v2.1 (`/docs/postman.json`)**, & CLI `php zen api:export types`.
  - `IdempotencyMiddleware`, `ETagMiddleware`, `ApiAccessLogMiddleware`, `Webhook` (HMAC-SHA256 + anti-replay), dan Stateless API Fast-Path.
- **⚛️ Zen Pulse v2 (React-like Server Components)**: Tag `<zen:Component :prop="$val">slot</zen:Component>`, `$this->dispatch()` / `#[On('event')]`, reactive watchers `updated<Prop>()`, DOM morphing, dan SPA `zen-navigate`.
- **🎨 Dynamic Clean UI Switcher**: `php zen ui:switch <pulse|inertia|hybrid|api>`.
- **🧠 Blade-Style ViewCompiler**: `{{ }}`, `@if`, `@foreach`, `@php`, `@extends`, `@section`, `@yield`, `@push`, `@stack`, `@csrf`, `@auth`, `@can`.
- **🧩 IoC Auto-Wiring, Plugin System & Modular Monolith**: Recursive DI, Implicit Route Model Binding, `php zen make:plugin`, `php zen make:module`, `php zen make:crud`.
- **📂 File Management & Storage Engine**: `FileManager` & `Storage` siap pakai untuk semua jenis file + proteksi path traversal & anti-eksekusi skrip.
- **⚡ Production Compiler**: `php zen compile --analyze` / `php zen compile --prune` + OPcache `preload.php`.
- **🧪 Testing & REPL**: Pest PHP (`php zen test`) & `php zen tinker`.
