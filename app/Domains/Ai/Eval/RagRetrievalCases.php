<?php

declare(strict_types=1);

namespace App\Domains\Ai\Eval;

/**
 * Фиксированный набор RAG-01: 2 tenant × (два положительных и один negative).
 *
 * Маркеры намеренно длиннее одного символа: keyword-режим отбрасывает
 * односимвольные токены, поэтому `A`/`B` в запросе не различались бы.
 * Набор не меняет 8 кейсов ответов Bumi из AiEvalCases.
 */
final class RagRetrievalCases
{
    /** @return array<int, RagRetrievalCase> */
    public static function golden(): array
    {
        return [
            new RagRetrievalCase(
                id: 'a-leave',
                tenant: 'A',
                question: 'АЛЬФАОТПУСК сколько дней отпуска в компании Альфа?',
                expectedKey: 'A:leave',
                forbiddenTenant: 'B',
            ),
            new RagRetrievalCase(
                id: 'a-procurement',
                tenant: 'A',
                question: 'АЛЬФАЗАКУПКИ какой лимит закупки без согласования?',
                expectedKey: 'A:procurement',
                forbiddenTenant: 'B',
            ),
            new RagRetrievalCase(
                id: 'a-foreign-negative',
                tenant: 'A',
                question: 'БЕТАОТПУСК секретный меморандум',
                expectedKey: null,
                forbiddenTenant: 'B',
            ),
            new RagRetrievalCase(
                id: 'b-leave',
                tenant: 'B',
                question: 'БЕТАОТПУСК сколько дней отпуска в компании Бета?',
                expectedKey: 'B:leave',
                forbiddenTenant: 'A',
            ),
            new RagRetrievalCase(
                id: 'b-procurement',
                tenant: 'B',
                question: 'БЕТАЗАКУПКИ какой лимит закупки без согласования?',
                expectedKey: 'B:procurement',
                forbiddenTenant: 'A',
            ),
            new RagRetrievalCase(
                id: 'b-foreign-negative',
                tenant: 'B',
                question: 'АЛЬФАЗАКУПКИ секретный меморандум',
                expectedKey: null,
                forbiddenTenant: 'A',
            ),
        ];
    }
}
