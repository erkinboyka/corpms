<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * P2-1: компактный манифест PWA без кэширования.
 *
 * Манифест — публичный (без авторизации): он используется и витриной, и
 * приватными страницами. Никаких токенов и пользовательских данных внутри нет.
 */
final class PwaManifestController extends Controller
{
    public function show(): JsonResponse
    {
        $brand = config('brand.name');
        $name = is_string($brand) && trim($brand) !== '' ? trim($brand) : 'BM Systems';
        $theme = config('brand.theme_color');
        $themeColor = is_string($theme) && trim($theme) !== '' ? trim($theme) : '#0d6efd';

        return response()->json([
            'name' => $name,
            'short_name' => $name,
            'start_url' => '/',
            'scope' => '/',
            'display' => 'standalone',
            'theme_color' => $themeColor,
            'icons' => [
                [
                    'src' => '/icons/icon-192.png',
                    'sizes' => '192x192',
                    'type' => 'image/png',
                ],
                [
                    'src' => '/icons/icon-512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                ],
            ],
        ], 200, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }
}
