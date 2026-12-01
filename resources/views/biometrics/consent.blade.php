<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Согласие на обработку биометрии') }} — {{ $employee->last_name }} {{ $employee->first_name }}</title>
    <style nonce="{{ $cspNonce ?? '' }}">
        body { font-family: Arial, Helvetica, sans-serif; font-size: 12pt; line-height: 1.45; color: #1b2430; margin: 24px; }
        h1 { font-size: 16pt; margin: 0 0 4px; }
        h2 { font-size: 12pt; margin: 20px 0 6px; }
        .muted { color: #5b6675; font-size: 10pt; }
        .meta { width: 100%; border-collapse: collapse; margin: 14px 0; }
        .meta td { border-bottom: 1px solid #d7dce4; padding: 5px 8px; vertical-align: top; }
        .meta td:first-child { width: 34%; color: #5b6675; }
        ol { padding-left: 22px; }
        li { margin-bottom: 6px; }
        .sign { margin-top: 34px; display: flex; gap: 40px; }
        .sign div { flex: 1; border-top: 1px solid #7d8795; padding-top: 6px; }
        .no-print { margin-bottom: 18px; }
        button { padding: 8px 14px; cursor: pointer; }
        @media print { .no-print { display: none !important; } body { margin: 0; } }
    </style>
</head>
<body>
    <div class="no-print">
        <button type="button" data-print>{{ __('Печать / сохранить PDF') }}</button>
        <p class="muted">{{ __('Подписанную форму можно загрузить как основание согласия в карточке сотрудника.') }}</p>
    </div>

    <h1>{{ __('Согласие на обработку биометрических данных') }}</h1>
    <div class="muted">{{ __('Версия политики') }}: {{ $policyVersion }} · {{ __('Дата формы') }}: {{ $issuedAt->format('d.m.Y') }}</div>

    <table class="meta">
        <tr><td>{{ __('Сотрудник') }}</td><td>{{ $employee->last_name }} {{ $employee->first_name }} {{ $employee->middle_name ?? '' }} ({{ $employee->employee_no }})</td></tr>
        <tr><td>{{ __('Организация') }}</td><td>{{ $company?->name ?? '—' }}</td></tr>
        <tr><td>{{ __('Оператор') }}</td><td>{{ $company?->name ?? '—' }} ({{ __('корпоративная система CorpMS') }})</td></tr>
        <tr><td>{{ __('Статус в системе') }}</td><td>{{ $activeConsent !== null ? __('Согласие зафиксировано').' — '.$activeConsent->granted_at?->format('d.m.Y H:i') : __('Ожидает подписи') }}</td></tr>
    </table>

    <p>{{ __('Я согласен(на) на обработку биометрических данных исключительно для учета рабочего времени и контроля доступа в корпоративной системе.') }}</p>
    <ol>
        <li>{{ __('Обрабатываются только ссылка на шаблон и её хэш; сырые биометрические данные хранятся на устройстве и не передаются в систему.') }}</li>
        <li>{{ __('Срок хранения изображений и событий определяется политикой удержания (:days дней для кадров).', ['days' => $retentionDays]) }}</li>
        <li>{{ __('Согласие можно отозвать у администратора; после отзыва профиль деактивируется, а записи журнала сохраняются в соответствии с политикой.') }}</li>
        <li>{{ __('Альтернативные способы отметки: QR-код, киоск, ручная запись и удалённая работа — биометрия не является обязательной.') }}</li>
        <li>{{ __('Данные не передаются третьим лицам, кроме случаев, прямо предусмотренных законом и политикой компании.') }}</li>
    </ol>

    <p class="muted">{{ __('Настоящая форма фиксирует осознанное согласие; подпись может быть собственноручной или электронной.') }}</p>

    <div class="sign">
        <div>{{ __('Подпись сотрудника') }} / {{ __('ФИО') }}</div>
        <div>{{ __('Представитель работодателя') }} / {{ __('ФИО') }}</div>
    </div>
</body>
</html>
