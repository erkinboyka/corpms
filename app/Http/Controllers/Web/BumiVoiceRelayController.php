<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\BumiVoiceOrigin;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Тихий iframe на доверенном origin: браузер разрешает микрофон только на
 * HTTPS/localhost. Локально endpoint работает с http://localhost, в production
 * — только по HTTPS; родительская страница загружает транскрипт через свой CSRF.
 *
 * Endpoint публичный, но не отдаёт и не принимает текст/данные компании:
 * только подписанный nonce и src=<audio blob> родительскому origin из белого
 * списка. CSP frame-ancestors выставляется в SecurityHeaders.
 */
class BumiVoiceRelayController extends Controller
{
    public function show(Request $request): View
    {
        abort_unless((string) config('corpms.bumi.conversation.relay_url', '') !== '', 404);

        $nonce = (string) $request->query('nonce', '');
        $allowed = array_map(
            static fn (mixed $origin): string => BumiVoiceOrigin::normalize($origin),
            (array) config('corpms.bumi.conversation.parent_origins', []),
        );
        $parent = BumiVoiceOrigin::allowedParent(
            (string) $request->query('parent', ''),
            $allowed,
            $request->isSecure(),
        );

        abort_unless($parent !== '', 403);
        abort_unless(preg_match('/^[A-Za-z0-9_-]{8,64}$/', $nonce) === 1, 403);

        return view('bumi.voice-relay', [
            'parentOrigin' => $parent,
            'nonce' => $nonce,
        ]);
    }
}
