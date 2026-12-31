<section class="max-w-2xl mx-auto px-4 py-20 text-center space-y-5">
    <div class="text-7xl font-black text-rose-500 font-mono">500</div>
    <h1 class="text-2xl font-bold text-white">Terjadi Kesalahan Server</h1>
    <p class="text-slate-400 text-sm">Sistem mendeteksi masalah internal saat memproses permintaan Anda.</p>

    <?php if (isset($exception) && $exception && env('APP_DEBUG', false)): ?>
        <div class="text-left bg-slate-900 border border-rose-500/30 rounded-2xl p-5 space-y-2">
            <div class="font-mono text-sm font-bold text-rose-400">
                <?= e(get_class($exception)) ?>: <?= e($exception->getMessage()) ?>
            </div>
            <div class="font-mono text-xs text-slate-400">
                <?= e($exception->getFile()) ?>:<?= (int)$exception->getLine() ?>
            </div>
            <pre class="mt-3 p-3 bg-slate-950 rounded-xl text-xs text-slate-300 overflow-x-auto"><?= e($exception->getTraceAsString()) ?></pre>
        </div>
    <?php endif; ?>

    <div class="pt-2 flex justify-center gap-3">
        <a href="<?= e(route('home')) ?>" zen-navigate class="px-5 py-2.5 rounded-xl bg-sky-500 hover:bg-sky-400 text-slate-950 font-bold text-sm transition">Beranda</a>
        <button onclick="window.location.reload()" class="px-5 py-2.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-200 font-semibold text-sm border border-slate-700 transition cursor-pointer">Muat Ulang</button>
    </div>
</section>
