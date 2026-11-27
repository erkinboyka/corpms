<?php

declare(strict_types=1);

namespace App\Support;

/**
 * P0-1: аргументы AI-инструментов попадают в Audit Log только в безопасном виде.
 *
 * Схема инструмента задаёт whitelist полей: всё, что модель передала сверх неё,
 * в журнал не пишется. Значения дополнительно очищаются от PII и секретов —
 * AuditService маскирует только имена полей, но не содержимое свободного текста.
 */
final class AuditArgumentRedactor
{
    private const MAX_STRING = 120;

    private const MAX_ITEMS = 20;

    private const MAX_DEPTH = 2;

    /**
     * @param  array<int, string>  $allowedKeys  пустой массив = все ключи
     * @return array<string, mixed>
     */
    public function redact(mixed $args, array $allowedKeys = []): array
    {
        $source = is_array($args) ? $args : ['value' => $this->stringify($args)];
        $result = [];

        foreach ($source as $key => $value) {
            $name = is_string($key) ? $key : (string) $key;
            if ($allowedKeys !== [] && ! in_array($name, $allowedKeys, true)) {
                continue;
            }

            $result[$name] = $this->redactValue($value, 0);
        }

        return $result;
    }

    protected function redactValue(mixed $value, int $depth): mixed
    {
        if (is_string($value)) {
            return $this->redactString($value);
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_array($value) && $depth < self::MAX_DEPTH) {
            $items = [];
            foreach (array_slice($value, 0, self::MAX_ITEMS, true) as $key => $item) {
                $items[$key] = $this->redactValue($item, $depth + 1);
            }

            return $items;
        }

        return '[redacted]';
    }

    protected function redactString(string $value): string
    {
        $value = preg_replace('/[\w.+-]+@[\w.-]+\.[a-z]{2,}/iu', '[email]', $value) ?? $value;
        $value = preg_replace('/(?:\+?7|8)[\s\-()]*\d{3}[\s\-()]*\d{3}[\s\-()]*\d{2}[\s\-()]*\d{2}/', '[phone]', $value) ?? $value;
        $value = preg_replace('/(?i)\b(?:sk-|ghp_|xox[baprs]-|bearer\s+)[a-z0-9_-]+/', '[secret]', $value) ?? $value;
        $value = preg_replace('/\b\d{8,}\b/', '[number]', $value) ?? $value;

        return mb_strlen($value) > self::MAX_STRING
            ? mb_substr($value, 0, self::MAX_STRING).'…'
            : $value;
    }

    protected function stringify(mixed $value): string
    {
        if (is_object($value)) {
            return method_exists($value, '__toString') ? (string) $value : get_class($value);
        }

        return is_scalar($value) ? (string) $value : gettype($value);
    }
}
