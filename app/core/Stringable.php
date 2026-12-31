<?php

namespace App\Core;

class Stringable implements \Stringable
{
    public function __construct(protected string $value) {}

    public function slug(string $separator = '-'): static
    {
        return new static(Str::slug($this->value, $separator));
    }

    public function camel(): static
    {
        return new static(Str::camel($this->value));
    }

    public function studly(): static
    {
        return new static(Str::studly($this->value));
    }

    public function kebab(): static
    {
        return new static(Str::kebab($this->value));
    }

    public function snake(string $delimiter = '_'): static
    {
        return new static(Str::snake($this->value, $delimiter));
    }

    public function title(): static
    {
        return new static(Str::title($this->value));
    }

    public function headline(): static
    {
        return new static(Str::headline($this->value));
    }

    public function lower(): static
    {
        return new static(Str::lower($this->value));
    }

    public function upper(): static
    {
        return new static(Str::upper($this->value));
    }

    public function trim(string $characters = " \t\n\r\0\x0B"): static
    {
        return new static(trim($this->value, $characters));
    }

    public function limit(int $limit = 100, string $end = '...'): static
    {
        return new static(Str::limit($this->value, $limit, $end));
    }

    public function replace(string|array $search, string|array $replace): static
    {
        return new static(str_replace($search, $replace, $this->value));
    }

    public function append(string ...$values): static
    {
        return new static($this->value . implode('', $values));
    }

    public function prepend(string ...$values): static
    {
        return new static(implode('', $values) . $this->value);
    }

    public function contains(string|array $needles): bool
    {
        return Str::contains($this->value, $needles);
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
