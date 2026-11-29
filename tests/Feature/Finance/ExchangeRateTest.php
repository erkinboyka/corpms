<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domains\Finance\Services\ExchangeRateService;
use App\Domains\Finance\Services\FinanceService;
use App\Models\Company;
use App\Models\FinAccount;
use App\Models\FinBudget;
use App\Models\FinTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * FIN-02: внешние курсы и конвертация в базовую валюту компании.
 * Сеть в тестах запрещена (TestCase::Http::preventStrayRequests).
 */
class ExchangeRateTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-11-30';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.default', 'array');
        Cache::flush();
        config()->set('fx.enabled', true);
        config()->set('fx.endpoint', 'https://fx.example.test/rates');
        config()->set('fx.api_key', '');
        config()->set('fx.allowed_hosts', ['fx.example.test']);
        config()->set('fx.timeout', 5);
        config()->set('fx.cache_ttl', 3600);
    }

    /** @return array<string, mixed> */
    private function payload(string $date = self::DATE, string $base = 'USD', string $quote = 'TJS', mixed $rate = 12.34): array
    {
        return ['date' => $date, 'base' => $base, 'quote' => $quote, 'rate' => $rate];
    }

    public function test_guard_rejects_non_allowlisted_host_without_http(): void
    {
        config()->set('fx.endpoint', 'https://evil.example.test/rates');
        Http::fake();

        self::assertNull(app(ExchangeRateService::class)->rate('USD', 'TJS', self::DATE, 1));
        Http::assertNothingSent();
    }

    public function test_valid_response_is_cached_and_reused_per_date_and_pair(): void
    {
        config()->set('fx.api_key', 'fx-secret');
        Http::fake([
            'fx.example.test/*' => Http::response($this->payload(), 200),
        ]);

        $service = app(ExchangeRateService::class);
        self::assertSame(12.34, $service->rate('usd', 'tjs', self::DATE, 7));
        self::assertSame(12.34, $service->rate('USD', 'TJS', self::DATE, 7));
        Http::assertSentCount(1);
        Http::assertSent(static function (Request $request): bool {
            return $request->method() === 'GET'
                && $request['date'] === '2026-11-30'
                && $request['base'] === 'USD'
                && $request['quote'] === 'TJS'
                && $request->hasHeader('X-Api-Key', 'fx-secret');
        });

        // Другой тенант не пользуется чужим кэшем.
        self::assertSame(12.34, $service->rate('USD', 'TJS', self::DATE, 8));
        Http::assertSentCount(2);
    }

    public function test_broken_responses_return_null_and_are_not_cached(): void
    {
        Http::fakeSequence()
            ->push('', 500)
            ->push($this->payload(date: '2026-11-29'))
            ->push($this->payload(base: 'EUR'))
            ->push($this->payload(quote: 'RUB'))
            ->push($this->payload(rate: 0))
            ->push($this->payload(rate: -1.5))
            ->push($this->payload(rate: '12.34'))
            ->push($this->payload() + ['extra' => true])
            ->push('not json')
            ->push($this->payload());

        $service = app(ExchangeRateService::class);
        for ($i = 0; $i < 9; $i++) {
            self::assertNull($service->rate('USD', 'TJS', self::DATE, 1));
        }

        // Ошибки не кэшируются: следующий корректный ответ всё ещё читается.
        self::assertSame(12.34, $service->rate('USD', 'TJS', self::DATE, 1));
        Http::assertSentCount(10);
    }

    public function test_failed_lookup_never_falls_back_to_another_date(): void
    {
        Http::fakeSequence()
            ->push($this->payload())
            ->push('', 503)
            ->push('', 503);

        $service = app(ExchangeRateService::class);
        self::assertSame(12.34, $service->rate('USD', 'TJS', self::DATE, 1));
        self::assertNull($service->rate('USD', 'TJS', '2026-12-01', 1));
        self::assertNull($service->convert(10.0, 'USD', 'TJS', '2026-12-01', 1));
    }

    public function test_conversion_rounds_to_two_decimals(): void
    {
        Http::fake([
            'fx.example.test/*' => Http::response($this->payload(rate: 12.3456), 200),
        ]);

        self::assertSame(37.04, app(ExchangeRateService::class)->convert(3.0, 'USD', 'TJS', self::DATE, 1));
    }

    public function test_same_currency_never_uses_network_even_when_fx_is_enabled(): void
    {
        Http::fake();

        $service = app(ExchangeRateService::class);
        self::assertSame(1.0, $service->rate('usd', 'USD', self::DATE, 1));
        self::assertSame(100.0, $service->convert(100.0, 'USD', 'USD', self::DATE, 1));
        Http::assertNothingSent();
    }

    public function test_metrics_convert_into_company_base_currency_when_enabled(): void
    {
        $company = Company::create(['name' => 'FX Co', 'code' => 'fxco', 'base_currency' => 'TJS']);
        $account = FinAccount::create(['company_id' => $company->id, 'name' => 'USD bank',
            'kind' => 'bank', 'currency' => 'USD', 'opening_balance' => 100]);
        foreach ([['income', 20], ['expense', 5]] as [$direction, $amount]) {
            FinTransaction::create(['company_id' => $company->id, 'account_id' => $account->id,
                'direction' => $direction, 'amount' => $amount, 'occurred_at' => '2026-11-15', 'source' => 'manual']);
        }
        FinBudget::create(['company_id' => $company->id, 'period' => '2026-11-01',
            'direction' => 'expense', 'planned_amount' => 100]);
        Http::fake([
            'fx.example.test/*' => Http::response($this->payload(rate: 12.5), 200),
        ]);

        $metrics = app(FinanceService::class)->metrics($company->id, '2026-11');

        self::assertSame('TJS', $metrics['base_currency']);
        self::assertSame(['balance' => 115.0, 'income' => 20.0, 'expense' => 5.0, 'profit' => 15.0],
            $metrics['by_currency']['USD']);
        self::assertSame(1437.5, $metrics['base_currency_totals']['balance']);
        self::assertSame(250.0, $metrics['base_currency_totals']['income']);
        self::assertSame(62.5, $metrics['base_currency_totals']['expense']);
        self::assertSame(187.5, $metrics['base_currency_totals']['profit']);
        // Legacy-документы валюты не имеют — курс к ним не применяется.
        self::assertNull($metrics['base_currency_totals']['unpaid']);
        self::assertNull($metrics['base_currency_totals']['budget_planned']);

        $budget = app(FinanceService::class)->budgetsWithActual($company->id, '2026-11')->sole();
        self::assertSame('TJS', $budget->base_currency);
        self::assertSame(62.5, $budget->actual_in_base_currency);
        self::assertNull($budget->planned_in_base_currency);
    }

    public function test_missing_rate_or_disabled_fx_keeps_converted_totals_null(): void
    {
        $company = Company::create(['name' => 'Mixed Co', 'code' => 'mixedco', 'base_currency' => 'TJS']);
        $usd = FinAccount::create(['company_id' => $company->id, 'name' => 'USD',
            'kind' => 'bank', 'currency' => 'USD', 'opening_balance' => 100]);
        FinAccount::create(['company_id' => $company->id, 'name' => 'RUB',
            'kind' => 'bank', 'currency' => 'RUB', 'opening_balance' => 100]);
        Http::fake([
            'fx.example.test/*' => Http::response($this->payload(rate: 12.5), 200),
        ]);

        $finance = app(FinanceService::class);
        $metrics = $finance->metrics($company->id, '2026-11');
        self::assertNull($metrics['balance']);
        self::assertSame(100.0, $metrics['by_currency']['RUB']['balance']);
        self::assertNull($metrics['base_currency_totals']['balance']);
        self::assertNull($metrics['base_currency_totals']['profit']);

        config()->set('fx.enabled', false);
        Http::fake();
        $disabled = $finance->metrics($company->id, '2026-11');
        self::assertNull($disabled['base_currency_totals']['income']);
        Http::assertNothingSent();

        // Исходная семантика по валютам не изменилась.
        self::assertSame(100.0, $disabled['by_currency']['USD']['balance']);
        self::assertTrue($disabled['mixed_currencies']);
    }
}
