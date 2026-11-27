<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Domains\Notifications\Services\NotificationPreferenceService;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\AppNotification;
use App\Models\Company;
use App\Models\Employee;
use App\Models\NotificationDigestItem;
use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * P1-3: пользовательские настройки доставки, дайджест, тихие часы,
 * дедупликация и rate-limit в центральной шине уведомлений.
 */
final class NotificationPreferencesTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Company $otherCompany;

    protected User $user;

    protected Employee $employee;

    protected User $otherUser;

    protected Employee $otherEmployee;

    protected NotificationService $notifications;

    protected NotificationPreferenceService $preferences;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-27 10:00:00'));

        $this->company = Company::create(['name' => 'Notify Co', 'code' => 'notifyco']);
        $this->otherCompany = Company::create(['name' => 'Other Notify Co', 'code' => 'othernotify']);

        $this->user = User::factory()->create(['name' => 'Иван Настройщик']);
        $this->employee = $this->employee($this->company, $this->user->id, 'NPR-1');
        $this->otherUser = User::factory()->create(['name' => 'Чужой Сотрудник']);
        $this->otherEmployee = $this->employee($this->otherCompany, $this->otherUser->id, 'NPR-2');

        $this->notifications = app(NotificationService::class);
        $this->preferences = app(NotificationPreferenceService::class);

        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_user_can_read_and_update_own_preferences_and_change_is_audited(): void
    {
        $this->get(route('notifications.preferences'))
            ->assertOk()
            ->assertSee('Настройки уведомлений')
            ->assertSee('Код для подписи')
            ->assertDontSee('Чужой Сотрудник');

        $this->put(route('notifications.preferences.update'), [
            'preferences' => [
                'app' => [
                    '*' => $this->wildcardFields(),
                    'attendance.late' => ['enabled' => 0],
                ],
            ],
        ])->assertRedirect(route('notifications.preferences'));

        $this->assertDatabaseHas('notification_preferences', [
            'employee_id' => $this->employee->id,
            'channel' => 'app',
            'type' => '*',
            'digest_mode' => 'instant',
        ]);
        $this->assertDatabaseHas('notification_preferences', [
            'employee_id' => $this->employee->id,
            'channel' => 'app',
            'type' => 'attendance.late',
            'enabled' => false,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $this->company->id,
            'action' => 'notification.preferences.updated',
            'object_type' => 'employee',
            'object_id' => $this->employee->id,
        ]);
    }

    public function test_critical_types_cannot_be_disabled_or_tuned(): void
    {
        foreach ([NotificationPreferenceService::TYPE_SIGNATURE_OTP, NotificationPreferenceService::TYPE_2FA_LOCKED] as $type) {
            $this->put(route('notifications.preferences.update'), [
                'preferences' => [
                    'app' => [$type => ['enabled' => 0]],
                    'telegram' => [$type => ['enabled' => 0]],
                ],
            ])->assertSessionHasErrors('preferences.app.'.$type);
        }

        $this->assertDatabaseMissing('notification_preferences', [
            'type' => NotificationPreferenceService::TYPE_SIGNATURE_OTP,
        ]);
        $this->assertDatabaseMissing('notification_preferences', [
            'type' => NotificationPreferenceService::TYPE_2FA_LOCKED,
        ]);
    }

    public function test_disabled_type_and_channel_wildcard_suppress_delivery(): void
    {
        $this->preferences->update($this->employee, [
            'app' => [
                '*' => $this->wildcardFields(),
                'attendance.late' => ['enabled' => 0],
            ],
        ], $this->user);

        self::assertNull($this->notifications->notify($this->employee, 'attendance.late', 'Опоздание'));
        $this->assertDatabaseMissing('attendance_notifications', [
            'recipient_id' => $this->employee->id,
            'type' => 'attendance.late',
        ]);

        // Другое событие того же канала остаётся включённым.
        self::assertNotNull($this->notifications->notify($this->employee, 'attendance.offsite.approved', 'Согласовано'));

        $this->preferences->update($this->employee, [
            'app' => ['*' => ['enabled' => 0] + $this->wildcardFields()],
        ], $this->user);

        self::assertNull($this->notifications->notify($this->employee, 'attendance.correction.decided', 'Корректировка'));
        $this->assertDatabaseMissing('attendance_notifications', [
            'recipient_id' => $this->employee->id,
            'type' => 'attendance.correction.decided',
        ]);
    }

    public function test_critical_notifications_bypass_all_preferences(): void
    {
        $this->preferences->update($this->employee, [
            'app' => ['*' => ['enabled' => 0, 'digest_mode' => 'daily'] + $this->wildcardFields()],
        ], $this->user);

        self::assertNotNull($this->notifications->notify(
            $this->employee,
            NotificationPreferenceService::TYPE_SIGNATURE_OTP,
            'Код для подписи',
        ));
        self::assertNotNull($this->notifications->notify(
            $this->employee,
            NotificationPreferenceService::TYPE_2FA_LOCKED,
            'Блокировка 2FA',
        ));

        $this->assertDatabaseHas('attendance_notifications', [
            'recipient_id' => $this->employee->id,
            'type' => NotificationPreferenceService::TYPE_SIGNATURE_OTP,
        ]);
        $this->assertDatabaseHas('attendance_notifications', [
            'recipient_id' => $this->employee->id,
            'type' => NotificationPreferenceService::TYPE_2FA_LOCKED,
        ]);
        $this->assertSame(0, NotificationDigestItem::query()->where('employee_id', $this->employee->id)->count());
    }

    public function test_daily_digest_is_queued_and_flushed_once(): void
    {
        $this->preferences->update($this->employee, [
            'app' => ['*' => ['digest_mode' => 'daily'] + $this->wildcardFields()],
        ], $this->user);

        self::assertNull($this->notifications->notify($this->employee, 'attendance.late', 'Опоздание', 'На 7 мин'));
        $this->assertDatabaseMissing('attendance_notifications', [
            'recipient_id' => $this->employee->id,
            'type' => 'attendance.late',
        ]);
        $this->assertDatabaseHas('notification_digest_items', [
            'employee_id' => $this->employee->id,
            'type' => 'attendance.late',
            'channel' => 'app',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-11-28 08:01:00'));
        $this->artisan('notifications:digest')->assertExitCode(0);

        $digest = AppNotification::query()
            ->where('recipient_id', $this->employee->id)
            ->where('type', 'notification.digest')
            ->firstOrFail();
        self::assertStringContainsString('Опоздание', (string) $digest->body);
        self::assertSame(0, NotificationDigestItem::query()->where('employee_id', $this->employee->id)->count());
    }

    public function test_quiet_hours_defers_until_period_ends(): void
    {
        $this->preferences->update($this->employee, [
            'app' => ['*' => [
                'quiet_from' => '22:00',
                'quiet_to' => '07:00',
            ] + $this->wildcardFields()],
        ], $this->user);

        Carbon::setTestNow(Carbon::parse('2026-11-27 23:00:00'));
        self::assertNull($this->notifications->notify($this->employee, 'attendance.late', 'Ночное опоздание'));

        $item = NotificationDigestItem::query()->where('employee_id', $this->employee->id)->firstOrFail();
        self::assertSame('2026-11-28 07:00:00', $item->available_at->toDateTimeString());

        Carbon::setTestNow(Carbon::parse('2026-11-28 07:01:00'));
        $this->artisan('notifications:digest')->assertExitCode(0);

        $this->assertDatabaseHas('attendance_notifications', [
            'recipient_id' => $this->employee->id,
            'type' => 'notification.digest',
        ]);
    }

    public function test_duplicate_events_and_rate_limit_are_suppressed(): void
    {
        self::assertNotNull($this->notifications->notify($this->employee, 'attendance.late', 'Опоздание', 'На 5 мин'));
        self::assertNull($this->notifications->notify($this->employee, 'attendance.late', 'Опоздание', 'На 5 мин'));
        self::assertSame(1, AppNotification::query()->where('recipient_id', $this->employee->id)->count());

        for ($i = 1; $i <= 25; $i++) {
            $this->notifications->notify($this->employee, 'attendance.late', 'Опоздание №'.$i);
        }

        // Лимит 20 на канал в часе: исходное + 19 уникальных, остальные подавлены.
        self::assertSame(20, AppNotification::query()->where('recipient_id', $this->employee->id)->count());
    }

    public function test_other_tenant_cannot_mutate_our_preferences(): void
    {
        $this->preferences->update($this->employee, [
            'app' => ['*' => $this->wildcardFields()],
        ], $this->user);

        $this->actingAs($this->otherUser)->put(route('notifications.preferences.update'), [
            'preferences' => [
                'app' => [
                    '*' => ['enabled' => 0] + $this->wildcardFields(),
                    'attendance.late' => ['enabled' => 0],
                ],
            ],
        ])->assertRedirect(route('notifications.preferences'));

        $this->assertDatabaseHas('notification_preferences', [
            'employee_id' => $this->employee->id,
            'channel' => 'app',
            'type' => '*',
            'enabled' => true,
        ]);
        $this->assertDatabaseMissing('notification_preferences', [
            'employee_id' => $this->employee->id,
            'type' => 'attendance.late',
        ]);
        $this->assertDatabaseHas('notification_preferences', [
            'employee_id' => $this->otherEmployee->id,
            'channel' => 'app',
            'type' => '*',
            'enabled' => false,
        ]);
    }

    protected function employee(Company $company, int $userId, string $number): Employee
    {
        return Employee::create([
            'company_id' => $company->id,
            'user_id' => $userId,
            'employee_no' => $number,
            'first_name' => 'Сотрудник',
            'last_name' => 'Уведомлений',
            'status' => 'active',
        ]);
    }

    /** @return array<string, string|int> */
    protected function wildcardFields(): array
    {
        return [
            'enabled' => 1,
            'digest_mode' => NotificationPreferenceService::DIGEST_INSTANT,
            'quiet_from' => '',
            'quiet_to' => '',
            'muted_until' => '',
            'timezone_override' => '',
        ];
    }
}
