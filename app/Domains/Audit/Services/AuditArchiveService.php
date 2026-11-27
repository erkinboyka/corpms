<?php

declare(strict_types=1);

namespace App\Domains\Audit\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * P2-4: архив аудита с хэш-цепочкой и манифестами батчей.
 *
 * Источник — только строки audit_logs с не-NULL company_id. Все чтения и
 * проверки скоупируются компанией. Идемпотентность — по audit_log_id.
 * Секрет HMAC используется только для вычисления хэшей и никогда не пишется в audit.
 */
class AuditArchiveService
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * Архивировать строки журнала старше cutoff. Одна компания = один батч.
     *
     * @return array{cutoff: string, batches: int, entries: int}
     */
    public function archiveOlderThan(CarbonInterface $cutoff): array
    {
        $cutoffAt = $this->stamp($cutoff);
        $batchSize = (int) config('audit.batch_size', 5000);
        $batches = 0;
        $entries = 0;

        DB::table('audit_logs')
            ->select('audit_logs.*')
            ->whereNotNull('audit_logs.company_id')
            ->where('audit_logs.created_at', '<', $cutoffAt)
            ->whereNotIn('audit_logs.id', function ($sub): void {
                $sub->select('audit_log_id')->from('audit_archive_entries');
            })
            ->orderBy('audit_logs.id')
            ->chunkById($batchSize, function ($rows) use (&$batches, &$entries): void {
                foreach ($rows->groupBy('company_id') as $companyId => $logs) {
                    $created = $this->createBatch((int) $companyId, $logs->all());
                    if ($created === null) {
                        continue;
                    }

                    $batches++;
                    $entries += $created['entries'];

                    $this->audit->log(
                        null,
                        'audit.archive.created',
                        'AuditArchiveBatch',
                        $created['batch_id'],
                        null,
                        [
                            'company_id' => (int) $companyId,
                            'batch_key' => $created['batch_key'],
                            'entries' => $created['entries'],
                            'manifest_hash' => $created['manifest_hash'],
                        ],
                        null,
                        (int) $companyId,
                    );
                }
            });

        return ['cutoff' => $cutoffAt, 'batches' => $batches, 'entries' => $entries];
    }

    /**
     * Проверка хэш-цепочки записей и манифестов батчей.
     * При расхождении пишется audit.archive.tampered с причиной (без секретов).
     *
     * @return array{ok: bool, checked_at: string, company_id: ?int, batches: int, entries: int, mismatches: array<int, array<string, mixed>>}
     */
    public function verify(?int $companyId = null): array
    {
        if ($companyId !== null && $companyId <= 0) {
            throw new InvalidArgumentException('company_id должен быть положительным');
        }

        $batchQuery = DB::table('audit_archive_batches')->orderBy('id');
        if ($companyId !== null) {
            $batchQuery->where('company_id', $companyId);
        }
        $batches = $batchQuery->get();

        $entryQuery = DB::table('audit_archive_entries')->orderBy('company_id')->orderBy('id');
        if ($companyId !== null) {
            $entryQuery->where('company_id', $companyId);
        }
        $entriesByCompany = $entryQuery->get()->groupBy('company_id');

        $batchKeys = $batches->pluck('batch_key', 'id');
        $mismatches = [];

        foreach ($entriesByCompany as $companyEntries) {
            $expectedPrev = '';
            $first = true;
            foreach ($companyEntries as $entry) {
                $storedPrev = (string) ($entry->prev_hash ?? '');
                // После prune цепочка начинается с первого уцелевшего хэша:
                // удалённые записи больше не могут быть проверены по цепочке.
                if ($first && $storedPrev !== '') {
                    $expectedPrev = $storedPrev;
                }

                $reasons = [];
                if (! hash_equals($expectedPrev, $storedPrev)) {
                    $reasons[] = 'chain_break';
                }

                $payloadHash = $this->hmac($this->canonical($this->decode((string) $entry->payload)));
                if (! hash_equals((string) $entry->payload_hash, $payloadHash)) {
                    $reasons[] = 'payload_hash_mismatch';
                }

                $computed = $this->entryHash((int) $entry->company_id, (int) $entry->audit_log_id, $payloadHash, $storedPrev);
                if (! hash_equals((string) $entry->entry_hash, $computed)) {
                    $reasons[] = 'entry_hash_mismatch';
                }

                foreach ($reasons as $reason) {
                    $mismatches[] = [
                        'company_id' => (int) $entry->company_id,
                        'batch_id' => (int) $entry->batch_id,
                        'batch_key' => (string) ($batchKeys[$entry->batch_id] ?? ''),
                        'audit_log_id' => (int) $entry->audit_log_id,
                        'reason' => $reason,
                    ];
                }

                $expectedPrev = $computed;
                $first = false;
            }
        }

        $entriesByBatch = $entriesByCompany->flatten()->groupBy('batch_id');
        $previousManifest = null;
        $previousCompany = null;
        $firstBatch = true;

        foreach ($batches as $batch) {
            $companyId = (int) $batch->company_id;
            $batchEntries = $entriesByBatch->get((int) $batch->id, collect())->sortBy('id')->values();
            $storedPrevBatch = (string) ($batch->prev_batch_hash ?? '');
            if (! $firstBatch && $previousCompany === $companyId && ! hash_equals((string) $previousManifest, $storedPrevBatch)) {
                $mismatches[] = [
                    'company_id' => $companyId,
                    'batch_id' => (int) $batch->id,
                    'batch_key' => (string) $batch->batch_key,
                    'audit_log_id' => 0,
                    'reason' => 'batch_chain_break',
                ];
            }

            $manifest = $this->manifest($batch, $batchEntries);
            if ((int) $batch->entry_count !== $manifest['entry_count']) {
                $mismatches[] = [
                    'company_id' => $companyId,
                    'batch_id' => (int) $batch->id,
                    'batch_key' => (string) $batch->batch_key,
                    'audit_log_id' => 0,
                    'reason' => 'entry_count_mismatch',
                ];
            }
            if (! hash_equals((string) $batch->manifest_hash, $this->hmac($this->canonical($manifest)))) {
                $mismatches[] = [
                    'company_id' => $companyId,
                    'batch_id' => (int) $batch->id,
                    'batch_key' => (string) $batch->batch_key,
                    'audit_log_id' => 0,
                    'reason' => 'manifest_hash_mismatch',
                ];
            }

            $previousCompany = $companyId;
            $previousManifest = (string) $batch->manifest_hash;
            $firstBatch = false;
        }

        $result = [
            'ok' => $mismatches === [],
            'checked_at' => $this->stamp(Carbon::now()),
            'company_id' => $companyId,
            'batches' => $batches->count(),
            'entries' => (int) $entriesByCompany->flatten()->count(),
            'mismatches' => $mismatches,
        ];

        foreach ($mismatches as $mismatch) {
            $this->audit->log(
                null,
                'audit.archive.tampered',
                'AuditArchiveBatch',
                (int) $mismatch['batch_id'],
                null,
                [
                    'company_id' => $mismatch['company_id'],
                    'batch_key' => $mismatch['batch_key'],
                    'audit_log_id' => $mismatch['audit_log_id'],
                    'reason' => $mismatch['reason'],
                ],
                null,
                (int) $mismatch['company_id'],
            );
        }

        return $result;
    }

    /**
     * Удаление батчей, полностью старше срока хранения архива. Dry-run не пишет audit.
     *
     * @return array{dry_run: bool, cutoff: string, batches: int, entries: int}
     */
    public function pruneExpired(bool $dryRun = false): array
    {
        $cutoff = $this->stamp(Carbon::now()->subDays((int) config('audit.archive_retention_days', 1825)));
        $expired = DB::table('audit_archive_batches')
            ->where('to_created_at', '<', $cutoff)
            ->orderBy('id')
            ->get(['id', 'company_id', 'batch_key', 'entry_count']);

        $result = [
            'dry_run' => $dryRun,
            'cutoff' => $cutoff,
            'batches' => $expired->count(),
            'entries' => (int) $expired->sum('entry_count'),
        ];

        if ($dryRun || $expired->isEmpty()) {
            return $result;
        }

        DB::transaction(function () use ($expired): void {
            foreach ($expired->chunk(100) as $chunk) {
                $ids = $chunk->pluck('id')->map(static fn ($id): int => (int) $id)->all();
                DB::table('audit_archive_entries')->whereIn('batch_id', $ids)->delete();
                DB::table('audit_archive_batches')->whereIn('id', $ids)->delete();
            }
        });

        foreach ($expired->groupBy('company_id') as $companyId => $rows) {
            $this->audit->log(
                null,
                'audit.archive.pruned',
                'AuditArchiveBatch',
                null,
                null,
                [
                    'cutoff' => $cutoff,
                    'batches' => $rows->count(),
                    'entries' => (int) $rows->sum('entry_count'),
                ],
                null,
                (int) $companyId,
            );
        }

        return $result;
    }

    /**
     * Previews archived records for a restore drill. Raw payload is not exposed.
     *
     * @return array<string, mixed>
     */
    public function restorePreview(int $companyId, int $limit = 10): array
    {
        $this->assertCompany($companyId);
        $limit = min(max($limit, 1), 100);

        $batches = DB::table('audit_archive_batches')
            ->where('company_id', $companyId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'batch_key', 'entry_count', 'manifest_hash', 'to_created_at']);

        $entries = DB::table('audit_archive_entries')
            ->where('company_id', $companyId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'batch_id', 'audit_log_id', 'action', 'source_created_at', 'payload_hash', 'prev_hash', 'entry_hash']);

        $batchKeys = DB::table('audit_archive_batches')
            ->where('company_id', $companyId)
            ->whereIn('id', $entries->pluck('batch_id')->map(static fn ($id): int => (int) $id)->all())
            ->pluck('batch_key', 'id');
        $preview = $entries->map(static fn ($entry): array => [
            'audit_log_id' => (int) $entry->audit_log_id,
            'batch_key' => (string) ($batchKeys[$entry->batch_id] ?? ''),
            'action' => (string) $entry->action,
            'source_created_at' => self::stampValue($entry->source_created_at),
            'payload_hash' => (string) $entry->payload_hash,
            'prev_hash' => (string) ($entry->prev_hash ?? ''),
            'entry_hash' => (string) $entry->entry_hash,
        ])->all();

        return [
            'company_id' => $companyId,
            'limit' => $limit,
            'batches' => (int) DB::table('audit_archive_batches')->where('company_id', $companyId)->count(),
            'entries' => (int) DB::table('audit_archive_entries')->where('company_id', $companyId)->count(),
            'preview_count' => count($preview),
            'head_entry_hash' => (string) (DB::table('audit_archive_entries')->where('company_id', $companyId)->orderBy('id')->value('entry_hash') ?? ''),
            'tail_entry_hash' => (string) (DB::table('audit_archive_entries')->where('company_id', $companyId)->orderByDesc('id')->value('entry_hash') ?? ''),
            'latest_manifest_hash' => (string) (DB::table('audit_archive_batches')->where('company_id', $companyId)->orderByDesc('id')->value('manifest_hash') ?? ''),
            'batches_preview' => $batches->map(static fn ($batch): array => [
                'batch_key' => (string) $batch->batch_key,
                'entry_count' => (int) $batch->entry_count,
                'manifest_hash' => (string) $batch->manifest_hash,
                'to_created_at' => self::stampValue($batch->to_created_at),
            ])->all(),
            'preview' => $preview,
        ];
    }

    /** @param array<int, object> $logs */
    private function createBatch(int $companyId, array $logs): ?array
    {
        $this->assertCompany($companyId);
        if ($logs === []) {
            return null;
        }

        return DB::transaction(function () use ($companyId, $logs): ?array {
            $ids = array_map(static fn ($log): int => (int) $log->id, $logs);
            $archived = DB::table('audit_archive_entries')->whereIn('audit_log_id', $ids)
                ->pluck('audit_log_id')->map(static fn ($id): int => (int) $id)->all();
            $rows = array_values(array_filter($logs, static fn ($log): bool => ! in_array((int) $log->id, $archived, true)));
            if ($rows === []) {
                return null;
            }

            $prevEntryHash = (string) (DB::table('audit_archive_entries')->where('company_id', $companyId)
                ->orderByDesc('id')->value('entry_hash') ?? '');
            $prevBatchHash = (string) (DB::table('audit_archive_batches')->where('company_id', $companyId)
                ->orderByDesc('id')->value('manifest_hash') ?? '');

            $batchKey = bin2hex(random_bytes(16));
            $now = $this->stamp(Carbon::now());
            $inserts = [];
            $prev = $prevEntryHash;
            $from = null;
            $to = null;

            foreach ($rows as $log) {
                $canonical = $this->canonical($this->payload($log));
                $payloadHash = $this->hmac($canonical);
                $entryHash = $this->entryHash($companyId, (int) $log->id, $payloadHash, $prev);
                $createdAt = self::stampValue($log->created_at);

                $from = $from === null || $createdAt < $from ? $createdAt : $from;
                $to = $to === null || $createdAt > $to ? $createdAt : $to;

                $inserts[] = [
                    'company_id' => $companyId,
                    'audit_log_id' => (int) $log->id,
                    'source_created_at' => $createdAt,
                    'action' => (string) $log->action,
                    'user_id' => $log->user_id === null ? null : (int) $log->user_id,
                    'object_type' => $log->object_type === null ? null : (string) $log->object_type,
                    'object_id' => $log->object_id === null ? null : (int) $log->object_id,
                    'payload' => $canonical,
                    'payload_hash' => $payloadHash,
                    'prev_hash' => $prev === '' ? null : $prev,
                    'entry_hash' => $entryHash,
                    'created_at' => $now,
                ];
                $prev = $entryHash;
            }

            $firstHash = $inserts[0]['entry_hash'];
            $lastHash = $inserts[count($inserts) - 1]['entry_hash'];
            $manifest = [
                'version' => 1,
                'batch_key' => $batchKey,
                'company_id' => $companyId,
                'entry_count' => count($inserts),
                'from_created_at' => (string) $from,
                'to_created_at' => (string) $to,
                'first_entry_hash' => $firstHash,
                'last_entry_hash' => $lastHash,
                'prev_batch_hash' => $prevBatchHash === '' ? null : $prevBatchHash,
            ];
            $manifestHash = $this->hmac($this->canonical($manifest));

            $batchId = DB::table('audit_archive_batches')->insertGetId([
                'company_id' => $companyId,
                'batch_key' => $batchKey,
                'entry_count' => count($inserts),
                'from_created_at' => $from,
                'to_created_at' => $to,
                'first_entry_hash' => $firstHash,
                'last_entry_hash' => $lastHash,
                'prev_batch_hash' => $prevBatchHash === '' ? null : $prevBatchHash,
                'manifest_hash' => $manifestHash,
                'created_at' => $now,
            ]);

            foreach ($inserts as &$insert) {
                $insert['batch_id'] = $batchId;
            }
            unset($insert);
            DB::table('audit_archive_entries')->insert($inserts);

            return [
                'batch_id' => $batchId,
                'batch_key' => $batchKey,
                'entries' => count($inserts),
                'manifest_hash' => $manifestHash,
            ];
        });
    }

    /**
     * Канонический снимок строки журнала. Порядок ключей и формат дат фиксированы.
     *
     * @return array<string, mixed>
     */
    private function payload(object $log): array
    {
        return [
            'audit_log_id' => (int) $log->id,
            'company_id' => (int) $log->company_id,
            'user_id' => $log->user_id === null ? null : (int) $log->user_id,
            'action' => (string) $log->action,
            'object_type' => $log->object_type === null ? null : (string) $log->object_type,
            'object_id' => $log->object_id === null ? null : (int) $log->object_id,
            'old_value' => $this->decode((string) $log->old_value),
            'new_value' => $this->decode((string) $log->new_value),
            'ip' => $log->ip === null ? null : (string) $log->ip,
            'user_agent' => $log->user_agent === null ? null : (string) $log->user_agent,
            'session_id' => $log->session_id === null ? null : (string) $log->session_id,
            'created_at' => self::stampValue($log->created_at),
        ];
    }

    /** @param iterable<object> $entries */
    private function manifest(object $batch, iterable $entries): array
    {
        $items = [];
        foreach ($entries as $entry) {
            $items[] = $entry;
        }
        usort($items, static fn (object $a, object $b): int => (int) $a->id <=> (int) $b->id);

        $dates = array_map(static fn (object $entry): string => self::stampValue($entry->source_created_at), $items);
        sort($dates, SORT_STRING);

        return [
            'version' => 1,
            'batch_key' => (string) $batch->batch_key,
            'company_id' => (int) $batch->company_id,
            'entry_count' => count($items),
            'from_created_at' => $dates[0] ?? '',
            'to_created_at' => $dates[count($dates) - 1] ?? '',
            'first_entry_hash' => (string) ($items[0]->entry_hash ?? ''),
            'last_entry_hash' => (string) ($items[count($items) - 1]->entry_hash ?? ''),
            'prev_batch_hash' => $batch->prev_batch_hash === null ? null : (string) $batch->prev_batch_hash,
        ];
    }

    private function entryHash(int $companyId, int $auditLogId, string $payloadHash, string $prevHash): string
    {
        return $this->hmac($this->canonical([
            'version' => 1,
            'company_id' => $companyId,
            'audit_log_id' => $auditLogId,
            'payload_hash' => $payloadHash,
            'prev_hash' => $prevHash === '' ? null : $prevHash,
        ]));
    }

    private function hmac(string $data): string
    {
        $secret = config('audit.hash_secret');
        if (! is_string($secret) || $secret === '') {
            $secret = (string) config('app.key');
        }
        if ($secret === '') {
            throw new RuntimeException('Секрет HMAC архива аудита не настроен');
        }

        return hash_hmac('sha256', $data, $secret);
    }

    private function canonical(mixed $value): string
    {
        try {
            return json_encode($this->normalize($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Не удалось канонизировать снимок архива аудита', 0, $exception);
        }
    }

    private function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[(string) $key] = $this->normalize($item);
            }
            ksort($result, SORT_STRING);

            return $result;
        }

        if ($value instanceof DateTimeInterface) {
            return self::stampValue($value);
        }

        if (is_object($value)) {
            return $this->normalize((array) $value);
        }

        return $value;
    }

    private function decode(string $raw): mixed
    {
        if ($raw === '') {
            return null;
        }

        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    private function stamp(CarbonInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }

    private static function stampValue(mixed $date): string
    {
        if ($date instanceof DateTimeInterface) {
            return Carbon::instance($date)->format('Y-m-d H:i:s');
        }

        return Carbon::parse((string) $date)->format('Y-m-d H:i:s');
    }

    private function assertCompany(int $companyId): void
    {
        if ($companyId <= 0) {
            throw new InvalidArgumentException('company_id обязателен для архива аудита');
        }
    }
}
