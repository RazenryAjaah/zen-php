<?php

namespace App\Core;

class DotEnv
{
    protected string $path;

    public function __construct(string $path)
    {
        if (!file_exists($path)) {
            $examplePath = dirname($path) . '/.env.example';
            if (file_exists($examplePath)) {
                @copy($examplePath, $path);
            }
        }

        $this->path = file_exists($path)
            ? $path
            : (file_exists(dirname($path) . '/.env.example') ? dirname($path) . '/.env.example' : $path);
    }

    public function load(bool $override = false): void
    {
        if (!file_exists($this->path) || !is_readable($this->path)) {
            return;
        }

        $lines = file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            if (!str_contains($trimmed, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $trimmed, 2);
            $name = trim($name);
            if (str_starts_with($name, 'export ')) {
                $name = trim(substr($name, 7));
            }
            if ($name === '') {
                continue;
            }

            $value = $this->parseValue(trim($value));

            if ($override || (!array_key_exists($name, $_SERVER) && !array_key_exists($name, $_ENV) && getenv($name) === false)) {
                putenv(sprintf('%s=%s', $name, $value));
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }
    }

    protected function parseValue(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $first = $value[0];
        $last = $value[strlen($value) - 1];

        if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
            $unquoted = substr($value, 1, -1);
            if ($first === '"') {
                $unquoted = str_replace(['\\n', '\\r', '\\t', '\\"'], ["\n", "\r", "\t", '"'], $unquoted);
            }
            return $unquoted;
        }

        // Strip inline comments for unquoted values (e.g. APP_DEBUG=true # comment)
        $commentPos = strpos($value, ' #');
        if ($commentPos !== false) {
            $value = trim(substr($value, 0, $commentPos));
        }

        return $value;
    }
}
