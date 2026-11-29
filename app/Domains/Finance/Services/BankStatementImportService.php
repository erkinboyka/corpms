<?php

declare(strict_types=1);

namespace App\Domains\Finance\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\FinAccount;
use App\Models\FinBankStatement;
use App\Models\User;
use App\Shared\Enums\FinBankStatementLineStatus;
use App\Shared\Enums\FinBankStatementStatus;
use App\Shared\Enums\FinDirection;
use App\Support\TenantGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * FIN-03: приватный импорт CSV-выписки. Импорт только сохраняет строки: он не
 * создаёт проводки и не меняет баланс. Повтор того же файла идемпотентен.
 */
final class BankStatementImportService
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    private const MAX_ROWS = 5000;

    private const REQUIRED_COLUMNS = ['date', 'amount', 'description'];

    private const OPTIONAL_COLUMNS = ['reference', 'counterparty', 'opening_balance', 'closing_balance'];

    public function __construct(protected AuditService $audit) {}

    /** Импорт выписки; повтор того же файла возвращает прежнюю запись. */
    public function import(int $companyId, FinAccount $account, UploadedFile $file, ?User $actor): FinBankStatement
    {
        if ($companyId <= 0 || (int) $account->company_id !== $companyId) {
            throw ValidationException::withMessages([
                'account_id' => __('Счёт принадлежит другой компании'),
            ]);
        }

        if ($actor !== null) {
            TenantGuard::ensureCompany($companyId, $actor->employee);
        }

        $size = $file->getSize();
        if ($size === false || $size <= 0 || $size > self::MAX_BYTES) {
            throw ValidationException::withMessages([
                'file' => __('Файл выписки должен быть не больше 5 МБ'),
            ]);
        }

        $extension = strtolower((string) $file->getClientOriginalExtension());
        $mime = strtolower((string) $file->getMimeType());
        if (! in_array($extension, ['csv', 'txt'], true)
            && ! in_array($mime, ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'], true)) {
            throw ValidationException::withMessages([
                'file' => __('Допустимы только CSV/TXT-файлы'),
            ]);
        }

        $content = file_get_contents($file->getRealPath());
        if ($content === false || trim($content) === '') {
            throw ValidationException::withMessages(['file' => __('Файл выписки пуст')]);
        }

        $fingerprint = sha1($companyId.'|'.(int) $account->id.'|'.$content);
        $existing = $this->existing($companyId, $fingerprint);
        if ($existing !== null) {
            return $existing;
        }

        [$headers, $csvRows] = $this->parseCsv($content);

        $currency = strtoupper(trim((string) $account->currency));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw ValidationException::withMessages([
                'account_id' => __('У счёта не указана валюта'),
            ]);
        }

        $lineRows = [];
        $dates = [];
        $opening = null;
        $closing = null;

        foreach ($csvRows as $index => $cells) {
            $rowNumber = $index + 1;
            $date = $this->parseDate($this->cell($cells, $headers, 'date') ?? '', $rowNumber);
            $amount = $this->parseAmount($this->cell($cells, $headers, 'amount') ?? '', $rowNumber);

            $description = $this->cell($cells, $headers, 'description') ?? '';
            if ($description === '') {
                throw ValidationException::withMessages([
                    'file' => __('Строка :row: описание не заполнено', ['row' => $rowNumber]),
                ]);
            }

            $reference = $this->cell($cells, $headers, 'reference');
            $counterparty = $this->cell($cells, $headers, 'counterparty');

            $dates[] = $date;
            if ($opening === null) {
                $opening = $this->optionalBalance($cells, $headers, 'opening_balance');
            }
            if ($closing === null) {
                $closing = $this->optionalBalance($cells, $headers, 'closing_balance');
            }

            $canonical = [
                $fingerprint,
                (string) $rowNumber,
                $date,
                $amount['canonical'],
                $description,
                $reference ?? '',
                $counterparty ?? '',
            ];

            $lineRows[] = [
                'company_id' => $companyId,
                'line_hash' => sha1(implode('|', $canonical)),
                'row_number' => $rowNumber,
                'booked_at' => $date,
                'description' => $description,
                'counterparty' => $counterparty,
                'reference' => $reference,
                'amount' => $amount['canonical'],
                'direction' => $amount['cents'] > 0 ? FinDirection::Income->value : FinDirection::Expense->value,
                'status' => FinBankStatementLineStatus::Unmatched->value,
            ];
        }

        $periodStart = $dates === [] ? null : min($dates);
        $periodEnd = $dates === [] ? null : max($dates);
        $path = 'bank-statements/company'.$companyId.'/'.$fingerprint.'.csv';

        try {
            return DB::transaction(function () use (
                $companyId, $account, $actor, $fingerprint, $currency, $path, $content,
                $lineRows, $periodStart, $periodEnd, $opening, $closing
            ): FinBankStatement {
                // Другой запрос мог импортировать тот же файл, пока мы его читали.
                $replay = $this->existing($companyId, $fingerprint);
                if ($replay !== null) {
                    return $replay;
                }

                Storage::disk('local')->put($path, $content);

                $statement = FinBankStatement::query()->create([
                    'company_id' => $companyId,
                    'fin_account_id' => (int) $account->id,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'currency' => $currency,
                    'opening_balance' => $opening,
                    'closing_balance' => $closing,
                    'source_path' => $path,
                    'fingerprint' => $fingerprint,
                    'status' => FinBankStatementStatus::Draft->value,
                    'row_count' => count($lineRows),
                    'matched_count' => 0,
                    'imported_by' => $actor?->id,
                ]);

                foreach ($lineRows as $line) {
                    $statement->lines()->create($line);
                }

                $this->audit->log($actor, 'finance.statement_imported', 'fin_bank_statement', $statement->id, null, [
                    'row_count' => count($lineRows),
                    'fingerprint' => $fingerprint,
                    'currency' => $currency,
                ], null, $companyId);

                return $statement;
            });
        } catch (QueryException $exception) {
            $replay = $this->existing($companyId, $fingerprint);
            if ($replay !== null) {
                return $replay;
            }

            throw $exception;
        }
    }

    private function existing(int $companyId, string $fingerprint): ?FinBankStatement
    {
        return FinBankStatement::query()
            ->where('company_id', $companyId)
            ->where('fingerprint', $fingerprint)
            ->first();
    }

    /**
     * @return array{0: array<string, int>, 1: list<array<int, string>>}
     */
    private function parseCsv(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        $headerLine = null;
        $rows = [];
        foreach (explode("\n", $content) as $line) {
            if (trim($line) === '') {
                continue;
            }

            $cells = str_getcsv($line);
            if ($headerLine === null) {
                $headerLine = $cells;

                continue;
            }
            $rows[] = $cells;
        }

        if ($headerLine === null) {
            throw ValidationException::withMessages(['file' => __('В выписке нет заголовка')]);
        }

        $headers = [];
        foreach ($headerLine as $index => $name) {
            $key = str_replace(' ', '_', strtolower($this->canonical((string) $name)));
            if ($key === '') {
                continue;
            }
            if (array_key_exists($key, $headers)) {
                throw ValidationException::withMessages([
                    'file' => __('Дублируется колонка :column', ['column' => $key]),
                ]);
            }
            $headers[$key] = $index;
        }

        $missing = array_diff(self::REQUIRED_COLUMNS, array_keys($headers));
        if ($missing !== []) {
            throw ValidationException::withMessages([
                'file' => __('Отсутствуют обязательные колонки: :columns', ['columns' => implode(', ', $missing)]),
            ]);
        }

        $unknown = array_diff(array_keys($headers), array_merge(self::REQUIRED_COLUMNS, self::OPTIONAL_COLUMNS));
        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'file' => __('Неизвестные колонки: :columns', ['columns' => implode(', ', $unknown)]),
            ]);
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => __('В выписке нет строк')]);
        }
        if (count($rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages([
                'file' => __('В выписке больше :limit строк', ['limit' => self::MAX_ROWS]),
            ]);
        }

        return [$headers, $rows];
    }

    /** @param array<string, int> $headers */
    private function cell(array $cells, array $headers, string $key): ?string
    {
        $index = $headers[$key] ?? null;
        if ($index === null || ! array_key_exists($index, $cells)) {
            return null;
        }

        $value = $this->canonical((string) $cells[$index]);

        return $value === '' ? null : $value;
    }

    /** @param array<string, int> $headers */
    private function optionalBalance(array $cells, array $headers, string $key): ?string
    {
        $raw = $this->cell($cells, $headers, $key);
        if ($raw === null) {
            return null;
        }

        try {
            return $this->parseAmount($raw, 0, true)['canonical'];
        } catch (ValidationException) {
            return null;
        }
    }

    private function parseDate(string $raw, int $row): string
    {
        $format = null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            $format = 'Y-m-d';
        } elseif (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $raw) === 1) {
            $format = 'd.m.Y';
        }

        if ($format === null) {
            throw ValidationException::withMessages([
                'file' => __('Строка :row: дата должна быть в формате Y-m-d или d.m.Y', ['row' => $row]),
            ]);
        }

        try {
            $date = CarbonImmutable::createFromFormat('!'.$format, $raw);
            if ($date === false || $date->format($format) !== $raw) {
                throw new \InvalidArgumentException('invalid date');
            }

            return $date->toDateString();
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'file' => __('Строка :row: некорректная дата', ['row' => $row]),
            ]);
        }
    }

    /**
     * @return array{cents: int, canonical: string}
     */
    private function parseAmount(string $raw, int $row, bool $allowZero = false): array
    {
        $value = str_replace(["\u{00A0}", "\u{202F}", ' ', "'"], '', trim($raw));
        $comma = strrpos($value, ',');
        $dot = strrpos($value, '.');

        if ($comma !== false && $dot !== false) {
            $value = $comma > $dot
                ? str_replace(['.', ','], ['', '.'], $value)
                : str_replace(',', '', $value);
        } elseif ($comma !== false) {
            $value = str_replace(',', '.', $value);
        }

        if (preg_match('/^[+-]?\d+(?:\.\d{1,2})?$/', $value) !== 1) {
            throw ValidationException::withMessages([
                'file' => __('Строка :row: некорректная сумма', ['row' => $row]),
            ]);
        }

        $amount = (float) $value;
        $cents = (int) round($amount * 100);
        if (! is_finite($amount) || abs($cents) > 9999999999999999 || (! $allowZero && $cents === 0)) {
            throw ValidationException::withMessages([
                'file' => __('Строка :row: некорректная сумма', ['row' => $row]),
            ]);
        }

        return ['cents' => $cents, 'canonical' => $this->formatCents($cents)];
    }

    /** Точное представление суммы без потери знака. */
    private function formatCents(int $cents): string
    {
        $absolute = abs($cents);
        $sign = $cents < 0 ? '-' : '';

        return $sign.intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    private function canonical(string $value): string
    {
        $value = preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;
        $value = str_replace(["\u{00A0}", "\u{202F}"], ' ', $value);

        return preg_replace('/\s+/u', ' ', trim($value)) ?? '';
    }
}
