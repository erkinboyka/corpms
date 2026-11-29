<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Консервативный SW: только версионированные статические файлы витрины.
 * HTML, аутентификация и данные не попадают в кэш и не регистрируются.
 *
 * P2-1 добавляет публичный манифест и background sync для очереди мобильных
 * отметок, не расширяя кэшируемые типы запросов.
 */
final class ServiceWorkerTest extends TestCase
{
    use RefreshDatabase;

    public function test_script_is_public_and_has_no_cache_headers(): void
    {
        config()->set('corpms.service_worker.enabled', true);

        $response = $this->get('/sw.js')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/javascript; charset=utf-8');

        self::assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));

        $script = $response->getContent();

        self::assertStringContainsString('const ENABLED = true;', $script);
        self::assertStringContainsString("request.method !== 'GET'", $script);
        self::assertStringContainsString('url.origin !== self.location.origin', $script);
        self::assertStringContainsString('VERSIONED_QUERY', $script);
        self::assertStringContainsString('FINGERPRINTED', $script);
        self::assertStringContainsString('registration.unregister()', $script);

        // P2-1: фоновая синхронизация только будит открытые страницы.
        self::assertStringContainsString("self.addEventListener('sync'", $script);
        self::assertStringContainsString('MOBILE_ENABLED', $script);
        self::assertStringContainsString('event.tag !== SYNC_TAG', $script);
        self::assertStringContainsString("type: 'corpms:flush-mobile-checkin'", $script);

        // Никаких веток для HTML/навигации/данных.
        self::assertStringNotContainsString('navigate', $script);
        self::assertStringNotContainsString('/login', $script);
        self::assertStringNotContainsString('/api/', $script);
        self::assertStringNotContainsString('/dashboard', $script);
    }

    public function test_disabled_flag_unregisters_existing_worker(): void
    {
        config()->set('corpms.service_worker.enabled', false);

        $script = $this->get('/sw.js')->assertOk()->getContent();

        self::assertStringContainsString('const ENABLED = false;', $script);
        self::assertStringContainsString('registration.unregister()', $script);
    }

    public function test_manifest_is_public_no_cache_and_uses_configured_brand(): void
    {
        config()->set('brand.name', null);

        $response = $this->get(route('pwa.manifest'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json');

        self::assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
        $response->assertJsonPath('name', 'BM Systems')
            ->assertJsonPath('short_name', 'BM Systems')
            ->assertJsonPath('start_url', '/')
            ->assertJsonPath('scope', '/')
            ->assertJsonPath('display', 'standalone')
            ->assertJsonPath('theme_color', '#0d6efd')
            ->assertJsonPath('icons.0.src', '/icons/icon-192.png')
            ->assertJsonPath('icons.0.sizes', '192x192')
            ->assertJsonPath('icons.0.type', 'image/png')
            ->assertJsonPath('icons.1.src', '/icons/icon-512.png')
            ->assertJsonPath('icons.1.sizes', '512x512')
            ->assertJsonPath('icons.1.type', 'image/png');

        config()->set('brand.name', 'Bumi Corp');
        $this->get(route('pwa.manifest'))
            ->assertOk()
            ->assertJsonPath('name', 'Bumi Corp')
            ->assertJsonPath('short_name', 'Bumi Corp');
    }

    public function test_registration_is_only_on_public_landing_and_enabled_app_pages(): void
    {
        config()->set('corpms.service_worker.enabled', true);
        config()->set('corpms.pwa.enabled', false);

        $landing = $this->get('/')->assertOk()->getContent();
        self::assertStringContainsString("register('/sw.js'", $landing);

        // Форма входа остаётся вне offline-контура независимо от флагов.
        $login = $this->get('/login')->assertOk()->getContent();
        self::assertStringNotContainsString("register('/sw.js'", $login);

        config()->set('corpms.service_worker.enabled', false);
        config()->set('corpms.pwa.enabled', false);
        $landingOff = $this->get('/')->assertOk()->getContent();
        self::assertStringNotContainsString("register('/sw.js'", $landingOff);

        // При включённом PWA приватная страница приложения уже может регистрировать SW.
        config()->set('corpms.pwa.enabled', true);
        config()->set('corpms.mobile.check_in_enabled', true);
        $this->seed(RbacSeeder::class);

        $company = Company::create(['name' => 'SW Co', 'code' => 'swco']);
        $user = User::factory()->create();
        $employee = Employee::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'employee_no' => 'SW-1',
            'first_name' => 'Bumi',
            'last_name' => 'Tester',
            'status' => 'active',
        ]);
        $employee->roles()->attach(Role::query()->where('slug', 'employee')->value('id'));

        $appPage = $this->actingAs($user)
            ->get(route('attendance.mobile-check-in'))
            ->assertOk()
            ->getContent();

        self::assertStringContainsString("register('/sw.js'", $appPage);
    }
}
