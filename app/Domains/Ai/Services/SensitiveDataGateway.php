<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Ai\DTO\AiExecutionContext;

/**
 * Final outbound boundary before an external chat-completions provider.
 *
 * Encryption protects a transport channel but not data after a provider has
 * decrypted it. This gateway therefore removes common secrets and direct PII
 * from every message, including history, RAG and tool results.
 */
final class SensitiveDataGateway
{
    private const MAX_MESSAGE_CHARS = 12000;

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>|null Null means external LLM is not permitted.
     */
    public function prepare(array $messages, ?AiExecutionContext $context, array $provider = []): ?array
    {
        if (! $this->providerAllows($context, $provider)) {
            return null;
        }

        $tokens = [];
        $prepared = [];
        foreach ($messages as $message) {
            $copy = $message;
            if (is_string($copy['content'] ?? null)) {
                $copy['content'] = $this->redact((string) $copy['content'], $tokens);
            }
            $prepared[] = $copy;
        }

        return $prepared;
    }

    /** Redacted variant for database history and audit payloads. */
    public function redactForStorage(string $value): string
    {
        $tokens = [];

        return $this->redact($value, $tokens);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function redactPayload(array $payload): array
    {
        $tokens = [];

        return $this->redactValue($payload, $tokens, 0);
    }

    /** @param array<string, mixed> $provider */
    private function providerAllows(?AiExecutionContext $context, array $provider): bool
    {
        if ($context === null) {
            return true;
        }

        return $this->allowsClassification($context->dataClassificationCeiling, $provider);
    }

    /** @param array<string, mixed> $provider */
    public function allowsClassification(string $classification, array $provider): bool
    {
        $ceiling = is_string($provider['data_classification_ceiling'] ?? null)
            ? $provider['data_classification_ceiling']
            : 'internal';
        $ranks = ['public' => 0, 'internal' => 1, 'confidential' => 2, 'restricted' => 3];
        if (! isset($ranks[$classification], $ranks[$ceiling]) || $ranks[$classification] > $ranks[$ceiling]) {
            return false;
        }

        return $classification !== 'restricted' || (bool) ($provider['is_local'] ?? false);
    }

    /** @param array<string, array<string, string>> $tokens */
    private function redact(string $value, array &$tokens): string
    {
        $value = preg_replace_callback(
            '/(?i)\b(?:sk-[a-z0-9_-]{8,}|ghp_[a-z0-9]{8,}|xox[baprs]-[a-z0-9-]{8,}|bearer\s+[a-z0-9._~-]{8,}|api[_-]?key\s*[:=]\s*[^\s,;]+)/u',
            fn (array $match): string => $this->token('SECRET', $match[0], $tokens),
            $value,
        ) ?? $value;
        $value = preg_replace_callback(
            '/[\w.+-]+@[\w.-]+\.[a-z]{2,}/iu',
            fn (array $match): string => $this->token('EMAIL', $match[0], $tokens),
            $value,
        ) ?? $value;
        $value = preg_replace_callback(
            '/(?<!\d)\d{12,}(?!\d)/u',
            fn (array $match): string => $this->token('IDENTIFIER', $match[0], $tokens),
            $value,
        ) ?? $value;
        $value = preg_replace_callback(
            '/(?<!\d)(?:\+?\d[\s()\-]*){10,15}(?!\d)/u',
            fn (array $match): string => $this->token('PHONE', $match[0], $tokens),
            $value,
        ) ?? $value;

        return mb_strlen($value) > self::MAX_MESSAGE_CHARS
            ? mb_substr($value, 0, self::MAX_MESSAGE_CHARS).' [TRUNCATED]'
            : $value;
    }

    /** @param array<string, array<string, string>> $tokens */
    private function redactValue(mixed $value, array &$tokens, int $depth): mixed
    {
        if (is_string($value)) {
            return $this->redact($value, $tokens);
        }
        if (! is_array($value) || $depth >= 4) {
            return $value;
        }

        $redacted = [];
        foreach ($value as $key => $item) {
            $redacted[$key] = $this->redactValue($item, $tokens, $depth + 1);
        }

        return $redacted;
    }

    /** @param array<string, array<string, string>> $tokens */
    private function token(string $kind, string $value, array &$tokens): string
    {
        $normalized = mb_strtolower(trim($value));
        $tokens[$kind] ??= [];
        if (! isset($tokens[$kind][$normalized])) {
            $tokens[$kind][$normalized] = '['.$kind.'_'.(count($tokens[$kind]) + 1).']';
        }

        return $tokens[$kind][$normalized];
    }
}
