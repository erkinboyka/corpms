<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Audit\Services\AuditArchiveService;
use App\Models\AuditArchiveBatch;
use App\Models\AuditArchiveEntry;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * P2-4: неизменяемый архив аудита, tenant-изоляция, tamper-evident проверка,
 * retention-граница и restore-дрилл.
 */
final class AuditArchiveTest extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;

    protected Company $companyB;

    protected User $userA;

    protected User $userB;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'audit.hash_secret' => 'test-archive-hmac-secret',
            'audit.active_retention_days' => 365,
            'audit.archive_retention_days' => 30,
            'audit.batch_size' => 5000,
        ]);

        $this->seed(RbacSeeder::class);

        $this->companyA = Company::create(['name' => 'Архив A', 'code' => 'archive-a']);
        $this->companyB = Company::create(['name' => 'Архив B', 'code' => 'archive-b']);
        $this->userA = User::factory()->create();
        $this->userB = User::factory()->create();

        foreach ([[$this->companyA, $this->userA, 'ARC-A'], [$this->companyB, $this->userB, 'ARC-B']] as [$company, $user, $no]) {
            $employee = Employee::create([
                'company_id' => $company->id,
                'user_id' => $user->id,
                'employee_no' => $no,
                'first_name' => 'Тест',
                'last_name' => $no,
                'status' => 'active',
            ]);
            EmployeeRole::create([
                'employee_id' => $employee->id,
                'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
            ]);
        }

        $this->actingAs($this->userA);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function log(?int $companyId, string $action, Carbon $createdAt, ?int $userId = null): AuditLog
    {
        return AuditLog::create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'action' => $action,
            'object_type' => null,
            'object_id' => null,
            'old_value' => ['status' => 'draft'],
            'new_value' => ['status' => 'done'],
            'ip' => '127.0.0.1',
            'created_at' => $createdAt,
        ]);
    }

    public function test_archives_only_old_rows_with_company_and_is_idempotent(): void
    {
        $now = Carbon::now();
        $old = $this->log($this->companyA->id, 'audit.old', $now->copy()->subDays(400), $this->userA->id);
        $this->log($this->companyA->id, 'audit.recent', $now->copy()->subDay(), $this->userA->id);
        $this->log(null, 'audit.no-company', $now->copy()->subDays(400));

        $archive = app(AuditArchiveService::class);
        $result = $archive->archiveOlderThan($now->copy()->subDays(365));

        self::assertSame(1, $result['entries']);
        self::assertSame(1, $result['batches']);
        self::assertSame(1, DB::table('audit_archive_entries')->count());
        self::assertSame($old->id, (int) DB::table('audit_archive_entries')->value('audit_log_id'));
        self::assertSame(1, AuditLog::query()->where('action', 'audit.archive.created')->count());
        self::assertTrue($archive->verify()['ok']);

        $second = $archive->archiveOlderThan($now->copy()->subDays(365));
        self::assertSame(0, $second['entries']);
        self::assertSame(1, DB::table('audit_archive_entries')->count());
        self::assertSame(1, AuditLog::query()->where('action', 'audit.archive.created')->count());
    }

    public function test_archive_reads_are_strictly_tenant_scoped_and_null_company_is_hidden(): void
    {
        $old = Carbon::now()->subDays(400);
        $this->log($this->companyA->id, 'audit.in-a', $old, $this->userA->id);
        $this->log($this->companyB->id, 'audit.in-b', $old, $this->userB->id);
        $this->log(null, 'audit.no-company', $old);

        $archive = app(AuditArchiveService::class);
        $archive->archiveOlderThan(Carbon::now()->subDays(365));

        self::assertSame(1, DB::table('audit_archive_entries')->where('company_id', $this->companyA->id)->count());
        self::assertSame(1, DB::table('audit_archive_entries')->where('company_id', $this->companyB->id)->count());
        self::assertSame(0, DB::table('audit_archive_entries')->whereNull('company_id')->count());

        $previewA = $archive->restorePreview($this->companyA->id, 10);
        $previewB = $archive->restorePreview($this->companyB->id, 10);

        self::assertSame($this->companyA->id, $previewA['company_id']);
        self::assertSame(1, $previewA['entries']);
        self::assertSame('audit.in-a', $previewA['preview'][0]['action']);
        self::assertStringNotContainsString('audit.in-b', json_encode($previewA, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame('audit.in-b', $previewB['preview'][0]['action']);
        self::assertTrue($archive->verify($this->companyB->id)['ok']);

        $createdA = AuditLog::query()->where('action', 'audit.archive.created')->where('company_id', $this->companyA->id)->first();
        $createdB = AuditLog::query()->where('action', 'audit.archive.created')->where('company_id', $this->companyB->id)->first();
        self::assertNotNull($createdA);
        self::assertNotNull($createdB);
    }

    public function test_archive_models_reject_update_and_delete(): void
    {
        $this->log($this->companyA->id, 'audit.immutable', Carbon::now()->subDays(400), $this->userA->id);
        app(AuditArchiveService::class)->archiveOlderThan(Carbon::now()->subDays(365));

        $entry = AuditArchiveEntry::query()->firstOrFail();
        $batch = AuditArchiveBatch::query()->firstOrFail();

        $thrown = 0;
        foreach ([
            static fn () => $entry->update(['action' => 'tampered']),
            static fn () => $entry->delete(),
            static fn () => $batch->update(['entry_count' => 99]),
            static fn () => $batch->delete(),
        ] as $mutation) {
            try {
                $mutation();
            } catch (LogicException) {
                $thrown++;
            }
        }

        self::assertSame(4, $thrown);
        self::assertSame('audit.immutable', DB::table('audit_archive_entries')->value('action'));
        self::assertSame(1, DB::table('audit_archive_batches')->count());
    }

    public function test_verify_detects_payload_and_chain_tampering_and_writes_audit(): void
    {
        $old = Carbon::now()->subDays(400);
        $this->log($this->companyA->id, 'audit.first', $old, $this->userA->id);
        $this->log($this->companyA->id, 'audit.second', $old->copy()->addMinute(), $this->userA->id);
        $this->log($this->companyB->id, 'audit.other-tenant', $old, $this->userB->id);

        $archive = app(AuditArchiveService::class);
        $archive->archiveOlderThan(Carbon::now()->subDays(365));
        self::assertTrue($archive->verify()['ok']);

        $entry = DB::table('audit_archive_entries')->where('company_id', $this->companyA->id)->orderBy('id')->first();
        $payload = json_decode((string) $entry->payload, true);
        $payload['action'] = 'audit.tampered';
        DB::table('audit_archive_entries')->where('id', $entry->id)->update([
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'entry_hash' => str_repeat('a', 64),
        ]);

        $result = $archive->verify($this->companyA->id);
        self::assertFalse($result['ok']);
        self::assertContains('payload_hash_mismatch', array_column($result['mismatches'], 'reason'));
        self::assertContains('entry_hash_mismatch', array_column($result['mismatches'], 'reason'));
        self::assertContains('chain_break', array_column($result['mismatches'], 'reason'));
        self::assertContains('manifest_hash_mismatch', array_column($result['mismatches'], 'reason'));
        self::assertTrue($archive->verify($this->companyB->id)['ok']);

        $tampered = AuditLog::query()->where('action', 'audit.archive.tampered')
            ->where('company_id', $this->companyA->id)->get();
        self::assertNotEmpty($tampered);
        self::assertSame(0, AuditLog::query()->where('action', 'audit.archive.tampered')
            ->where('company_id', $this->companyB->id)->count());
        self::assertStringNotContainsString('test-archive-hmac-secret', json_encode($tampered->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function test_verify_detects_broken_hash_chain(): void
    {
        $old = Carbon::now()->subDays(400);
        $this->log($this->companyA->id, 'audit.chain-1', $old, $this->userA->id);
        $this->log($this->companyA->id, 'audit.chain-2', $old->copy()->addMinute(), $this->userA->id);

        $archive = app(AuditArchiveService::class);
        $archive->archiveOlderThan(Carbon::now()->subDays(365));

        $last = DB::table('audit_archive_entries')->where('company_id', $this->companyA->id)->orderByDesc('id')->first();
        DB::table('audit_archive_entries')->where('id', $last->id)->update(['prev_hash' => str_repeat('0', 64)]);

        $result = $archive->verify($this->companyA->id);
        self::assertFalse($result['ok']);
        self::assertContains('chain_break', array_column($result['mismatches'], 'reason'));
    }

    public function test_prune_respects_retention_boundary_and_dry_run(): void
    {
        Carbon::setTestNow('2026-01-01 12:00:00');
        $now = Carbon::now();
        $expired = $this->log($this->companyA->id, 'audit.expired', $now->copy()->subDays(40), $this->userA->id);
        $boundary = $this->log($this->companyA->id, 'audit.boundary', $now->copy()->subDays(30), $this->userA->id);

        $archive = app(AuditArchiveService::class);
        $archive->archiveOlderThan($now->copy()->subDays(35));
        $archive->archiveOlderThan($now->copy()->subDay());

        $expiredBatchKey = DB::table('audit_archive_batches')->orderBy('id')->value('batch_key');
        $boundaryBatchKey = DB::table('audit_archive_batches')->orderByDesc('id')->value('batch_key');
        self::assertNotSame($expiredBatchKey, $boundaryBatchKey);
        self::assertSame($expired->id, (int) DB::table('audit_archive_entries')->orderBy('id')->value('audit_log_id'));

        $dry = $archive->pruneExpired(true);
        self::assertTrue($dry['dry_run']);
        self::assertSame(1, $dry['batches']);
        self::assertSame(1, $dry['entries']);
        self::assertSame($now->copy()->subDays(30)->toDateTimeString(), $dry['cutoff']);
        self::assertSame(2, DB::table('audit_archive_batches')->count());
        self::assertSame(0, AuditLog::query()->where('action', 'audit.archive.pruned')->count());

        $pruned = $archive->pruneExpired();
        self::assertSame(1, $pruned['batches']);
        self::assertSame(1, DB::table('audit_archive_batches')->count());
        self::assertNull(DB::table('audit_archive_batches')->where('batch_key', $expiredBatchKey)->value('id'));
        self::assertSame($boundaryBatchKey, DB::table('audit_archive_batches')->value('batch_key'));
        self::assertSame($boundary->id, (int) DB::table('audit_archive_entries')->value('audit_log_id'));
        self::assertSame(1, AuditLog::query()->where('action', 'audit.archive.pruned')
            ->where('company_id', $this->companyA->id)->count());
        self::assertTrue($archive->verify($this->companyA->id)['ok']);
    }

    public function test_restore_preview_exposes_hashes_but_not_raw_payload(): void
    {
        $secret = 'sk-preview-secret-should-not-leak';
        $log = $this->log($this->companyA->id, 'audit.preview', Carbon::now()->subDays(400), $this->userA->id);
        DB::table('audit_logs')->where('id', $log->id)->update(['new_value' => json_encode(['secret' => $secret], JSON_UNESCAPED_UNICODE)]);

        $archive = app(AuditArchiveService::class);
        $archive->archiveOlderThan(Carbon::now()->subDays(365));
        $preview = $archive->restorePreview($this->companyA->id, 5);
        $json = json_encode($preview, JSON_UNESCAPED_UNICODE) ?: '';

        self::assertSame(1, $preview['entries']);
        self::assertSame(1, $preview['preview_count']);
        self::assertSame($log->id, $preview['preview'][0]['audit_log_id']);
        self::assertNotSame('', $preview['preview'][0]['batch_key']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $preview['head_entry_hash']);
        self::assertNotSame('', $preview['latest_manifest_hash']);
        self::assertStringNotContainsString($secret, $json);
    }

    public function test_commands_return_success_and_fail_on_tampering(): void
    {
        $this->log($this->companyA->id, 'audit.command', Carbon::now()->subDays(400), $this->userA->id);

        self::assertSame(0, Artisan::call('audit:archive'));
        self::assertStringContainsString('entries=1', Artisan::output());

        self::assertSame(0, Artisan::call('audit:archive:verify', ['--json' => true]));
        $verified = json_decode(Artisan::output(), true);
        self::assertTrue($verified['ok']);
        self::assertArrayHasKey('batches', $verified);
        self::assertArrayHasKey('entries', $verified);
        self::assertArrayHasKey('checked_at', $verified);

        self::assertSame(0, Artisan::call('audit:restore-drill', [
            '--company' => (string) $this->companyA->id,
            '--limit' => '5',
            '--json' => true,
        ]));
        $drill = json_decode(Artisan::output(), true);
        self::assertTrue($drill['ok']);
        self::assertSame($this->companyA->id, $drill['company_id']);
        self::assertArrayHasKey('head_entry_hash', $drill);
        self::assertArrayHasKey('latest_manifest_hash', $drill);
        self::assertSame(1, $drill['entries']);

        self::assertSame(0, Artisan::call('audit:archive:prune', ['--dry-run' => true]));
        self::assertStringContainsString('dry_run=yes', Artisan::output());

        $entry = DB::table('audit_archive_entries')->first();
        DB::table('audit_archive_entries')->where('id', $entry->id)->update(['payload_hash' => str_repeat('1', 64)]);

        self::assertSame(1, Artisan::call('audit:archive:verify', ['--json' => true]));
        self::assertFalse(json_decode(Artisan::output(), true)['ok']);
        self::assertSame(1, Artisan::call('audit:restore-drill', [
            '--company' => (string) $this->companyA->id,
            '--json' => true,
        ]));
        self::assertFalse(json_decode(Artisan::output(), true)['ok']);
    }

    public function test_http_archive_page_shows_only_current_tenant(): void
    {
        $old = Carbon::now()->subDays(400);
        $this->log($this->companyA->id, 'audit.http-a', $old, $this->userA->id);
        $this->log($this->companyB->id, 'audit.http-b', $old, $this->userB->id);
        $this->log(null, 'audit.http-null', $old);

        app(AuditArchiveService::class)->archiveOlderThan(Carbon::now()->subDays(365));

        $batchB = DB::table('audit_archive_batches')->where('company_id', $this->companyB->id)->value('batch_key');
        $batchA = DB::table('audit_archive_batches')->where('company_id', $this->companyA->id)->value('batch_key');

        $this->get(route('audit.archive.index'))
            ->assertOk()
            ->assertSee($batchA)
            ->assertSee('audit.http-a')
            ->assertDontSee($batchB)
            ->assertDontSee('audit.http-b')
            ->assertDontSee('audit.http-null');
    }
}
