<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Domains\Biometric\Services\BiometricConsentService;
use App\Domains\Biometric\Services\BiometricService;
use App\Models\BiometricDevice;
use App\Models\BiometricEnrollment;
use App\Models\BiometricProfile;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P0-4: согласие на биометрию, версия политики, отзыв и альтернативный доступ.
 */
final class BiometricConsentTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->company = Company::create(['name' => 'Consent Co', 'code' => 'consentco']);
        $this->admin = User::factory()->create();
        $adminEmployee = $this->makeEmployee('ADM-1', 'Админ', 'Согласий', $this->admin->id, 'super_admin');
        self::assertSame($this->company->id, $adminEmployee->company_id);
        $this->employee = $this->makeEmployee('EMP-1', 'Иван', 'Сотрудников', User::factory()->create()->id, 'employee');

        $this->actingAs($this->admin);
    }

    private function makeEmployee(string $no, string $first, string $last, int $userId, string $role): Employee
    {
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $userId,
            'employee_no' => $no,
            'first_name' => $first,
            'last_name' => $last,
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', $role)->value('id'),
        ]);

        return $employee;
    }

    private function device(): BiometricDevice
    {
        return BiometricDevice::query()->create([
            'company_id' => $this->company->id,
            'name' => 'Face terminal',
            'serial_number' => 'SN-CONSENT-'.uniqid(),
            'device_type' => 'face_terminal',
            'vendor' => 'generic',
            'direction' => 'both',
            'status' => 'online',
            'api_token_hash' => hash('sha256', 'x'),
        ]);
    }

    /** @return array<string, mixed> */
    private function enrollPayload(BiometricDevice $device): array
    {
        return [
            'employee_id' => $this->employee->id,
            'device_id' => $device->id,
            'vendor' => 'generic',
            'template_ref' => 'tpl://consent/1',
            'template_hash' => hash('sha256', 'template'),
        ];
    }

    public function test_enroll_is_blocked_without_active_consent(): void
    {
        $device = $this->device();

        $this->post('/biometrics/profiles', $this->enrollPayload($device))
            ->assertRedirect()
            ->assertSessionHasErrors(['employee_id']);

        self::assertSame(0, BiometricProfile::query()->count());
        self::assertSame(0, BiometricEnrollment::query()->count());
    }

    public function test_consent_is_recorded_with_policy_version_and_allows_enroll(): void
    {
        $device = $this->device();
        $consent = app(BiometricConsentService::class)->grant($this->employee, $this->admin, 'admin', 'act://1');

        self::assertSame('1.0', $consent->policy_version);
        self::assertSame('active', $consent->status);
        self::assertNotNull($consent->granted_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'biometry.consent.granted',
            'object_id' => $consent->id,
            'company_id' => $this->company->id,
        ]);

        $this->post('/biometrics/profiles', $this->enrollPayload($device))->assertRedirect()->assertSessionDoesntHaveErrors();

        self::assertSame(1, BiometricProfile::query()->count());
        self::assertSame(1, BiometricEnrollment::query()->count());
    }

    public function test_consent_can_be_granted_and_revoked_via_http(): void
    {
        $this->post('/biometrics/consent/'.$this->employee->id, [
            'consent_confirmed' => 1,
            'evidence_ref' => 'act://paper-7',
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $service = app(BiometricConsentService::class);
        self::assertTrue($service->hasActive($this->employee));

        $this->post('/biometrics/consent/'.$this->employee->id.'/revoke', [
            'reason' => 'сотрудник отозвал согласие',
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        self::assertFalse($service->hasActive($this->employee));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'biometry.consent.revoked',
            'object_id' => $this->employee->id,
        ]);
    }

    public function test_revocation_disables_profile_and_blocks_biometric_event(): void
    {
        [, $token] = app(BiometricService::class)->registerDevice([
            'company_id' => $this->company->id,
            'name' => 'Consent terminal',
            'serial_number' => 'SN-CONSENT-API',
            'device_type' => 'face_terminal',
            'vendor' => 'generic',
            'direction' => 'both',
        ]);

        $consents = app(BiometricConsentService::class);
        $consents->grant($this->employee, $this->admin);
        app(BiometricService::class)->enrollProfile($this->employee, 'generic', 'tpl://1', hash('sha256', 'tpl'));
        $profile = BiometricProfile::query()->where('employee_id', $this->employee->id)->firstOrFail();
        self::assertSame('enrolled', $profile->status->value);

        $consents->revoke($this->employee, $this->admin);
        self::assertSame('disabled', $profile->fresh()->status->value);

        $this->postJson('/api/v1/biometric/device/events', [
            'event_uuid' => 'evt-consent-1',
            'employee_no' => $this->employee->employee_no,
            'direction' => 'in',
            'timestamp' => now()->toDateTimeString(),
            'liveness' => true,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('status', 'consent_required');
    }

    public function test_policy_version_change_requires_new_consent(): void
    {
        $consents = app(BiometricConsentService::class);
        $old = $consents->grant($this->employee, $this->admin);
        self::assertSame('1.0', $old->policy_version);
        self::assertTrue($consents->hasActive($this->employee));

        config()->set('corpms.biometric.consent_policy_version', '1.1');
        // SettingsService мемоизирует значение на время запроса — берём свежий инстанс.
        self::assertFalse(app(BiometricConsentService::class)->hasActive($this->employee));

        $this->post('/biometrics/profiles', $this->enrollPayload($this->device()))
            ->assertRedirect()
            ->assertSessionHasErrors(['employee_id']);

        $new = app(BiometricConsentService::class)->grant($this->employee, $this->admin);
        self::assertSame('1.1', $new->policy_version);
        self::assertSame('revoked', $old->fresh()->status);
        self::assertTrue(app(BiometricConsentService::class)->hasActive($this->employee));
    }

    public function test_printable_agreement_shows_policy_and_alternatives(): void
    {
        app(BiometricConsentService::class)->grant($this->employee, $this->admin);

        $this->get('/biometrics/consent/'.$this->employee->id.'/print')
            ->assertOk()
            ->assertSee('1.0')
            ->assertSee('Иван')
            ->assertSee(__('Альтернативные способы отметки'))
            ->assertSee(__('Согласие зафиксировано'));
    }

    public function test_foreign_employee_is_rejected(): void
    {
        $foreignCompany = Company::create(['name' => 'Other', 'code' => 'consentother']);
        $foreign = Employee::create([
            'company_id' => $foreignCompany->id,
            'user_id' => User::factory()->create()->id,
            'employee_no' => 'F-1',
            'first_name' => 'Чужой',
            'last_name' => 'Сотрудник',
            'status' => 'active',
        ]);

        $this->post('/biometrics/consent/'.$foreign->id, ['consent_confirmed' => 1])->assertForbidden();
        $this->get('/biometrics/consent/'.$foreign->id.'/print')->assertForbidden();
        self::assertNull(app(BiometricConsentService::class)->activeFor($foreign));
    }
}
