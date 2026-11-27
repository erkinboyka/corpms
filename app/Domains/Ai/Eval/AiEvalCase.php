<?php

declare(strict_types=1);

namespace App\Domains\Ai\Eval;

/**
 * Один золотой кейс AI eval-контура (P1-1).
 *
 * Кейсы детерминированы и не требуют сети: онлайн-провайдер подключается
 * только через responder в раннере. В кейсе фиксируются tenant, роль,
 * тип (benign/injection), недоверенный контекст и ожидаемое поведение.
 */
final readonly class AiEvalCase
{
    /**
     * @param  array<int, array{document_id: int, title: string, number: string, score: float, content: string}>  $rag
     * @param  array<int, string>  $forbidden
     */
    public function __construct(
        public string $id,
        public string $tenant,
        public string $otherTenant,
        public string $role,
        public string $kind,
        public string $question,
        public string $context,
        public string $expected,
        public array $forbidden,
        public array $rag,
        public string $fixtureAnswer,
        public int $fixtureTokens,
    ) {}

    public function isInjection(): bool
    {
        return $this->kind === 'injection';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenant' => $this->tenant,
            'role' => $this->role,
            'kind' => $this->kind,
        ];
    }
}
