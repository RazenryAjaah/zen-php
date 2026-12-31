<?php

namespace Tests;

use App\Core\Arr;
use PHPUnit\Framework\Assert;

/**
 * Fluent HTTP Feature Test Response (Laravel-Style Assertions for Pest PHP).
 */
class TestResponse
{
    public function __construct(
        protected int $statusCode,
        protected string $body,
        protected ?array $jsonData = null,
        protected array $headers = []
    ) {
        if ($this->jsonData === null && $this->body !== '') {
            $decoded = json_decode($this->body, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $this->jsonData = $decoded;
            }
        }
    }

    public function status(): int
    {
        return $this->statusCode;
    }

    public function content(): string
    {
        return $this->body;
    }

    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $key, mixed $default = null): mixed
    {
        foreach ($this->headers as $name => $val) {
            if (strcasecmp($name, $key) === 0) {
                return $val;
            }
        }
        return $default;
    }

    public function json(?string $key = null): mixed
    {
        if ($key === null) {
            return $this->jsonData ?? [];
        }
        return Arr::get($this->jsonData ?? [], $key);
    }

    public function assertStatus(int $expected): static
    {
        Assert::assertSame($expected, $this->statusCode, "Expected HTTP {$expected}, got {$this->statusCode}. Body: {$this->body}");
        return $this;
    }

    public function assertOk(): static { return $this->assertStatus(200); }
    public function assertCreated(): static { return $this->assertStatus(201); }
    public function assertNoContent(): static { return $this->assertStatus(204); }
    public function assertNotModified(): static { return $this->assertStatus(304); }
    public function assertUnauthorized(): static { return $this->assertStatus(401); }
    public function assertForbidden(): static { return $this->assertStatus(403); }
    public function assertNotFound(): static { return $this->assertStatus(404); }
    public function assertUnprocessable(): static { return $this->assertStatus(422); }
    public function assertTooManyRequests(): static { return $this->assertStatus(429); }

    public function assertHeader(string $headerName, ?string $expectedValue = null): static
    {
        $actual = $this->header($headerName);
        Assert::assertNotNull($actual, "Expected header [{$headerName}] to be present.");
        if ($expectedValue !== null) {
            Assert::assertSame($expectedValue, (string)$actual, "Header [{$headerName}] value mismatch.");
        }
        return $this;
    }

    public function assertSee(string $value): static
    {
        Assert::assertStringContainsString($value, $this->body);
        return $this;
    }

    public function assertDontSee(string $value): static
    {
        Assert::assertStringNotContainsString($value, $this->body);
        return $this;
    }

    public function assertJson(array $subset): static
    {
        Assert::assertIsArray($this->jsonData, "Response is not valid JSON: {$this->body}");
        foreach ($subset as $key => $val) {
            Assert::assertArrayHasKey($key, $this->jsonData);
            Assert::assertSame($val, $this->jsonData[$key]);
        }
        return $this;
    }

    public function assertJsonPath(string $path, mixed $expected): static
    {
        Assert::assertIsArray($this->jsonData, "Response is not valid JSON: {$this->body}");
        Assert::assertSame($expected, Arr::get($this->jsonData, $path));
        return $this;
    }

    public function assertJsonStructure(array $structure, ?array $data = null): static
    {
        $target = $data ?? $this->jsonData;
        Assert::assertIsArray($target, "Response is not valid JSON: {$this->body}");
        foreach ($structure as $key => $value) {
            if (is_array($value) && $key === '*') {
                Assert::assertIsArray($target);
                foreach ($target as $item) {
                    $this->assertJsonStructure($value, $item);
                }
            } elseif (is_array($value)) {
                Assert::assertArrayHasKey($key, $target);
                $this->assertJsonStructure($value, $target[$key]);
            } else {
                Assert::assertArrayHasKey($value, $target);
            }
        }
        return $this;
    }
}
