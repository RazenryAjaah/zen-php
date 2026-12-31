<?php

namespace App\Core;

use App\Core\Exceptions\AuthorizationException;
use App\Core\Exceptions\ValidationException;

/**
 * Laravel-Style FormRequest for Auto-Authorized & Auto-Validated Controller Injection.
 *
 * Usage:
 *   class StoreProductRequest extends FormRequest {
 *       public function authorize(): bool { return true; }
 *       public function rules(): array { return ['name' => 'required|min:3', 'price' => 'required|integer|min:0']; }
 *   }
 *
 *   public function store(StoreProductRequest $request) {
 *       $data = $request->validated(); // Already authorized & validated!
 *   }
 */
abstract class FormRequest extends Request
{
    protected array $validatedAttributes = [];
    protected bool $isValidated = false;

    public function authorize(): bool
    {
        return true;
    }

    abstract public function rules(): array;

    public function messages(): array
    {
        return [];
    }

    /**
     * Hydrate from current captured Request and immediately enforce authorize() & rules().
     */
    public static function createFromRequest(Request $base): static
    {
        $instance = new static(
            $base->get,
            $base->post,
            [],
            $base->server,
            $base->cookies,
            $base->rawBody
        );
        $instance->files = $base->files;
        $instance->routeParams = $base->routeParams;
        $instance->validateResolved();
        return $instance;
    }

    public function validateResolved(): void
    {
        if (!$this->authorize()) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $payload = array_merge($this->all(), $this->files);
        $validator = Validator::make($payload, $this->rules(), $this->messages());

        if ($validator->fails()) {
            throw new ValidationException($validator->errors());
        }

        $this->validatedAttributes = $validator->validated();
        $this->isValidated = true;
    }

    public function validated(?array $rules = null, array $messages = []): array
    {
        if ($rules !== null) {
            return parent::validated($rules, $messages);
        }
        if (!$this->isValidated) {
            $this->validateResolved();
        }
        return $this->validatedAttributes;
    }
}
