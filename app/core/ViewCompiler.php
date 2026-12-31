<?php

namespace App\Core;

/**
 * Zen PHP Ultra-Light Template Compiler (Blade-Style Syntax)
 *
 * Compiles clean, readable template syntax (`{{ $var }}`, `{!! $raw !!}`, `@if`, `@foreach`,
 * `@forelse`, `@php`, `@csrf`, `@auth`, `@can`, `@pulse`, `@file`, `@include`, `@class`, etc.)
 * into pure native PHP cached in `storage/framework/views/` for zero runtime overhead.
 *
 * 100% backward-compatible with standard PHP views (`<?= ... ?>`, `<?php ... ?>`).
 */
class ViewCompiler
{
    /**
     * Compile a view file to `storage/framework/views/<hash>.php` only when source changed.
     * Returns the path to the ready-to-require native PHP file.
     */
    public static function compileFile(string $sourcePath, ?string $cacheDir = null, bool $minify = false): string
    {
        $raw = (string) file_get_contents($sourcePath);

        // Fast-path: if the template has NO Blade-style syntax at all and minify is off, run original directly!
        if (!$minify && !self::containsTemplateSyntax($raw)) {
            return $sourcePath;
        }

        $dir = $cacheDir ?? (dirname(__DIR__, 2) . '/storage/framework/views');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $compiledPath = $dir . '/' . md5($sourcePath . ($minify ? ':min' : '')) . '.php';

        if (is_file($compiledPath) && @filemtime($compiledPath) >= @filemtime($sourcePath)) {
            return $compiledPath;
        }

        $compiled = self::compileString($raw);
        if ($minify) {
            $compiled = Compiler::minifyPhpView($compiled);
        }

        file_put_contents($compiledPath, $compiled, LOCK_EX);
        return $compiledPath;
    }

    /**
     * Quick check whether a template string uses any Zen template directives or echo braces.
     */
    public static function containsTemplateSyntax(string $content): bool
    {
        return str_contains($content, '{{')
            || str_contains($content, '{!!')
            || str_contains($content, '<zen:')
            || (bool) preg_match('/(?<![a-zA-Z0-9_])@(?:extends|section|endsection|yield|push|endpush|prepend|endprepend|stack|if|elseif|else|endif|unless|endunless|isset|endisset|empty|endempty|foreach|endforeach|forelse|endforelse|for|endfor|while|endwhile|switch|case|default|endswitch|break|continue|php|endphp|csrf|method|auth|endauth|guest|endguest|can|endcan|cannot|endcannot|include|component|pulse|file|vite|json|class|verbatim|dd|dump)\b/', $content);
    }

    /**
     * Compile template string into pure native PHP.
     */
    public static function compileString(string $template): string
    {
        // 1. Protect @verbatim ... @endverbatim blocks from compilation
        $verbatims = [];
        $template = (string) preg_replace_callback('/@verbatim(.*?)@endverbatim/s', function ($m) use (&$verbatims) {
            $key = '___ZEN_VERBATIM_' . count($verbatims) . '___';
            $verbatims[$key] = $m[1];
            return $key;
        }, $template);

        // 2. Strip Blade comments {{-- ... --}} completely at compile time
        $template = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $template);

        // 3. Protect existing raw <?php ... ? > and <?= ... ? > blocks so we don't mangle PHP code inside them
        $rawPhp = [];
        $template = (string) preg_replace_callback('/<\?(?:php|=).*?\?>/s', function ($m) use (&$rawPhp) {
            $key = '___ZEN_RAWPHP_' . count($rawPhp) . '___';
            $rawPhp[$key] = $m[0];
            return $key;
        }, $template);

        // 3.5 Compile React-style `<zen:Component prop="val" :dynamic="$var" />` and `<zen:Component>slot</zen:Component>`
        $template = self::compileZenComponentTags($template);

        // 4. Compile @php ... @endphp and single-line @php($x = 1)
        $template = self::compileBalancedDirective($template, 'php', fn($expr) => "<?php {$expr}; ?>");
        $template = (string) preg_replace('/(?<![a-zA-Z0-9_])@php\b(.*?)@endphp\b/s', '<?php$1?>', $template);

        // 5. Compile raw unescaped echo `{!! $expr !!}` and escaped echo `{{ $expr }}`
        // Supports escaped `@{!!` and `@{{` for literal JS/Vue/Alpine syntax!
        $template = (string) preg_replace_callback('/(@?)\{!!\s*(.+?)\s*!!\}/s', function ($m) {
            return $m[1] === '@' ? substr($m[0], 1) : '<?= ' . $m[2] . ' ?>';
        }, $template);

        $template = (string) preg_replace_callback('/(@?)\{\{\s*(.+?)\s*\}\}/s', function ($m) {
            return $m[1] === '@' ? substr($m[0], 1) : '<?= e(' . $m[2] . ') ?>';
        }, $template);

        // 6. Compile @forelse($items as $item) ... @empty ... @endforelse
        $forelseCounter = 0;
        $template = self::compileBalancedDirective($template, 'forelse', function ($expr) use (&$forelseCounter) {
            $var = '$__zenEmpty_' . (++$forelseCounter);
            return "<?php {$var} = true; foreach ({$expr}): {$var} = false; ?>";
        });
        $template = (string) preg_replace('/(?<![a-zA-Z0-9_])@endforelse\b/', '<?php endif; ?>', $template);

        // 7. Conditionals with balanced parentheses
        $template = self::compileBalancedDirective($template, 'if', fn($e) => "<?php if ({$e}): ?>");
        $template = self::compileBalancedDirective($template, 'elseif', fn($e) => "<?php elseif ({$e}): ?>");
        $template = self::compileBalancedDirective($template, 'unless', fn($e) => "<?php if (!({$e})): ?>");
        $template = self::compileBalancedDirective($template, 'isset', fn($e) => "<?php if (isset({$e})): ?>");
        $template = self::compileBalancedDirective($template, 'empty', fn($e) => "<?php if (empty({$e})): ?>");

        // Handle bare @empty (inside @forelse) AFTER @empty(...)
        $template = (string) preg_replace_callback('/(?<![a-zA-Z0-9_])@empty\b(?!\s*\()/', function () use (&$forelseCounter) {
            $var = '$__zenEmpty_' . max(1, $forelseCounter);
            return "<?php endforeach; if ({$var}): ?>";
        }, $template);

        // 8. Switch / Case
        $template = self::compileBalancedDirective($template, 'switch', fn($e) => "<?php switch ({$e}): ?>");
        $template = self::compileBalancedDirective($template, 'case', fn($e) => "<?php case {$e}: ?>");

        // 9. Loops with balanced parentheses
        $template = self::compileBalancedDirective($template, 'foreach', fn($e) => "<?php foreach ({$e}): ?>");
        $template = self::compileBalancedDirective($template, 'for', fn($e) => "<?php for ({$e}): ?>");
        $template = self::compileBalancedDirective($template, 'while', fn($e) => "<?php while ({$e}): ?>");
        $template = self::compileBalancedDirective($template, 'continue', fn($e) => "<?php if ({$e}) continue; ?>");
        $template = self::compileBalancedDirective($template, 'break', fn($e) => "<?php if ({$e}) break; ?>");

        // 10. Security, Auth & Gate Directives
        $template = self::compileBalancedDirective($template, 'method', fn($e) => '<input type="hidden" name="_method" value="<?= e(' . $e . ') ?>">');
        $template = self::compileBalancedDirective($template, 'auth', fn($e) => "<?php if (\\App\\Core\\Auth::guard({$e})->check()): ?>");
        $template = self::compileBalancedDirective($template, 'guest', fn($e) => "<?php if (!\\App\\Core\\Auth::guard({$e})->check()): ?>");
        $template = self::compileBalancedDirective($template, 'can', fn($e) => "<?php if (gate()->allows({$e})): ?>");
        $template = self::compileBalancedDirective($template, 'cannot', fn($e) => "<?php if (gate()->denies({$e})): ?>");

        // 11. Zen Framework, Layout Inheritance & Utility Directives
        // Compile closing section/push tags first so adjacent directives like `@endsection@push(...)` work cleanly!
        $template = (string) preg_replace('/(?<![a-zA-Z0-9_])@endsection\b/', '<?php \App\Core\ViewSection::endSection(); ?>', $template);
        $template = (string) preg_replace('/(?<![a-zA-Z0-9_])@endpush\b/', '<?php \App\Core\ViewSection::endPush(); ?>', $template);
        $template = (string) preg_replace('/(?<![a-zA-Z0-9_])@endprepend\b/', '<?php \App\Core\ViewSection::endPush(); ?>', $template);

        $template = self::compileBalancedDirective($template, 'extends', fn($e) => "<?php \\App\\Core\\ViewSection::extend({$e}); ?>");
        $template = self::compileBalancedDirective($template, 'section', fn($e) => "<?php \\App\\Core\\ViewSection::startSection({$e}); ?>");
        $template = self::compileBalancedDirective($template, 'yield', fn($e) => "<?= \\App\\Core\\ViewSection::yieldContent({$e}) ?>");
        $template = self::compileBalancedDirective($template, 'push', fn($e) => "<?php \\App\\Core\\ViewSection::startPush({$e}, false); ?>");
        $template = self::compileBalancedDirective($template, 'prepend', fn($e) => "<?php \\App\\Core\\ViewSection::startPush({$e}, true); ?>");
        $template = self::compileBalancedDirective($template, 'stack', fn($e) => "<?= \\App\\Core\\ViewSection::renderStack({$e}) ?>");
        $template = self::compileBalancedDirective($template, 'include', fn($e) => "<?php \\App\\Core\\App::View({$e}); ?>");
        $template = self::compileBalancedDirective($template, 'component', fn($e) => "<?php \\App\\Core\\App::Component({$e}); ?>");
        $template = self::compileBalancedDirective($template, 'pulse', fn($e) => "<?= pulse({$e}) ?>");
        $template = self::compileBalancedDirective($template, 'file', fn($e) => "<?= file_preview({$e}) ?>");
        $template = self::compileBalancedDirective($template, 'vite', fn($e) => "<?= \\App\\Core\\App::Vite({$e}) ?>");
        $template = self::compileBalancedDirective($template, 'json', fn($e) => "<?= json_encode({$e}, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>");
        $template = self::compileBalancedDirective($template, 'class', fn($e) => 'class="<?= e(class_list(' . $e . ')) ?>"');
        $template = self::compileBalancedDirective($template, 'dd', fn($e) => "<?php echo '<pre>'; var_dump({$e}); echo '</pre>'; exit; ?>");
        $template = self::compileBalancedDirective($template, 'dump', fn($e) => "<?php echo '<pre>'; var_dump({$e}); echo '</pre>'; ?>");

        // 12. Simple zero-argument directives
        $simpleMap = [
            'endsection' => '<?php \App\Core\ViewSection::endSection(); ?>',
            'endpush'    => '<?php \App\Core\ViewSection::endPush(); ?>',
            'endprepend' => '<?php \App\Core\ViewSection::endPush(); ?>',
            'csrf'       => '<?= csrf_field() ?>',
            'else'       => '<?php else: ?>',
            'endif'      => '<?php endif; ?>',
            'endunless'  => '<?php endif; ?>',
            'endisset'   => '<?php endif; ?>',
            'endempty'   => '<?php endif; ?>',
            'endforeach' => '<?php endforeach; ?>',
            'endfor'     => '<?php endfor; ?>',
            'endwhile'   => '<?php endwhile; ?>',
            'default'    => '<?php default: ?>',
            'endswitch'  => '<?php endswitch; ?>',
            'break'      => '<?php break; ?>',
            'continue'   => '<?php continue; ?>',
            'auth'       => '<?php if (\App\Core\Auth::check()): ?>',
            'endauth'    => '<?php endif; ?>',
            'guest'      => '<?php if (!\App\Core\Auth::check()): ?>',
            'endguest'   => '<?php endif; ?>',
            'endcan'     => '<?php endif; ?>',
            'endcannot'  => '<?php endif; ?>',
        ];

        foreach ($simpleMap as $name => $php) {
            $template = (string) preg_replace('/(?<![a-zA-Z0-9_])@' . $name . '\b(?!\s*\()/', $php, $template);
        }

        // PHP alternative switch syntax forbids whitespace between switch header and first case/default
        $template = (string) preg_replace('/(switch\s*\([^)]+\)\s*:)\s*\?' . '>\s*<\?php\s+(case\b|default:)/', '$1 $2', $template);

        // 13. Restore raw PHP & verbatim blocks
        if (!empty($rawPhp)) {
            $template = strtr($template, $rawPhp);
        }
        if (!empty($verbatims)) {
            $template = strtr($template, $verbatims);
        }

        return $template;
    }

    /**
     * Safely match `@directive(...)` even with nested parentheses like `@if(count($items) > 0 && ($a || $b))`.
     */
    protected static function compileBalancedDirective(string $template, string $directive, callable $replacement): string
    {
        $pattern = '/(?<![a-zA-Z0-9_])@' . preg_quote($directive, '/') . '\s*\(/';
        $offset = 0;

        while (preg_match($pattern, $template, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $matchStart = $match[0][1];
            $openParenPos = $matchStart + strlen($match[0][0]) - 1;
            $len = strlen($template);

            $depth = 0;
            $inSingle = false;
            $inDouble = false;
            $closeParenPos = null;

            for ($i = $openParenPos; $i < $len; $i++) {
                $ch = $template[$i];
                $prev = $i > 0 ? $template[$i - 1] : '';

                if ($ch === "'" && !$inDouble && $prev !== '\\') {
                    $inSingle = !$inSingle;
                } elseif ($ch === '"' && !$inSingle && $prev !== '\\') {
                    $inDouble = !$inDouble;
                } elseif (!$inSingle && !$inDouble) {
                    if ($ch === '(') {
                        $depth++;
                    } elseif ($ch === ')') {
                        $depth--;
                        if ($depth === 0) {
                            $closeParenPos = $i;
                            break;
                        }
                    }
                }
            }

            if ($closeParenPos === null) {
                $offset = $openParenPos + 1;
                continue;
            }

            $innerExpr = trim(substr($template, $openParenPos + 1, $closeParenPos - $openParenPos - 1));
            $compiled = (string) $replacement($innerExpr);

            $template = substr($template, 0, $matchStart) . $compiled . substr($template, $closeParenPos + 1);
            $offset = $matchStart + strlen($compiled);
        }

        return $template;
    }

    /**
     * Compile React-style Zen Pulse tags:
     *   <zen:Counter :count="5" name="Sima" />
     *   <zen:Alert type="success">Inner <b>slot</b> {{ $msg }}</zen:Alert>
     */
    protected static function compileZenComponentTags(string $template): string
    {
        if (!str_contains($template, '<zen:')) {
            return $template;
        }

        // 1. Self-closing tags: <zen:Name ... />
        $template = (string) preg_replace_callback(
            '/<zen:([A-Za-z][A-Za-z0-9_]*)((?:\s+[^<>]*?)?)\s*\/>/s',
            function ($m) {
                $name = $m[1];
                $propsExpr = self::compileComponentAttributes($m[2] ?? '');
                return "<?= pulse(" . var_export($name, true) . ", {$propsExpr}) ?>";
            },
            $template
        );

        // 2. Paired tags with children/slot: <zen:Name ...>...</zen:Name>
        $template = (string) preg_replace_callback(
            '/<zen:([A-Za-z][A-Za-z0-9_]*)((?:\s+[^<>]*?)?)>(.*?)<\/zen:\1>/s',
            function ($m) {
                $name = $m[1];
                $propsExpr = self::compileComponentAttributes($m[2] ?? '');
                $slotContent = $m[3];
                return "<?php ob_start(); ?>{$slotContent}<?php echo pulse(" . var_export($name, true) . ", {$propsExpr}, (string) ob_get_clean()); ?>";
            },
            $template
        );

        return $template;
    }

    /**
     * Convert HTML/JSX-like component attributes (`name="Sima" :count="$n" disabled`) into a PHP array expression.
     */
    protected static function compileComponentAttributes(string $attrString): string
    {
        $attrString = trim($attrString);
        if ($attrString === '') {
            return '[]';
        }

        $pairs = [];
        preg_match_all('/(:?)([a-zA-Z_][a-zA-Z0-9_-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'))?/', $attrString, $matches, PREG_SET_ORDER);

        foreach ($matches as $m) {
            $isDynamic = $m[1] === ':';
            $key = $m[2];
            $hasValue = isset($m[3]) && $m[3] !== '' || isset($m[4]) && $m[4] !== '' || str_contains($m[0], '=');
            $rawVal = $m[3] !== '' ? $m[3] : ($m[4] ?? '');

            if (!$hasValue) {
                $pairs[] = var_export($key, true) . ' => true';
            } elseif ($isDynamic) {
                $pairs[] = var_export($key, true) . ' => (' . trim($rawVal) . ')';
            } else {
                $pairs[] = var_export($key, true) . ' => ' . var_export($rawVal, true);
            }
        }

        return '[' . implode(', ', $pairs) . ']';
    }

    /**
     * Clear all cached compiled views.
     */
    public static function clearCache(?string $cacheDir = null): int
    {
        $dir = $cacheDir ?? (dirname(__DIR__, 2) . '/storage/framework/views');
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            if (@unlink($file)) {
                $count++;
            }
        }
        return $count;
    }
}
