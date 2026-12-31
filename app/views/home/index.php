<div class="flex-1 flex items-center justify-center p-6">
    <div class="max-w-2xl w-full bg-slate-900/80 border border-slate-800 rounded-2xl p-8 md:p-10 shadow-2xl space-y-6">
        <div class="flex items-center justify-between flex-wrap gap-3">
            <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-semibold bg-sky-500/15 text-sky-400 border border-sky-500/30">
                ⚡ Zen PHP Framework v11.0.0
            </span>
            <span class="text-xs font-mono text-slate-400">
                MODE: <strong class="text-emerald-400">{{ strtoupper($mode ?? \App\Core\App::frontendMode()) }}</strong>
            </span>
        </div>

        <div class="space-y-2">
            <h1 class="text-3xl md:text-4xl font-extrabold tracking-tight text-white">
                Siap Membangun Aplikasi Anda.
            </h1>
            <p class="text-slate-400 text-sm md:text-base leading-relaxed">
                Starter kit bersih tanpa file demo. Gunakan CLI <code class="text-sky-300 font-mono">php zen</code> untuk membuat CRUD, komponen Zen Pulse, modul microservices, atau switch ke mode REST API murni kapan saja.
            </p>
        </div>

        <div class="bg-slate-950 border border-slate-800 rounded-xl p-4 font-mono text-xs text-slate-300 space-y-1.5 overflow-x-auto">
            <div><span class="text-slate-500"># Setup wizard &amp; ganti mode (pulse | inertia | hybrid | api)</span></div>
            <div><span class="text-emerald-400">$</span> php zen init</div>
            <div><span class="text-emerald-400">$</span> php zen ui:switch api</div>
            <div><span class="text-emerald-400">$</span> php zen make:crud Article</div>
            <div><span class="text-emerald-400">$</span> php zen make:pulse NotificationBell</div>
        </div>

        <div class="flex flex-wrap gap-3 pt-2">
            <a href="/docs/scalar" class="px-4 py-2 rounded-xl bg-sky-500 hover:bg-sky-400 text-slate-950 font-bold text-sm transition">
                API Reference (Scalar)
            </a>
            <a href="/docs" class="px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-100 font-semibold text-sm border border-slate-700 transition">
                Swagger UI
            </a>
            <a href="/health" class="px-4 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-slate-300 font-semibold text-sm border border-slate-800 transition">
                /health
            </a>
        </div>
    </div>
</div>
