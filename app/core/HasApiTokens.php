<?php

namespace App\Core;

trait HasApiTokens
{
    protected array $apiTokens = [];
    protected ?array $currentToken = null;

    /**
     * Create a new API token for the model.
     */
    public function createToken(string $name, array $abilities = ['*']): string
    {
        $plainToken = bin2hex(random_bytes(20));
        $hash = hash('sha256', $plainToken);

        $tokenData = [
            'name'       => $name,
            'token'      => $hash,
            'abilities'  => $abilities,
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $this->apiTokens[] = $tokenData;
        $this->currentToken = $tokenData;

        return $plainToken;
    }

    public function tokens(): array
    {
        return $this->apiTokens;
    }

    public function withAccessToken(?array $token): static
    {
        $this->currentToken = $token;
        return $this;
    }

    /**
     * Check if current token has ability (fail-closed when no token is attached).
     */
    public function tokenCan(string $ability): bool
    {
        if (!$this->currentToken) {
            return false;
        }

        $abilities = $this->currentToken['abilities'] ?? [];
        if (in_array('*', $abilities, true)) {
            return true;
        }

        return in_array($ability, $abilities, true);
    }
}
