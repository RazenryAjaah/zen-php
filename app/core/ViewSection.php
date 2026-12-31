<?php

namespace App\Core;

/**
 * Lightweight Blade-Style Layout Section & Stack Manager
 * Powers `@extends`, `@section`, `@endsection`, `@yield`, `@push`, `@prepend`, `@stack`.
 */
class ViewSection
{
    protected static ?string $extendedLayout = null;
    protected static array $sections = [];
    protected static array $sectionStack = [];
    protected static array $stacks = [];
    protected static array $pushStack = [];

    public static function reset(): void
    {
        self::$extendedLayout = null;
        self::$sections = [];
        self::$sectionStack = [];
        self::$stacks = [];
        self::$pushStack = [];
    }

    public static function extend(string $layout): void
    {
        self::$extendedLayout = $layout;
    }

    public static function consumeExtendedLayout(): ?string
    {
        $layout = self::$extendedLayout;
        self::$extendedLayout = null;
        return $layout;
    }

    public static function startSection(string $name, ?string $content = null): void
    {
        if ($content !== null) {
            self::$sections[$name] = $content;
            return;
        }
        self::$sectionStack[] = $name;
        ob_start();
    }

    public static function endSection(): void
    {
        $name = array_pop(self::$sectionStack);
        $content = (string) ob_get_clean();
        if ($name !== null) {
            self::$sections[$name] = $content;
        }
    }

    public static function yieldContent(string $name, string $default = ''): string
    {
        return self::$sections[$name] ?? $default;
    }

    public static function startPush(string $name, bool $prepend = false): void
    {
        self::$pushStack[] = ['name' => $name, 'prepend' => $prepend];
        ob_start();
    }

    public static function endPush(): void
    {
        $meta = array_pop(self::$pushStack);
        $content = (string) ob_get_clean();
        if ($meta === null) {
            return;
        }
        $name = $meta['name'];
        self::$stacks[$name] ??= [];
        if ($meta['prepend']) {
            array_unshift(self::$stacks[$name], $content);
        } else {
            self::$stacks[$name][] = $content;
        }
    }

    public static function renderStack(string $name): string
    {
        return implode("\n", self::$stacks[$name] ?? []);
    }
}
