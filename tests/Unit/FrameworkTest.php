<?php

use App\Core\App;
use App\Core\Cache;
use App\Core\Collection;
use App\Core\Gate;
use App\Models\User;

test('zen php framework core functions and helpers operate properly', function () {
    expect(function_exists('view'))->toBeTrue();
    expect(function_exists('react'))->toBeTrue();
    expect(function_exists('inertia'))->toBeTrue();
    expect(function_exists('gate'))->toBeTrue();
    expect(function_exists('authorize'))->toBeTrue();
    expect(function_exists('jsonResponse'))->toBeTrue();
});

test('cache engine put, get, and forget operations work', function () {
    Cache::put('framework_key', 'zen_value', 10);
    expect(Cache::get('framework_key'))->toBe('zen_value');
    Cache::forget('framework_key');
    expect(Cache::get('framework_key'))->toBeNull();
});

test('collection pipeline map, filter, and json conversion work', function () {
    $col = new Collection([1, 2, 3, 4, 5]);
    $filtered = $col->filter(fn($n) => $n > 2)->map(fn($n) => $n * 2)->values();
    expect($filtered->toArray())->toBe([6, 8, 10]);
});

test('gate authorization defines and evaluates permissions correctly', function () {
    Gate::define('edit-settings', function ($user) {
        return ($user['role'] ?? '') === 'admin';
    });

    expect(Gate::forUser(['role' => 'admin'])->allows('edit-settings'))->toBeTrue();
    expect(Gate::forUser(['role' => 'member'])->allows('edit-settings'))->toBeFalse();
});

test('model static factory DX method generates model instances', function () {
    $factory = User::factory();
    expect($factory)->toBeInstanceOf(\App\Core\Factory::class);
    expect($factory->fakeName())->toBeString();
    expect($factory->fakeEmail())->toBeString();

    $user = $factory->state(['role' => 'admin'])->make(['name' => 'Custom Name']);
    expect($user->role)->toBe('admin');
    expect($user->name)->toBe('Custom Name');
});

test('factory supports magic faker calls, callable states, and closure attributes', function () {
    $factory = User::factory();
    
    // Magic call with unpacking array_values safety
    expect($factory->text(5))->toBeString();

    $user = $factory
        ->state(fn($attrs) => ['role' => 'superadmin'])
        ->make([
            'email' => fn($attrs) => 'test@zen.dev'
        ]);

    expect($user->role)->toBe('superadmin');
    expect($user->email)->toBe('test@zen.dev');
});

test('str utility functions generate slugs, uuids, and string mutations', function () {
    expect(\App\Core\Str::slug('Zen Framework v10 Major Release!'))->toBe('zen-framework-v10-major-release');
    expect(strlen(\App\Core\Str::uuid()))->toBe(36);
    expect(strlen(\App\Core\Str::random(24)))->toBe(24);
    expect(\App\Core\Str::contains('hello world', ['world']))->toBeTrue();
    expect(\App\Core\Str::kebab('CamelCaseString'))->toBe('camel-case-string');
    expect(\App\Core\Str::snake('CamelCaseString'))->toBe('camel_case_string');
});

test('arr utility functions manipulate nested arrays properly', function () {
    $data = ['user' => ['profile' => ['name' => 'Alice', 'role' => 'admin']]];
    expect(\App\Core\Arr::get($data, 'user.profile.name'))->toBe('Alice');
    expect(\App\Core\Arr::has($data, 'user.profile.role'))->toBeTrue();
    
    $filtered = \App\Core\Arr::only(['a' => 1, 'b' => 2, 'c' => 3], ['a', 'c']);
    expect($filtered)->toBe(['a' => 1, 'c' => 3]);

    $flattened = \App\Core\Arr::flatten([1, [2, 3], [4, [5, 6]]]);
    expect($flattened)->toBe([1, 2, 3, 4, 5, 6]);
});

test('model hidden and visible attributes filter serialization', function () {
    $anonModel = new class(['id' => 1, 'name' => 'Secret', 'password' => 'hashed_pass']) extends \App\Core\Model {
        protected $hidden = ['password'];
    };

    $array = $anonModel->toArray();
    expect($array)->toHaveKey('name');
    expect($array)->not()->toHaveKey('password');
});


