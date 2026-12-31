<?php

namespace App\Core;

use App\Core\Exceptions\ValidationException;
use Database\Database;

/**
 * Zen PHP Comprehensive Validator (25+ Rules, Nested Dot/Wildcard Support, Custom Messages)
 */
class Validator
{
    protected array $data;
    protected array $rules;
    protected array $messages;
    protected array $errors = [];
    protected array $validatedData = [];

    public function __construct(array $data, array $rules, array $messages = [])
    {
        $this->data = $data;
        $this->rules = $rules;
        $this->messages = $messages;
    }

    public static function make(array $data, array $rules, array $messages = []): self
    {
        $validator = new static($data, $rules, $messages);
        $validator->validate();
        return $validator;
    }

    /**
     * Expand wildcard rules like `items.*.price` into concrete dot paths (`items.0.price`, `items.1.price`).
     */
    protected function expandRules(): array
    {
        $expanded = [];
        foreach ($this->rules as $field => $ruleDef) {
            if (!str_contains($field, '.*')) {
                $expanded[$field] = $ruleDef;
                continue;
            }

            [$prefix, $rest] = explode('.*', $field, 2);
            $rest = ltrim($rest, '.');
            $target = Arr::get($this->data, $prefix, []);
            if (is_array($target)) {
                foreach (array_keys($target) as $idx) {
                    $concrete = $rest !== '' ? "{$prefix}.{$idx}.{$rest}" : "{$prefix}.{$idx}";
                    $expanded[$concrete] = $ruleDef;
                }
            }
        }
        return $expanded;
    }

    public function validate(): bool
    {
        $this->errors = [];
        $this->validatedData = [];

        foreach ($this->expandRules() as $field => $ruleString) {
            $exists = Arr::has($this->data, $field);
            $value = Arr::get($this->data, $field);
            $rules = is_array($ruleString) ? $ruleString : explode('|', (string)$ruleString);

            $isNullable = in_array('nullable', $rules, true);
            $isSometimes = in_array('sometimes', $rules, true);
            $isBail = in_array('bail', $rules, true);

            if ($isSometimes && !$exists) {
                continue;
            }

            $isEmpty = ($value === null || $value === '' || (is_array($value) && empty($value)));
            if ($isNullable && $isEmpty) {
                if ($exists) {
                    Arr::set($this->validatedData, $field, $value);
                }
                continue;
            }

            $fieldFailed = false;
            foreach ($rules as $rule) {
                if (is_callable($rule)) {
                    $fail = function (string $msg) use ($field, &$fieldFailed) {
                        $this->addError($field, $msg);
                        $fieldFailed = true;
                    };
                    $rule($field, $value, $fail);
                    if ($isBail && $fieldFailed) break;
                    continue;
                }

                $rule = trim((string)$rule);
                if ($rule === '' || in_array($rule, ['nullable', 'sometimes', 'bail'], true)) {
                    continue;
                }

                $ruleName = $rule;
                $ruleParam = null;
                if (str_contains($rule, ':')) {
                    [$ruleName, $ruleParam] = explode(':', $rule, 2);
                }

                $errorMsg = $this->checkRule($field, $value, $ruleName, $ruleParam, $isEmpty);
                if ($errorMsg !== null) {
                    $custom = $this->messages["{$field}.{$ruleName}"] ?? $this->messages[$ruleName] ?? null;
                    $this->addError($field, $custom ?? $errorMsg);
                    $fieldFailed = true;
                    if ($isBail) {
                        break;
                    }
                }
            }

            if (!$fieldFailed && $exists) {
                Arr::set($this->validatedData, $field, $value);
            }
        }

        return empty($this->errors);
    }

    protected function checkRule(string $field, mixed $value, string $ruleName, ?string $param, bool $isEmpty): ?string
    {
        if ($ruleName === 'required') {
            return $isEmpty ? "Field '{$field}' is required." : null;
        }

        // Non-required rules pass silently when value is empty (unless required is also specified)
        if ($isEmpty && !in_array($ruleName, ['confirmed', 'same', 'different'], true)) {
            return null;
        }

        switch ($ruleName) {
            case 'string':
                return is_string($value) ? null : "Field '{$field}' must be a string.";

            case 'int':
            case 'integer':
                return filter_var($value, FILTER_VALIDATE_INT) !== false
                    ? null
                    : "Field '{$field}' must be an integer.";

            case 'numeric':
                return is_numeric($value) ? null : "Field '{$field}' must be numeric.";

            case 'bool':
            case 'boolean':
                return in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true)
                    ? null
                    : "Field '{$field}' must be a boolean.";

            case 'array':
                return is_array($value) ? null : "Field '{$field}' must be an array.";

            case 'email':
                return filter_var($value, FILTER_VALIDATE_EMAIL) !== false
                    ? null
                    : "Field '{$field}' must be a valid email address.";

            case 'url':
                return filter_var($value, FILTER_VALIDATE_URL) !== false
                    ? null
                    : "Field '{$field}' must be a valid URL.";

            case 'ip':
                return filter_var($value, FILTER_VALIDATE_IP) !== false
                    ? null
                    : "Field '{$field}' must be a valid IP address.";

            case 'uuid':
                return (is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value))
                    ? null
                    : "Field '{$field}' must be a valid UUID.";

            case 'alpha':
                return (is_string($value) && preg_match('/^[\pL\pM]+$/u', $value))
                    ? null
                    : "Field '{$field}' may only contain letters.";

            case 'alpha_num':
                return (is_string($value) && preg_match('/^[\pL\pM\pN]+$/u', $value))
                    ? null
                    : "Field '{$field}' may only contain letters and numbers.";

            case 'date':
                return (is_string($value) && strtotime($value) !== false)
                    ? null
                    : "Field '{$field}' is not a valid date.";

            case 'min':
                $min = (float)$param;
                if (is_array($value)) {
                    return count($value) >= $min ? null : "Field '{$field}' must have at least {$param} items.";
                }
                if (is_int($value) || is_float($value)) {
                    return $value >= $min ? null : "Field '{$field}' must be at least {$param}.";
                }
                return mb_strlen((string)$value) >= $min
                    ? null
                    : "Field '{$field}' must be at least {$param} characters.";

            case 'max':
                $max = (float)$param;
                if (is_array($value)) {
                    return count($value) <= $max ? null : "Field '{$field}' may not have more than {$param} items.";
                }
                if (is_int($value) || is_float($value)) {
                    return $value <= $max ? null : "Field '{$field}' may not be greater than {$param}.";
                }
                return mb_strlen((string)$value) <= $max
                    ? null
                    : "Field '{$field}' may not be greater than {$param} characters.";

            case 'between':
                [$min, $max] = array_pad(explode(',', (string)$param, 2), 2, 0);
                $size = is_array($value) ? count($value) : (is_numeric($value) && !is_string($value) ? $value : mb_strlen((string)$value));
                return ($size >= (float)$min && $size <= (float)$max)
                    ? null
                    : "Field '{$field}' must be between {$min} and {$max}.";

            case 'size':
                $expected = (int)$param;
                $actual = is_array($value) ? count($value) : mb_strlen((string)$value);
                return $actual === $expected ? null : "Field '{$field}' must be size {$expected}.";

            case 'in':
                $allowed = array_map('trim', explode(',', (string)$param));
                return in_array((string)$value, $allowed, true)
                    ? null
                    : "Field '{$field}' must be one of: " . implode(', ', $allowed) . '.';

            case 'not_in':
                $disallowed = array_map('trim', explode(',', (string)$param));
                return !in_array((string)$value, $disallowed, true)
                    ? null
                    : "Selected '{$field}' is invalid.";

            case 'confirmed':
                $conf = Arr::get($this->data, "{$field}_confirmation");
                return ($value === $conf) ? null : "Field '{$field}' confirmation does not match.";

            case 'same':
                $other = Arr::get($this->data, (string)$param);
                return ($value === $other) ? null : "Field '{$field}' must match '{$param}'.";

            case 'different':
                $other = Arr::get($this->data, (string)$param);
                return ($value !== $other) ? null : "Field '{$field}' must be different from '{$param}'.";

            case 'regex':
                return (is_string($value) && @preg_match((string)$param, $value) === 1)
                    ? null
                    : "Field '{$field}' format is invalid.";

            case 'unique':
                // Format: unique:table,column[,exceptId[,idColumn]]
                if ($param) {
                    $parts = array_map('trim', explode(',', $param));
                    $table = $parts[0] ?? '';
                    $column = $parts[1] ?? $field;
                    $exceptId = $parts[2] ?? null;
                    $idCol = $parts[3] ?? 'id';

                    $db = (new Database())->table($table)->where($column, '=', $value);
                    if ($exceptId !== null && $exceptId !== '' && strtolower($exceptId) !== 'null') {
                        $db->where($idCol, '!=', $exceptId);
                    }
                    if ($db->first()) {
                        return "Field '{$field}' has already been taken.";
                    }
                }
                return null;

            case 'exists':
                if ($param) {
                    $parts = array_map('trim', explode(',', $param));
                    $table = $parts[0] ?? '';
                    $column = $parts[1] ?? $field;
                    $exists = (new Database())->table($table)->where($column, '=', $value)->first();
                    if (!$exists) {
                        return "Selected '{$field}' does not exist.";
                    }
                }
                return null;

            case 'file':
                return ($value instanceof UploadedFile && $value->isValid())
                    ? null
                    : "Field '{$field}' must be a valid uploaded file.";

            case 'mimes':
                if ($value instanceof UploadedFile && $value->isValid()) {
                    $allowed = array_map(fn($e) => strtolower(trim($e)), explode(',', (string)$param));
                    if (!in_array($value->getClientOriginalExtension(), $allowed, true)) {
                        return "Field '{$field}' must be a file of type: " . implode(', ', $allowed) . '.';
                    }
                }
                return null;

            case 'max_size':
                if ($value instanceof UploadedFile && $value->isValid()) {
                    $maxBytes = ((int)$param) * 1024;
                    if ($value->getSize() > $maxBytes) {
                        return "Field '{$field}' may not be larger than {$param} KB.";
                    }
                }
                return null;
        }

        return null;
    }

    public function passes(): bool
    {
        return empty($this->errors);
    }

    public function fails(): bool
    {
        return !empty($this->errors);
    }

    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Return validated attributes or throw ValidationException (HTTP 422).
     */
    public function validated(): array
    {
        if ($this->fails()) {
            throw new ValidationException($this->errors);
        }
        return $this->validatedData;
    }

    protected function addError(string $field, string $message): void
    {
        $this->errors[$field][] = $message;
    }
}
