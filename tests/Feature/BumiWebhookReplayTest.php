<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Ai\Services\BumiAgentService;
use App\Models\BumiChannel;
use App\Models\BumiChannelMessage;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\User;
use App\Shared\Enums\BumiChannelType;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * P0-5: replay-window, подпись с timestamp/nonce, ротация токена и
 * visitor-ключ вне URL для публичных точек Bumi.
 */
final class BumiWebhookReplayTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->company = Company::create(['name' => 'Replay Co', 'code' => 'replayco']);
        $this->user = User::factory()->create(['email' => 'bumi-replay@corpms.demo']);
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'employee_no' => 'RP-1',
            'first_name' => 'Админ',
            'last_name' => 'Администратор',
            'status' => 'active',
        ]);
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', 'super_admin')->value('id'),
        ]);

        app(BumiAgentService::class)->ensureDefaults($this->company->id, $this->user->id);
        $this->actingAs($this->user);
        Queue::fake();
    }

    private function channel(BumiChannelType $type): BumiChannel
    {
        return BumiChannel::query()
            ->where('company_id', $this->company->id)
            ->where('type', $type->value)
            ->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function telegramPayload(int $messageId = 7): array
    {
        return [
            'update_id' => 100 + $messageId,
            'message' => [
                'message_id' => $messageId,
                'chat' => ['id' => 555],
                'text' => 'Здравствуйте!',
                'from' => ['first_name' => 'Мария'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function whatsappPayload(string $id, string $text): array
    {
        return [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'messages' => [[
                            'id' => $id,
                            'from' => '79990000000',
                            'type' => 'text',
                            'text' => ['body' => $text],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    private function postRaw(string $url, string $raw, array $extraHeaders = []): TestResponse
    {
        return $this->call('POST', $url, [], [], [], array_merge([
            'CONTENT_TYPE' => 'application/json',
        ], $extraHeaders), $raw);
    }

    /** @return array<string, string> */
    private function envelopeHeaders(string $raw, string $secret, ?int $timestamp = null, ?string $nonce = null): array
    {
        $timestamp ??= now()->getTimestamp();
        $nonce ??= 'bumi-nonce-'.bin2hex(random_bytes(12));

        return [
            'HTTP_X_BUMI_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_BUMI_NONCE' => $nonce,
            'HTTP_X_BUMI_SIGNATURE' => 'sha256='.hash_hmac(
                'sha256',
                $timestamp."\n".$nonce."\n".$raw,
                $secret,
            ),
        ];
    }

    private function whatsappChannel(): BumiChannel
    {
        $channel = $this->channel(BumiChannelType::WhatsApp);
        $channel->forceFill([
            'enabled' => true,
            'credentials' => [
                'app_secret' => 'app-secret-1234567890',
                'access_token' => 'token-123456',
                'phone_number_id' => '1111111111',
                'verify_token' => 'verify-me-123',
            ],
        ])->save();

        return $channel;
    }

    private function telegramChannel(): BumiChannel
    {
        $channel = $this->channel(BumiChannelType::Telegram);
        $channel->forceFill([
            'enabled' => true,
            'credentials' => [
                'bot_token' => '123456:ABCdef',
                'webhook_secret' => 'secret-token-123',
            ],
        ])->save();

        return $channel;
    }

    public function test_same_provider_webhook_cannot_be_replayed(): void
    {
        $channel = $this->telegramChannel();
        $raw = json_encode($this->telegramPayload(), JSON_UNESCAPED_UNICODE);
        $url = route('bumi.channel.webhook.telegram', $channel);
        $headers = ['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'secret-token-123'];

        $this->postRaw($url, $raw, $headers)
            ->assertOk()
            ->assertJsonPath('handled', true);
        $this->postRaw($url, $raw, $headers)->assertForbidden();

        self::assertSame(1, BumiChannelMessage::query()->where('channel_id', $channel->id)->count());
    }

    public function test_envelope_with_stale_timestamp_is_rejected_but_fresh_one_is_accepted(): void
    {
        $channel = $this->whatsappChannel();
        $url = route('bumi.channel.webhook.whatsapp', $channel);
        $raw = json_encode($this->whatsappPayload('wamid.fresh', 'Здравствуйте'), JSON_UNESCAPED_UNICODE);
        $secret = 'app-secret-1234567890';

        $this->postRaw($url, $raw, $this->envelopeHeaders($raw, $secret, now()->getTimestamp() - 400, 'nonce-stale-123456'))
            ->assertForbidden();
        self::assertSame(0, BumiChannelMessage::query()->where('channel_id', $channel->id)->count());

        $this->postRaw($url, $raw, $this->envelopeHeaders($raw, $secret, null, 'nonce-fresh-123456'))
            ->assertOk()
            ->assertJsonPath('handled', 1);
        self::assertSame(1, BumiChannelMessage::query()->where('channel_id', $channel->id)->count());
    }

    public function test_nonce_reuse_and_bad_signature_are_rejected(): void
    {
        $channel = $this->whatsappChannel();
        $url = route('bumi.channel.webhook.whatsapp', $channel);
        $secret = 'app-secret-1234567890';
        $timestamp = now()->getTimestamp();
        $nonce = 'nonce-reuse-123456';

        $firstRaw = json_encode($this->whatsappPayload('wamid.one', 'Первое'), JSON_UNESCAPED_UNICODE);
        $secondRaw = json_encode($this->whatsappPayload('wamid.two', 'Второе'), JSON_UNESCAPED_UNICODE);

        $this->postRaw($url, $firstRaw, $this->envelopeHeaders($firstRaw, $secret, $timestamp, $nonce))
            ->assertOk()
            ->assertJsonPath('handled', 1);

        // Тот же nonce с другим телом и корректным HMAC — повторная передача.
        $this->postRaw($url, $secondRaw, $this->envelopeHeaders($secondRaw, $secret, $timestamp, $nonce))
            ->assertForbidden();

        // Подпись от чужого секрета не проходит даже при свежем nonce.
        $otherRaw = json_encode($this->whatsappPayload('wamid.three', 'Третье'), JSON_UNESCAPED_UNICODE);
        $this->postRaw($url, $otherRaw, $this->envelopeHeaders($otherRaw, 'foreign-secret-123', null, 'nonce-foreign-1234'))
            ->assertForbidden();

        self::assertSame(1, BumiChannelMessage::query()->where('channel_id', $channel->id)->count());
    }

    public function test_rotation_invalidates_old_webhook_url(): void
    {
        $channel = $this->telegramChannel();
        $oldUrl = route('bumi.channel.webhook.telegram', $channel);
        $raw = json_encode($this->telegramPayload(11), JSON_UNESCAPED_UNICODE);
        $headers = ['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'secret-token-123'];

        $this->postRaw($oldUrl, $raw, $headers)->assertOk();

        $this->post(route('bumi.settings.channel.token', $channel))->assertRedirect();
        $newUrl = route('bumi.channel.webhook.telegram', $channel->fresh());
        self::assertNotSame($oldUrl, $newUrl);

        $this->postRaw($oldUrl, $raw, $headers)->assertNotFound();
        $this->postRaw($newUrl, $raw, $headers)->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'bumi.channel_token_regenerated',
            'company_id' => $this->company->id,
        ]);
    }

    public function test_visitor_key_is_not_read_from_query(): void
    {
        $channel = $this->channel(BumiChannelType::Website);
        $visitor = 'visitor-key-abcdef123456';
        $url = route('bumi.channel.messages', $channel);

        $this->getJson($url.'?visitor='.$visitor)->assertUnprocessable();

        $this->postJson(route('bumi.channel.messages.store', $channel), [
            'visitor' => $visitor,
            'message' => 'Вопрос из чата',
            'client_message_id' => 'visitor-header-1',
        ])->assertCreated();

        $this->getJson($url, ['X-Bumi-Visitor' => $visitor])
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.text', 'Вопрос из чата');

        $this->postJson(route('bumi.channel.messages.store', $channel), [
            'message' => 'Вопрос с заголовком',
            'client_message_id' => 'visitor-header-2',
        ], ['X-Bumi-Visitor' => $visitor])->assertCreated();

        self::assertSame(2, BumiChannelMessage::query()->where('channel_id', $channel->id)->count());
    }
}
