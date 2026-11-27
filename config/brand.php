<?php

declare(strict_types=1);

/*
 * P2-5: публичный бренд отделён от технического имени приложения и от чужих брендов
 * (b+m, BM System, bumi.ai). Домен — решение владельца проекта, по умолчанию
 * используется APP_URL; в production нужно задать BRAND_DOMAIN.
 */
return [
    'name' => env('BRAND_NAME', 'BM Systems'),
    'domain' => rtrim((string) env('BRAND_DOMAIN', env('APP_URL', 'http://localhost')), '/'),
    'slogan' => env(
        'BRAND_SLOGAN',
        'Рабочее пространство компании, где Bumi объясняет ваши данные и не меняет их без разрешения'
    ),
    'legal_owner' => env('BRAND_LEGAL_OWNER', env('BRAND_NAME', 'BM Systems')),
    'copyright_year' => env('BRAND_COPYRIGHT_YEAR', date('Y')),
];
