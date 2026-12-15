# Proteza API dla Apilo — kontrakt HTTP

Kontrakt **samodzielnego serwisu** (`proteza-api-apilo`). Obejmuje wyłącznie
trasy zaimplementowane w `src/Http/App.php`; nie jest powiązany z żadną
wtyczką WordPress.

## Koperta odpowiedzi

Sukces (zwykle HTTP 200):

```json
{ "success": true, ...dane }
```

Sukces kolejkowy (HTTP 202):

```json
{ "success": true, "jobId": "apa_…", "state": "queued", ... }
```

Błąd (HTTP <status>):

```json
{
  "success": false,
  "error": { "code": "missing_token", "message": "…", "status": 401 }
}
```

`error` może zawierać **pola dodatkowe** (np. `nextAttemptAt` przy kodach
`login_*` / 429) — konsumenci muszą ignorować nieznane pola.

## Autoryzacja

| Typ | Nagłówek | Zakres tras |
|---|---|---|
| publiczny | — | `GET /health` |
| main | `Authorization: Bearer <auth.secret>` (`apa_`+48hex) | wszystko spoza dwóch poniższych |
| internal | `Authorization: Bearer <auth.internal_secret>` (`api_`+48hex) | `/internal/*` |
| webhook | `X-Webhook-Secret: <sms.webhook_secret>` **albo** internal Bearer | `POST /webhook/sms` |

Porównania sekretów: `hash_equals`; puste sekrety = fail-closed 401.
Główny Bearer **nie otwiera** `/internal/*`.

## Rate-limit

Middleware liczy **przed** autoryzacją (bucket `global` z `limits.global`;
`/health` ma własny bucket `limits.health`, 2FA — `limits.twofa` z bramką
`gate.*`). Przekroczenie → 429 z `error.nextAttemptAt`.

## Trasy

### `GET /health` — publiczny, least-disclosure

Zwraca `ok`, `env`, `queue.counts`, `session.state`, `gate`, `features`.
**Zero sekretów** w ciele.

### Sesja panelu

| Trasa | Opis |
|---|---|
| `GET /session/status` | stan sesji; `?probe=1` = żywa sonda do panelu |
| `POST /session/2fa` | handshake 2FA; bramka **przed** rate-limitem 2FA |
| `POST /session/unblock` | wymaga `{ "confirm": "unblock" }` w ciele |

### Słowniki (cache `MapCache`, TTL 3600 s / docTypes 43200 s)

| Trasa | Klucz cache |
|---|---|
| `GET /orders/statuses` | `cache.maps.statuses` |
| `GET /orders/payment-types` | `cache.maps.payment` |
| `GET /orders/tags` | `cache.maps.tags` |
| `GET /orders/documents/map` | `cache.maps.docTypes` |

Świeże pobranie z Apilo REST → kopia `_last` (stale-while-error) → zapamiętany
błąd `_fail` z backoffem 60 s. `?refresh=1` omija świeży cache, ale nie backoff.

### Zamówienia (proxy Apilo REST)

| Trasa | Opis |
|---|---|
| `GET /orders` | lista + filtry (proxy) |
| `GET /orders/{id}` | szczegóły (proxy) |
| `POST /orders/{id}/status` | **mutacja przez kolejkę** |

`POST /orders/{id}/status` — ciało `{ "status": … }` (id liczbowe, key
`STATUS_*` albo nazwa; walidacja przez słownik — bez mapy = 503
`apilo_rest_unavailable`). Query:

- `?wait=1` (albo `dry_run`) — wykonanie inline, wynik w odpowiedzi;
- `?dry_run=1` — bez wykonania (walidacja + plan);
- `Idempotency-Key` (max 64 znaki) — powtórka zwraca ten sam job
  (`scope = sha256(operation|order_id|klucz)`).

Bez `wait`: HTTP 202 + `jobId`; stan przez `GET /jobs/{id}`.

Id zamówienia: `/^[A-Za-z0-9._-]{1,32}$/` (bez samek kropek).

### Kolejka

`GET /jobs/{id}` (main Bearer) — stan joba: `state`
(`queued|running|done|failed`), `attempts`, `result`, `error`, czasy.
**Nie ma trasy listy** — listę daje `queue.counts` w `/health`.

### Webhook SMS

`POST /webhook/sms` — ciało `{ "from": "…", "text": "…" }`:

- `X-Webhook-Secret` poprawny **albo** internal Bearer → `202 { accepted, position }`;
- brak/wrong sekret → 401 `invalid_token`;
- `sms.driver != webhook` albo brak mostu → 503.

Treść trafia do ring buffera `sms.inbox` (cap `sms.inbox_max`, dom. 100);
`SmsOtpBridge` wybiera kod pasujący do `sms.code_pattern`.

### Trasy wewnętrzne (internal Bearer)

| Trasa | Opis |
|---|---|
| `POST /internal/jobs/{id}/run` | loopback spawnera — uruchamia joba w workerze |
| `POST /internal/session/probe` | keepalive sesji |

Spawner traktuje **tylko 2xx** jako sukces; brak połączenia = powrót do
wykonania inline.

## Kody błędów (najczęstsze)

| Kod | HTTP | Znaczenie |
|---|---|---|
| `missing_token` / `invalid_token` | 401 | brak lub zły Bearer / sekret webhooka |
| `rate_limited` | 429 | przekroczony bucket (+ `nextAttemptAt`) |
| `invalid_order_id` / `invalid_status` / `invalid_idempotency_key` | 422 | walidacja wejścia |
| `apilo_rest_unavailable` | 503 | brak połączenia z Apilo / brak słownika |
| `job_not_found` | 404 | nieznane `jobId` |
| `status_change_failed` | 502 | mutacja nieudana (wynik joba) |
