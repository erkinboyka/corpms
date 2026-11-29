<?php

declare(strict_types=1);

namespace Tests\Feature\Hr;

use App\Domains\Attendance\Services\AttendanceService;
use App\Domains\Biometric\Services\BiometricService;
use App\Domains\Biometric\Services\TerminalAcceptanceService;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\BiometricDevice;
use App\Models\BiometricEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\ScheduleShift;
use App\Models\TerminalAcceptance;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Shared\Enums\AttendanceStatus;
use App\Shared\Enums\TerminalAcceptanceStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use LogicException;
use Tests\TestCase;

final class Hr03ShiftAndTerminalTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Employee $adminEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'Shift Co', 'code' => 'shiftco']);
        $this->admin = User::factory()->create();
        $this->adminEmployee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'employee_no' => 'HR-ADM',
            'first_name' => 'Админ',
            'last_name' => 'Кадры',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $this->adminEmployee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);
        $this->actingAs($this->admin);
    }

    public function test_night_shift_crosses_midnight_and_keeps_single_attendance_day(): void
    {
        $schedule = $this->schedule();
        ScheduleShift::create([
            'work_schedule_id' => $schedule->id,
            'date' => '2026-11-30',
            'start_time' => '22:00:00',
            'end_time' => '06:00:00',
            'is_night' => true,
            'crosses_midnight' => true,
        ]);
        $employee = $this->employee($schedule);
        $service = new AttendanceService;

        $service->applyEvent($employee, $this->event($employee, 'night-in', '2026-11-30 22:05:00', 'in'));
        $record = $service->applyEvent($employee, $this->event($employee, 'night-out', '2026-12-01 06:00:00', 'out'));

        self::assertSame('2026-11-30', $record->date->toDateString());
        self::assertSame(AttendanceStatus::OnTime, $record->status);
        self::assertSame(480, $record->scheduled_minutes);
        self::assertSame(475, $record->worked_minutes);
        self::assertSame(0, $record->late_minutes);
        self::assertTrue($record->schedule_snapshot['is_night']);
        self::assertTrue($record->schedule_snapshot['crosses_midnight']);
        self::assertSame('2026-12-01', $record->schedule_snapshot['end_date']);
        self::assertSame(0, AttendanceRecord::query()->where('employee_id', $employee->id)->where('date', '2026-12-01')->count());
    }

    public function test_weekly_shift_makes_saturday_working(): void
    {
        $schedule = $this->schedule();
        ScheduleShift::create([
            'work_schedule_id' => $schedule->id,
            'day_of_week' => 6,
            'start_time' => '10:00:00',
            'end_time' => '18:00:00',
        ]);
        $employee = $this->employee($schedule);
        $service = new AttendanceService;

        $service->applyEvent($employee, $this->event($employee, 'sat-in', '2026-11-28 10:05:00', 'in'));
        $record = $service->applyEvent($employee, $this->event($employee, 'sat-out', '2026-11-28 18:00:00', 'out'));

        self::assertSame(AttendanceStatus::OnTime, $record->status);
        self::assertSame(480, $record->scheduled_minutes);
        self::assertSame(475, $record->worked_minutes);
    }

    public function test_terminal_acceptance_is_scoped_replayable_and_audited(): void
    {
        $device = $this->device('TERM-1');
        $checklist = ['connection' => true, 'identification' => true, 'test_event' => true];

        $this->post('/biometrics/devices/'.$device->id.'/accept', [
            'checklist' => $checklist,
            'event_id' => 'accept-1',
        ])->assertRedirect();

        $acceptance = TerminalAcceptance::query()->where('device_id', $device->id)->firstOrFail();
        self::assertSame(TerminalAcceptanceStatus::Accepted, $acceptance->status);
        self::assertSame($this->company->id, $acceptance->company_id);
        self::assertSame($this->adminEmployee->id, $acceptance->accepted_by);
        self::assertTrue(AuditLog::query()->where('action', 'terminal.accepted')->where('object_id', $acceptance->id)->exists());

        $this->post('/biometrics/devices/'.$device->id.'/accept', [
            'checklist' => $checklist,
            'event_id' => 'accept-1',
        ])->assertRedirect();
        self::assertSame(1, TerminalAcceptance::query()->where('device_id', $device->id)->count());
    }

    public function test_terminal_acceptance_rejects_failed_checklist(): void
    {
        $device = $this->device('TERM-2');

        $this->expectException(LogicException::class);
        app(TerminalAcceptanceService::class)->accept($device, $this->admin, [
            'connection' => true,
            'identification' => false,
        ]);
    }

    public function test_optional_gate_blocks_unaccepted_terminal_tokens(): void
    {
        config()->set('corpms.hr.require_terminal_acceptance', true);
        $device = $this->device('TERM-3');
        $token = 'hr03-token';
        $biometrics = new BiometricService;

        self::assertNull($biometrics->deviceByToken($token));

        app(TerminalAcceptanceService::class)->accept($device, $this->admin, [
            'connection' => true,
            'identification' => true,
            'test_event' => true,
        ]);

        self::assertNotNull($biometrics->deviceByToken($token));
    }

    private function schedule(): WorkSchedule
    {
        return WorkSchedule::create([
            'company_id' => $this->company->id,
            'name' => '09:00-18:00',
            'type' => 'standard',
            'work_days' => [1, 2, 3, 4, 5],
            'start_time' => '09:00:00',
            'end_time' => '18:00:00',
            'break_start' => null,
            'break_end' => null,
            'break_minutes' => 0,
            'grace_minutes' => 10,
        ]);
    }

    private function employee(WorkSchedule $schedule): Employee
    {
        return Employee::create([
            'company_id' => $this->company->id,
            'user_id' => User::factory()->create()->id,
            'employee_no' => 'HR-EMP',
            'first_name' => 'Иван',
            'last_name' => 'Сменщик',
            'status' => 'active',
            'work_schedule_id' => $schedule->id,
        ]);
    }

    private function event(Employee $employee, string $uuid, string $occurredAt, string $direction): BiometricEvent
    {
        return BiometricEvent::create([
            'device_id' => $this->device('HR-DEV')->id,
            'employee_id' => $employee->id,
            'event_uuid' => $uuid,
            'occurred_at' => Carbon::parse($occurredAt),
            'direction' => $direction,
            'raw_payload' => [],
            'processing_status' => 'pending',
        ]);
    }

    private function device(string $serial): BiometricDevice
    {
        return BiometricDevice::updateOrCreate([
            'serial_number' => $serial,
        ], [
            'company_id' => $this->company->id,
            'name' => 'Терминал '.$serial,
            'serial_number' => $serial,
            'api_token_hash' => hash('sha256', 'hr03-token'),
            'status' => 'online',
            'direction' => 'both',
        ]);
    }
}
