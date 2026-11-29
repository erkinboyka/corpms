<?php

declare(strict_types=1);

namespace App\Domains\Ai\Eval;

/**
 * Один кейс retrieval-оценки RAG-01.
 *
 * expectedKey — ключ эталонного документа внутри фикстуры tenant
 * (например, `A:leave`). null означает negative-кейс: посторонний маркер
 * другого tenant не должен вернуть вообще никаких фрагментов.
 */
final readonly class RagRetrievalCase
{
    public function __construct(
        public string $id,
        public string $tenant,
        public string $question,
        public ?string $expectedKey,
        public string $forbiddenTenant,
    ) {}
}
