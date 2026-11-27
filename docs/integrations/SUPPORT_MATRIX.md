# Матрица поддержки интеграций (P2-2a)

| Возможность | Статус | Комментарий |
|---|---|---|
| Публичный версионированный API `/api/v1` | ✅ Реализовано | Bearer `api_...`, JSON-оболочка ошибок, OpenAPI JSON |
| Выдача/отзыв API-токенов | ✅ Реализовано | Только в веб-сессии с `integrations.manage`; hash в БД, plain один раз |
| Идемпотентность мутаций | ✅ Реализовано | `Idempotency-Key`, канонический hash тела, 409 при конфликте, ключ в компании |
| Изоляция компаний в API | ✅ Реализовано | Два тенанта, чужие ID → 404/403, итоги только по видимым строкам |
| Webhook'и `payroll.approved` / `payroll.paid` | ✅ Реализовано | HMAC-SHA256, timestamp/nonce, replay-guard, очередь, ретраи, журнал |
| Экспорт зарплаты CSV (BOM, `;`) | ✅ Реализовано | Legacy web-маршрут и общий сервис |
| Экспорт зарплаты JSON (1C field map) | ✅ Реализовано | `schema_version: 1.0`, детерминированные строки/суммы |
| Google login (authorization code + PKCE) | ✅ Реализовано | Redirect в `accounts.google.com` с `state` и PKCE `S256` (одноразовый verifier, TTL 600s); обмен кода на `access_token` через `POST https://oauth2.googleapis.com/token`; профиль из `GET https://openidconnect.googleapis.com/v1/userinfo`; проверка `email_verified` и опционально `hd`; пользователь создаётся/привязывается по `google_id`, далее `Auth::login`. `id_token`/JWKS не используются. |
| Нативный 1C COM / Exchange Protocol / план обмена | ❌ НЕ реализовано | Требуется отдельное десктопное/COM-приложение и защищённый канал; текущая поставка — файлы + API |
| Generic OIDC discovery/JWKS login | ❌ НЕ реализовано | Требуется отдельный provider integration (issuer discovery, client registration, JWKS rotation) |
| SAML 2.0 SSO | ❌ НЕ реализовано | Требуется отдельный provider integration (IdP metadata, ACS/SLO, подписи) |
| SCIM 2.0 provisioning | ❌ НЕ реализовано | Требуется отдельный provider integration (Users/Groups, delta sync) |
| LDAP / AD bind и синхронизация | ❌ НЕ реализовано | Требуется отдельный provider integration (LDAP client, TLS, mapping) |

Позиция по P2-2a: закрыть публичный API и коннектор 1C на уровне обмена данными. Универсальный SSO/SCIM/LDAP — отдельный этап, здесь не заявлен как сделанный.
