<?php

declare(strict_types=1);

namespace App\Domains\Ai\DTO;

/** Результат серверной policy-проверки до показа или вызова AI-инструмента. */
final readonly class AiToolPolicyDecision
{
    public function __construct(
        public bool $allowed,
        public string $reason,
        public bool $requiresConfirmation = false,
        public bool $requiresMfa = false,
    ) {}

    public static function allow(bool $requiresConfirmation = false, bool $requiresMfa = false): self
    {
        return new self(true, 'allowed', $requiresConfirmation, $requiresMfa);
    }

    public static function deny(string $reason): self
    {
        return new self(false, $reason);
    }
}
