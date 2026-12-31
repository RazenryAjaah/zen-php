<?php

namespace App\Core;

abstract class Factory
{
    protected string $model;
    protected int $count = 1;
    protected array $states = [];

    abstract public function definition(): array;

    public function count(int $count): static
    {
        $clone = clone $this;
        $clone->count = $count;
        return $clone;
    }

    public function state(array|callable $state): static
    {
        $clone = clone $this;
        $clone->states[] = $state;
        return $clone;
    }

    /**
     * Magic getter for $this->faker DX helper
     */
    public function __get(string $name): mixed
    {
        if ($name === 'faker') {
            return $this;
        }
        return null;
    }

    /**
     * Magic caller for $this->faker->name(), $this->faker->email() DX syntax
     */
    public function __call(string $method, array $arguments): mixed
    {
        $helperMethod = 'fake' . ucfirst($method);
        if (method_exists($this, $helperMethod)) {
            return $this->$helperMethod(...array_values($arguments));
        }
        throw new \BadMethodCallException("Method [{$method}] or [{$helperMethod}] does not exist on Factory.");
    }

    /**
     * Make instances without saving to database.
     */
    public function make(array|callable $attributes = []): mixed
    {
        $results = [];
        for ($i = 0; $i < $this->count; $i++) {
            $data = $this->getRawAttributes($attributes);
            $modelClass = $this->model ?? null;
            if (!$modelClass || !class_exists($modelClass)) {
                $results[] = $data;
            } else {
                $results[] = new $modelClass($data);
            }
        }

        return $this->count === 1 ? $results[0] : new Collection($results);
    }

    /**
     * Create instances and save to database.
     */
    public function create(array|callable $attributes = []): mixed
    {
        $results = [];
        for ($i = 0; $i < $this->count; $i++) {
            $data = $this->getRawAttributes($attributes);
            $modelClass = $this->model ?? null;

            if (!$modelClass || !class_exists($modelClass)) {
                $results[] = $data;
                continue;
            }

            if (method_exists($modelClass, 'create')) {
                $results[] = $modelClass::create($data);
            } else {
                $instance = new $modelClass($data);
                if (method_exists($instance, 'save')) {
                    $instance->save();
                }
                $results[] = $instance;
            }
        }

        return $this->count === 1 ? $results[0] : new Collection($results);
    }

    /**
     * Resolve factory definition, applied states, and override attributes.
     */
    protected function getRawAttributes(array|callable $attributes = []): array
    {
        $data = $this->definition();

        foreach ($this->resolveStates($data) as $state) {
            $data = array_merge($data, $state);
        }

        $override = is_callable($attributes) ? $attributes($data) : $attributes;
        $data = array_merge($data, $override);

        foreach ($data as $key => $value) {
            if ($value instanceof \Closure) {
                $data[$key] = $value($data);
            }
        }

        return $data;
    }

    protected function resolveStates(array $currentAttributes = []): array
    {
        $resolved = [];
        foreach ($this->states as $state) {
            if (is_callable($state)) {
                $resolved[] = $state($currentAttributes);
            } elseif (is_array($state)) {
                $resolved[] = $state;
            }
        }
        return $resolved;
    }

    // --- Built-in Developer Friendly Fake Generators ---

    public function fakeName(): string
    {
        $firsts = ['Alex', 'Jordan', 'Taylor', 'Morgan', 'Sam', 'Chris', 'Pat', 'Casey', 'Aria', 'Devin'];
        $lasts = ['Smith', 'Johnson', 'Williams', 'Brown', 'Jones', 'Miller', 'Davis', 'Wilson', 'Taylor'];
        return $firsts[array_rand($firsts)] . ' ' . $lasts[array_rand($lasts)];
    }

    public function fakeEmail(): string
    {
        $user = strtolower(str_replace(' ', '.', $this->fakeName())) . rand(100, 999);
        $domains = ['example.com', 'test.org', 'demo.net', 'zenphp.dev'];
        return $user . '@' . $domains[array_rand($domains)];
    }

    public function fakeText(int $words = 6): string
    {
        $pool = ['lorem', 'ipsum', 'dolor', 'sit', 'amet', 'consectetur', 'adipiscing', 'elit', 'zen', 'framework', 'reactive', 'fast', 'clean', 'modern', 'enterprise'];
        shuffle($pool);
        return ucfirst(implode(' ', array_slice($pool, 0, min($words, count($pool)))));
    }

    public function fakeNumber(int $min = 1, int $max = 1000): int
    {
        return rand($min, $max);
    }

    public function fakePrice(int $min = 10000, int $max = 1000000): int
    {
        return rand($min / 1000, $max / 1000) * 1000;
    }

    public function fakeBoolean(int $chanceOfTrue = 50): bool
    {
        return rand(1, 100) <= $chanceOfTrue;
    }

    public function fakePhoneNumber(): string
    {
        return '08' . rand(11, 99) . '-' . rand(1000, 9999) . '-' . rand(1000, 9999);
    }

    public function fakeAddress(): string
    {
        $streets = ['Jl. Sudirman', 'Jl. Gatot Subroto', 'Jl. Asia Afrika', 'Jl. Merdeka', 'Jl. Diponegoro'];
        return $streets[array_rand($streets)] . ' No. ' . rand(1, 150);
    }

    public function fakeUuid(): string
    {
        return sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
    }

    public function fakeDate(): string
    {
        return date('Y-m-d H:i:s', time() - rand(0, 30 * 86400));
    }
}

