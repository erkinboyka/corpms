<?php

declare(strict_types=1);

namespace Tests\Feature\Attendance;

use App\Domains\Biometric\Services\BiometricService;
use App\Models\AppNotification;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\MobileCheckInQueueItem;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * P2-1: HTTP-контур мобильной отметки, идемпотентность и tenant-изоляция.
 */
final class MobileCheckInTest extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;

    protected Company $companyB;

    protected Employee $employeeA;

    protected Employee $employeeB;

    protected User $userA;

    protected User $userB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        config()->set('corpms.pwa.enabled', true);
        config()->set('corpms.mobile.check_in_enabled', true);
        config()->set('corpms.mobile.max_offline_age_hours', 24);
        config()->set('corpms.mobile.geofence.enabled', false);
        config()->set('corpms.mobile.geofence.lat', null);
        config()->set('corpms.mobile.geofence.lng', null);

        [$this->companyA, $this->employeeA, $this->userA] = $this->makeTenant('Tenant A', 'tenant-a', 'MOB-A1', 'a@example.test');
        [$this->companyB, $this->employeeB, $this->userB] = $this->makeTenant('Tenant B', 'tenant-b', 'MOB-B1', 'b@example.test');

        Carbon::setTestNow(Carbon::parse('2026-11-27 09:00:00'));
        $this->actingAs($this->userA);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_page_is_gated_by_flag_and_permission(): void
    {
        $this->get(route('attendance.mobile-check-in'))
            ->assertOk()
            ->assertSee('data-mobile-checkin', false)
            ->assertSee(route('attendance.mobile-check-in.store'), false)
            ->assertSee('assets/js/mobile-checkin.js', false);

        config()->set('corpms.mobile.check_in_enabled', false);
        $this->get(route('attendance.mobile-check-in'))->assertNotFound();

        config()->set('corpms.mobile.check_in_enabled', true);
        $outsider = User::factory()->create();
        Employee::create([
            'company_id' => $this->companyA->id,
            'user_id' => $outsider->id,
            'employee_no' => 'MOB-NO-ROLE',
            'first_name' => 'No',
            'last_name' => 'Role',
            'status' => 'active',
        ]);

        $this->actingAs($outsider)
            ->get(route('attendance.mobile-check-in'))
            ->assertForbidden();
    }

    public function test_successful_sync_writes_queue_audit_and_notification(): void
    {
        $response = $this->postJson(route('attendance.mobile-check-in.store'), self::payload('sync-1', 'in', '2026-11-27 08:55:00'));

        $response->assertOk()
            ->assertJsonPath('status', 'synced')
            ->assertJsonPath('event_uuid', 'sync-1')
            ->assertJsonPath('queue_status', 'synced')
            ->assertJsonPath('attendance.clock_in_at', '2026-11-27 08:55:00');

        $item = MobileCheckInQueueItem::query()->where('event_uuid', 'sync-1')->firstOrFail();
        self::assertSame('synced', $item->status);
        self::assertSame((int) $this->companyA->id, (int) $item->company_id);
        self::assertSame((int) $this->employeeA->id, (int) $item->employee_id);
        self::assertSame((int) $this->userA->id, (int) $item->created_by);
        self::assertNotNull($item->synced_at);

        $this->assertDatabaseHas('attendance_records', [
            'employee_id' => $this->employeeA->id,
            'date' => '2026-11-27 00:00:00',
            'clock_in_at' => '2026-11-27 08:55:00',
        ]);

        self::assertNotNull(AuditLog::query()
            ->where('action', 'attendance.mobile_checkin.synced')
            ->where('company_id', $this->companyA->id)
            ->where('object_id', $item->id)
            ->first());

        self::assertNotNull(AppNotification::query()
            ->where('recipient_id', $this->employeeA->id)
            ->where('type', 'attendance.mobile_checkin.synced')
            ->where('subject_id', $item->id)
            ->first());
    }

    public function test_duplicate_uuid_is_idempotent(): void
    {
        $payload = self::payload('dup-1', 'in', '2026-11-27 08:30:00');

        $this->postJson(route('attendance.mobile-check-in.store'), $payload)
            ->assertOk()
            ->assertJsonPath('status', 'synced');

        $this->postJson(route('attendance.mobile-check-in.store'), $payload)
            ->assertOk()
            ->assertJsonPath('status', 'duplicate');

        self::assertSame(1, MobileCheckInQueueItem::query()->where('event_uuid', 'dup-1')->count());
        self::assertSame(1, AttendanceRecord::query()->where('employee_id', $this->employeeA->id)->count());
        $this->assertDatabaseHas('attendance_records', [
            'employee_id' => $this->employeeA->id,
            'clock_in_at' => '2026-11-27 08:30:00',
            'clock_out_at' => null,
        ]);
        self::assertNotNull(AuditLog::query()->where('action', 'attendance.mobile_checkin.duplicate')->first());
    }

    public function test_old_event_is_rejected(): void
    {
        $this->postJson(route('attendance.mobile-check-in.store'), self::payload('old-1', 'in', '2026-11-26 08:00:00'))
            ->assertStatus(422)
            ->assertJsonPath('status', 'rejected')
            ->assertJsonPath('reason', 'stale_event');

        $this->assertDatabaseHas('mobile_checkin_queue_items', [
            'event_uuid' => 'old-1',
            'status' => 'rejected',
            'conflict_reason' => 'stale_event',
            'company_id' => $this->companyA->id,
        ]);
        self::assertSame(0, AttendanceRecord::query()->count());
        self::assertNotNull(AuditLog::query()->where('action', 'attendance.mobile_checkin.rejected')->first());
    }

    public function test_outside_geofence_is_conflict_and_does_not_change_timesheet(): void
    {
        config()->set('corpms.mobile.geofence.enabled', true);
        config()->set('corpms.mobile.geofence.lat', 55.7558);
        config()->set('corpms.mobile.geofence.lng', 37.6173);
        config()->set('corpms.mobile.geofence.radius_meters', 200);

        $this->postJson(route('attendance.mobile-check-in.store'), self::payload('geo-1', 'in', '2026-11-27 08:50:00', [
            'lat' => 40.7128,
            'lng' => -74.006,
            'accuracy' => 10,
        ]))
            ->assertOk()
            ->assertJsonPath('status', 'conflict')
            ->assertJsonPath('conflict_reason', 'geofence_outside_radius');

        $this->assertDatabaseHas('mobile_checkin_queue_items', [
            'event_uuid' => 'geo-1',
            'status' => 'conflict',
            'conflict_reason' => 'geofence_outside_radius',
        ]);
        self::assertSame(0, AttendanceRecord::query()->count());
        self::assertNotNull(AppNotification::query()
            ->where('type', 'attendance.mobile_checkin.conflict')
            ->first());
    }

    public function test_cross_tenant_kiosk_token_is_rejected_and_same_tenant_token_works(): void
    {
        [, $foreignToken] = app(BiometricService::class)->registerDevice([
            'company_id' => $this->companyB->id,
            'name' => 'Foreign gate',
            'serial_number' => 'MOB-FOREIGN',
            'direction' => 'in',
        ]);

        $this->postJson(route('attendance.mobile-check-in.store'), self::payload('kiosk-foreign', 'in', '2026-11-27 08:45:00', [
            'kiosk_device_token' => $foreignToken,
        ]))
            ->assertForbidden()
            ->assertJsonPath('status', 'rejected')
            ->assertJsonPath('reason', 'kiosk_device_token_invalid');

        self::assertSame(0, MobileCheckInQueueItem::query()->count());
        self::assertSame(0, AttendanceRecord::query()->count());
        self::assertNotNull(AuditLog::query()->where('action', 'attendance.mobile_checkin.denied')->first());

        [, $ownToken] = app(BiometricService::class)->registerDevice([
            'company_id' => $this->companyA->id,
            'name' => 'Own gate',
            'serial_number' => 'MOB-OWN',
            'direction' => 'in',
        ]);

        $this->postJson(route('attendance.mobile-check-in.store'), self::payload('kiosk-own', 'in', '2026-11-27 08:46:00', [
            'kiosk_device_token' => $ownToken,
        ]))
            ->assertOk()
            ->assertJsonPath('status', 'synced');

        $item = MobileCheckInQueueItem::query()->where('event_uuid', 'kiosk-own')->firstOrFail();
        self::assertNotNull($item->kiosk_device_id);
        self::assertSame((int) $this->companyA->id, (int) $item->kioskDevice->company_id);
    }

    public function test_direction_conflict_leaves_timesheet_unchanged(): void
    {
        $this->postJson(route('attendance.mobile-check-in.store'), self::payload('dir-in', 'in', '2026-11-27 08:03:00'))
            ->assertOk()
            ->assertJsonPath('status', 'synced');

        $this->postJson(route('attendance.mobile-check-in.store'), self::payload('dir-out-early', 'out', '2026-11-27 07:30:00'))
            ->assertOk()
            ->assertJsonPath('status', 'conflict')
            ->assertJsonPath('conflict_reason', 'out_before_in');

        $record = AttendanceRecord::query()->where('employee_id', $this->employeeA->id)->firstOrFail();
        self::assertSame('2026-11-27 08:03:00', $record->clock_in_at->toDateTimeString());
        self::assertNull($record->clock_out_at);

        $this->assertDatabaseHas('mobile_checkin_queue_items', [
            'event_uuid' => 'dir-out-early',
            'status' => 'conflict',
        ]);
        self::assertNotNull(AuditLog::query()->where('action', 'attendance.mobile_checkin.conflict')->first());
    }

    public function test_two_tenants_are_isolated_by_company_id(): void
    {
        $payload = self::payload('shared-uuid', 'in', '2026-11-27 08:15:00');

        $this->postJson(route('attendance.mobile-check-in.store'), $payload)
            ->assertOk()
            ->assertJsonPath('status', 'synced');

        $this->actingAs($this->userB)
            ->postJson(route('attendance.mobile-check-in.store'), $payload)
            ->assertOk()
            ->assertJsonPath('status', 'synced');

        $items = MobileCheckInQueueItem::query()->where('event_uuid', 'shared-uuid')->orderBy('company_id')->get();
        self::assertCount(2, $items);
        self::assertSame([(int) $this->companyA->id, (int) $this->companyB->id], $items->pluck('company_id')->map(fn ($id) => (int) $id)->all());
        self::assertSame([(int) $this->employeeA->id, (int) $this->employeeB->id], $items->pluck('employee_id')->map(fn ($id) => (int) $id)->all());

        self::assertSame(1, AttendanceRecord::query()->where('employee_id', $this->employeeA->id)->count());
        self::assertSame(1, AttendanceRecord::query()->where('employee_id', $this->employeeB->id)->count());

        $this->actingAs($this->userA)
            ->postJson(route('attendance.mobile-check-in.store'), $payload)
            ->assertOk()
            ->assertJsonPath('status', 'duplicate');

        self::assertSame(2, MobileCheckInQueueItem::query()->where('event_uuid', 'shared-uuid')->count());
    }

    public function test_geolocation_permission_follows_mobile_checkin_flag(): void
    {
        config()->set('corpms.mobile.check_in_enabled', false);
        $off = $this->get('/')->assertOk()->headers->get('Permissions-Policy');
        self::assertIsString($off);
        self::assertStringContainsString('geolocation=()', $off);

        config()->set('corpms.mobile.check_in_enabled', true);
        $on = $this->get('/')->assertOk()->headers->get('Permissions-Policy');
        self::assertIsString($on);
        self::assertStringContainsString('geolocation=(self)', $on);
        self::assertStringContainsString('camera=(self)', $on);
        self::assertStringContainsString('display-capture=(self)', $on);
    }

    public function test_client_script_uses_idb_no_store_csrf_and_does_not_store_secrets(): void
    {
        $script = (string) file_get_contents(public_path('assets/js/mobile-checkin.js'));

        self::assertStringContainsString('indexedDB.open(DB_NAME, 1)', $script);
        self::assertStringContainsString("{ keyPath: 'event_uuid' }", $script);
        self::assertStringContainsString("cache: 'no-store'", $script);
        self::assertStringContainsString("'X-CSRF-TOKEN'", $script);
        self::assertStringContainsString("window.addEventListener('online'", $script);
        self::assertStringContainsString("'corpms:flush-mobile-checkin'", $script);
        self::assertStringContainsString('config.geofenceEnabled', $script);
        // Ни токен киоска, ни CSRF не попадают в IndexedDB.
        self::assertStringNotContainsString('kiosk_device_token', $script);
        self::assertStringNotContainsString('putItem({ token', $script);
    }

    /**
     * @return array{Company, Employee, User}
     */
    private function makeTenant(string $name, string $code, string $employeeNo, string $email): array
    {
        $company = Company::create(['name' => $name, 'code' => $code]);
        $user = User::factory()->create(['email' => $email]);
        $employee = Employee::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'employee_no' => $employeeNo,
            'first_name' => 'Bumi',
            'last_name' => 'Test',
            'status' => 'active',
        ]);
        $employee->roles()->attach(Role::query()->where('slug', 'employee')->value('id'));

        return [$company, $employee, $user];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function payload(string $uuid, string $direction, string $timestamp, array $extra = []): array
    {
        return array_merge([
            'event_uuid' => $uuid,
            'direction' => $direction,
            'timestamp' => $timestamp,
        ], $extra);
    }
}
