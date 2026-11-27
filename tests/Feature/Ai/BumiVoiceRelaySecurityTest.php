<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Support\BumiVoiceOrigin;
use Tests\TestCase;

/**
 * P1-4: голосовой relay не должен превращать HTTPS-страницу в mixed content.
 * Локальный http-режим сохраняется, production-origin — только HTTPS.
 */
final class BumiVoiceRelaySecurityTest extends TestCase
{
    public function test_origin_normalization_highlights_insecure_relay_only_for_https_app(): void
    {
        self::assertSame('', BumiVoiceOrigin::relayUrl('http://localhost:8000/', 'https://corpms.example'));
        self::assertSame(
            'https://voice.example.com',
            BumiVoiceOrigin::relayUrl('https://voice.example.com/', 'https://corpms.example'),
        );
        self::assertSame(
            'http://localhost:8000',
            BumiVoiceOrigin::relayUrl('http://localhost:8000', 'http://corpms.local'),
        );
        self::assertSame('', BumiVoiceOrigin::relayUrl('javascript:alert(1)', 'http://corpms.local'));

        self::assertSame(
            ['https://corpms.example', 'https://bumi.example.com'],
            BumiVoiceOrigin::parentOrigins(
                'http://corpms.local,http://localhost:8000,https://bumi.example.com/',
                'https://corpms.example',
            ),
        );
        self::assertSame(
            ['http://corpms.local', 'http://localhost:8000'],
            BumiVoiceOrigin::parentOrigins('http://corpms.local,http://localhost:8000', 'http://corpms.local'),
        );
    }

    public function test_https_response_never_advertises_an_http_relay(): void
    {
        config()->set('corpms.bumi.conversation.relay_url', 'http://localhost:8000');
        config()->set('corpms.bumi.conversation.parent_origins', ['http://corpms.local']);

        $response = $this->get('https://corpms.local/login')->assertOk();
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $policy = (string) $response->headers->get('Permissions-Policy');

        self::assertStringNotContainsString('http://localhost:8000', $csp);
        self::assertStringNotContainsString('http://localhost:8000', $policy);
        self::assertStringContainsString("frame-src 'self'", $csp);
        self::assertStringContainsString('microphone=(self)', $policy);
    }

    public function test_https_relay_frames_only_secure_allowlisted_parent(): void
    {
        config()->set('corpms.bumi.conversation.relay_url', 'https://voice.example.com');
        config()->set('corpms.bumi.conversation.parent_origins', [
            'https://corpms.local',
            'http://corpms.local', // осталось от локальной разработки
        ]);

        $page = $this->get('https://corpms.local/login')->assertOk();
        self::assertStringContainsString(
            "frame-src 'self' https://voice.example.com",
            (string) $page->headers->get('Content-Security-Policy'),
        );
        self::assertStringContainsString(
            'microphone=(self https://voice.example.com)',
            (string) $page->headers->get('Permissions-Policy'),
        );

        $relay = $this->get('https://voice.example.com/bumi/voice/relay?parent='
            .urlencode('https://corpms.local').'&nonce=abc123456')
            ->assertOk()
            ->assertSee('data-relay-parent="https://corpms.local"', false);
        self::assertStringContainsString(
            'frame-ancestors https://corpms.local',
            (string) $relay->headers->get('Content-Security-Policy'),
        );

        $this->get('https://voice.example.com/bumi/voice/relay?parent='
            .urlencode('http://corpms.local').'&nonce=abc123456')
            ->assertForbidden();
    }

    public function test_local_http_relay_keeps_legacy_behavior(): void
    {
        config()->set('corpms.bumi.conversation.relay_url', 'http://localhost:8000');
        config()->set('corpms.bumi.conversation.parent_origins', ['http://corpms.local']);

        $response = $this->get('http://corpms.local/login')->assertOk();
        self::assertStringContainsString(
            "frame-src 'self' http://localhost:8000",
            (string) $response->headers->get('Content-Security-Policy'),
        );

        $this->get('http://localhost:8000/bumi/voice/relay?parent='
            .urlencode('http://corpms.local').'&nonce=abc123456')
            ->assertOk()
            ->assertSee('data-relay-parent="http://corpms.local"', false);
    }
}
