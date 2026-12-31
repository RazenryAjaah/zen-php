<?php

use App\Core\Auth;
use App\Core\Gate;
use App\Core\ViewCompiler;

function renderZenTemplate(string $template, array $data = []): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'zen_tpl_') . '.zen.php';
    file_put_contents($tmp, $template);
    $compiled = ViewCompiler::compileFile($tmp);

    ob_start();
    (static function (string $__f, array $__d): void {
        extract($__d, EXTR_SKIP);
        require $__f;
    })($compiled, $data);
    $out = (string) ob_get_clean();

    @unlink($tmp);
    @unlink($compiled);
    return $out;
}

test('ViewCompiler compiles {{ }} with XSS escaping, {!! !!} raw, comments, and @verbatim', function () {
    $tpl = <<<'BLADE'
{{-- Secret comment --}}
<h1>{{ $title }}</h1>
<div>{!! $html !!}</div>
<p>Contact: admin@example.com</p>
<span>@{{ literal }}</span>
@verbatim
<p>{{ keep_me }}</p>
@endverbatim
BLADE;

    $out = renderZenTemplate($tpl, [
        'title' => '<script>alert(1)</script>',
        'html'  => '<strong>Bold</strong>',
    ]);

    expect($out)->not()->toContain('Secret comment');
    expect($out)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
    expect($out)->toContain('<strong>Bold</strong>');
    expect($out)->toContain('admin@example.com');
    expect($out)->toContain('<span>{{ literal }}</span>');
    expect($out)->toContain('<p>{{ keep_me }}</p>');
});

test('ViewCompiler executes @php, @if/@elseif/@else, @unless, @isset, @foreach, @forelse, and @switch', function () {
    $tpl = <<<'BLADE'
@php
    $doubled = $num * 2;
@endphp
@php($tripled = $num * 3)
<p>D={{ $doubled }},T={{ $tripled }}</p>
@if(count($items) > 1 && ($num > 0))
    <ul>
    @foreach($items as $item)
        <li>{{ $item }}</li>
    @endforeach
    </ul>
@else
    <p>none</p>
@endif
@forelse($emptyList as $x)
    <span>{{ $x }}</span>
@empty
    <p>EMPTY_OK</p>
@endforelse
@unless($disabled)
    <p>ACTIVE</p>
@endunless
@switch($role)
    @case('admin')
        <b>ADMIN</b>
        @break
    @default
        <b>USER</b>
@endswitch
BLADE;

    $out = renderZenTemplate($tpl, [
        'num'       => 5,
        'items'     => ['A', 'B'],
        'emptyList' => [],
        'disabled'  => false,
        'role'      => 'admin',
    ]);

    expect($out)->toContain('D=10,T=15');
    expect($out)->toContain('<li>A</li>');
    expect($out)->toContain('<li>B</li>');
    expect($out)->toContain('EMPTY_OK');
    expect($out)->toContain('ACTIVE');
    expect($out)->toContain('<b>ADMIN</b>');
});

test('ViewCompiler supports @csrf, @method, @auth/@guest, @can/@cannot, @class, and @json', function () {
    Gate::define('publish', fn($u) => ($u->role ?? '') === 'editor');
    Auth::setUser((object)['id' => 1, 'name' => 'Sima', 'role' => 'editor'], 'web');

    $tpl = <<<'BLADE'
<form>@csrf @method('PUT')</form>
@auth<span>LOGGED_IN</span>@endauth
@guest<span>GUEST</span>@endguest
@can('publish')<span>CAN_PUBLISH</span>@endcan
<div @class(['p-4', 'bg-sky-500' => $active, 'hidden' => false])></div>
<script>const cfg = @json($cfg);</script>
BLADE;

    $out = renderZenTemplate($tpl, ['active' => true, 'cfg' => ['ok' => true]]);

    expect($out)->toContain('name="_token"');
    expect($out)->toContain('name="_method" value="PUT"');
    expect($out)->toContain('LOGGED_IN');
    expect($out)->not()->toContain('GUEST');
    expect($out)->toContain('CAN_PUBLISH');
    expect($out)->toContain('class="p-4 bg-sky-500"');
    expect($out)->toContain('const cfg = {"ok":true};');
});

test('ViewCompiler compiles React-like <zen:Component /> tags with props and slots', function () {
    $compiled = ViewCompiler::compileString('<zen:Alert type="info" :count="$n">Hello <strong>{{ $name }}</strong></zen:Alert>');
    expect($compiled)->toContain("pulse('Alert'");
    expect($compiled)->toContain("'type' => 'info'");
    expect($compiled)->toContain("'count' => (\$n)");
    expect($compiled)->toContain('ob_start()');
});
