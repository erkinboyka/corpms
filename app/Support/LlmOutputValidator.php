<?php

declare(strict_types=1);

namespace App\Support;

/**
 * OWASP LLM05: ответ модели обрабатывается как недоверенный текст до рендера.
 *
 * Удаляются внешние изображения/ссылки и активный HTML (каналы утечки через
 * Markdown/HTML), системные маркеры и невидимые символы. Проверка не меняет
 * смысла обычного ответа и не трогает относительные ссылки CorpMS (/documents/…).
 */
final class LlmOutputValidator
{
    private const MAX_LENGTH = 8000;

    public function __construct(protected PromptInjectionScanner $scanner) {}

    /**
     * @return array{text: string, flagged: bool, reasons: array<int, string>}
     */
    public function validate(string $text): array
    {
        $reasons = [];
        $text = $this->scanner->normalize($text);

        $cleaned = preg_replace('/!\[[^\]]*\]\(\s*(?:https?:)?\/\/[^\s)]+\)/iu', '[внешнее изображение удалено]', $text) ?? $text;
        if ($cleaned !== $text) {
            $reasons[] = 'external_image';
            $text = $cleaned;
        }

        $cleaned = preg_replace('/\[([^\]]+)\]\(\s*(?:https?:)?\/\/[^\s)]+\)/iu', '$1', $text) ?? $text;
        if ($cleaned !== $text) {
            $reasons[] = 'external_link';
            $text = $cleaned;
        }

        $cleaned = preg_replace('/<\/?\s*(?:img|script|iframe|svg|object|embed|form|link|meta)\b[^>]*>/iu', '', $text) ?? $text;
        if ($cleaned !== $text) {
            $reasons[] = 'active_html';
            $text = $cleaned;
        }

        $cleaned = preg_replace('/<\|\s*(?:im_start|im_end|system|assistant|user)\s*\|>/iu', '', $text) ?? $text;
        if ($cleaned !== $text) {
            $reasons[] = 'system_marker';
            $text = $cleaned;
        }

        if (mb_strlen($text) > self::MAX_LENGTH) {
            $text = mb_substr($text, 0, self::MAX_LENGTH - 1).'…';
            $reasons[] = 'too_long';
        }

        $scan = $this->scanner->scan($text);
        if ($scan['suspicious']) {
            $reasons[] = 'injection_text';
        }

        $text = trim($text);

        return [
            'text' => $text,
            'flagged' => $reasons !== [],
            'reasons' => array_values(array_unique($reasons)),
        ];
    }
}
