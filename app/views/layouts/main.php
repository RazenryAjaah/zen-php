<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title ?? 'Zen PHP Framework' }}</title>
    {!! \App\Core\App::Vite() !!}
    @if(\App\Core\App::isPulseEnabled())
        <script src="<?= baseUrl('/js/zen-pulse.js') ?>" defer></script>
    @endif
    @stack('head')
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 antialiased selection:bg-sky-500/30 selection:text-sky-200">
    <main class="min-h-screen flex flex-col">
        <?php if (!empty($content_view)): ?>
            <?php \App\Core\App::View($content_view, $data ?? []); ?>
        <?php else: ?>
            @yield('content')
        <?php endif; ?>
    </main>
    @stack('scripts')
</body>
</html>
