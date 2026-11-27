# Проверка голосового ввода Bumi (P1-4)

Локальный домен `http://corpms.local` **не является secure context**, поэтому браузер не даёт
микрофон и не предоставляет `navigator.mediaDevices`. Это ограничение браузера, а не код Bumi.
Для проверки используйте `http://localhost:8000` (localhost считается безопасным) или HTTPS-домен.

## Быстрая проверка в консоли браузера

Откройте `http://localhost:8000` и выполните:

```js
JSON.stringify({
  url: location.href,
  secure: window.isSecureContext,
  protocol: location.protocol,
  media: !!navigator.mediaDevices,
  getUserMedia: typeof navigator.mediaDevices?.getUserMedia,
  speech: !!(window.SpeechRecognition || window.webkitSpeechRecognition),
})
```

Ожидаемый результат на localhost: `secure: true`, `media: true`, `getUserMedia: "function"`,
`speech: true`.

Затем запросите доступ:

```js
navigator.mediaDevices.getUserMedia({ audio: true })
  .then((stream) => {
    console.log('ok', stream.getTracks().map((t) => t.readyState));
    stream.getTracks().forEach((t) => t.stop());
  })
  .catch((e) => console.log(e.name, e.message));
```

`NotAllowedError: Permission denied` означает, что окружение не выдало разрешение или нет
доступного устройства. Это не дефект relay-кода: сам secure-context путь уже подтверждён.
Для production повторите ту же проверку на HTTPS-домене с выданным доступом к микрофону.

## Что уже проверено автоматически

- `tests/Feature/Ai/BumiVoiceRelaySecurityTest.php` — нормализация origin, запрет http-relay
  на HTTPS-странице, CSP `frame-src`/`frame-ancestors`, `Permissions-Policy`.
- Полный suite: 827/827 (5667 assertions).

Реальный захват звука в этой среде не выполнялся и не заявлен как выполненный.
