# Proteza API dla Apilo — kontrakt HTTP

Kontrakt **samodzielnego serwisu** (`proteza-api-apilo`). Obejmuje wyłącznie
trasy zaimplementowane w `src/Http/App.php`; nie jest powiązany z żadną
inną aplikacją.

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

### Zamówienia — odczyty (synchroniczne, bez kolejki)

| Trasa | Opis |
|---|---|
| `GET /orders` | lista + filtry (proxy Apilo REST) |
| `GET /orders/{id}` | szczegóły (proxy) |
| `GET /orders/statuses` | słownik statusów (`MapCache`, TTL 3600 s) |
| `GET /orders/payment-types` | słownik form płatności (TTL 3600 s) |
| `GET /orders/tags` | słownik tagów (TTL 3600 s) |
| `GET /orders/documents/map` | słownik typów dokumentów (TTL 43200 s) |
| `GET /documents/series` | serie numeracji dokumentów |
| `GET /orders/{id}/documents/series` | serie dokumentów zamówienia |
| `GET /orders/{id}/documents` | lista dokumentów zamówienia |
| `GET /orders/{id}/proforma` | proforma (proxy) |
| `GET /orders/{id}/media/{document}` | plik dokumentu (proxy) |
| `GET /products/{sku}` | produkt po SKU (proxy) |

Słowniki bez połączenia z Apilo = 503 `apilo_rest_unavailable`;
awaria pobrania = 502 `status_map_failed` / `payment_map_failed` /
`tag_map_failed` / `doc_type_map_failed`.

### Zamówienia — mutacje (kolejka)

Wspólne dla wszystkich `POST`/`DELETE` poniżej:

- `?wait=1` (albo `dry_run`) — wykonanie inline, wynik w odpowiedzi;
- `?dry_run=1` — podgląd bez zapisu (walidacja + `wouldSubmit` tam, gdzie
  operacja obsługuje panel flow); zawsze inline i nie zjada
  Idempotency-Key;
- `Idempotency-Key` (max 64 znaki) — powtórka zwraca ten sam job
  (`scope = sha256(operation|order_id|klucz)`); **powtórka wygrywa
  nawet z padającym słownikiem** (replay przed resolve).

Bez `wait`: HTTP 202 + `jobId`; stan przez `GET /jobs/{id}`.

Id zamówienia: `/^[A-Za-z0-9._-]{1,32}$/` (walidacja zawsze PRZED
słownikiem i kolejką).

| Trasa | Ciało / uwagi |
|---|---|
| `POST /orders` | utworzenie draftu — walidacja draftu przed koleijką |
| `POST /orders/{id}/payment-type` | `{ "paymentType": … }` — **panel flow** (patrz niżej) |
| `POST /orders/{id}/status` | `{ "status": … }` — resolve w słowniku `statuses` |
| `POST /orders/{id}/payments` | `{ "amount", "paymentDate", "type", "idExternal"?, "comment"? }` — walidacja pól przed koleijką, `type` resolve w `payment` |
| `POST /orders/{id}/notes` | `{ "comment", "type": 1\|2 }` — `invalid_comment` / `invalid_note_type` |
| `POST /orders/{id}/tags` | `{ "tag": … }` — resolve w `tags` |
| `DELETE /orders/{id}/tags/{tag}` | tag z ścieżki (ten sam resolve) |
| `POST /orders/{id}/document` | wystawienie dokumentu — **ZA flagą `features.document`** (guard 403 przed walidacją); słownik `docTypes` |

Wartości w ciałach: id liczbowe, `KEY_*` albo nazwa — resolve przez
`MapResolver` (`invalid_*` / `unknown_*` / `ambiguous_*`, wszystkie 422);
brak słownika = 503 `apilo_rest_unavailable`.

#### `POST /orders/{id}/payment-type` — panel flow (UI)

REST Apilo nie ma PUT dla `paymentType`, więc zmiana idzie ścieżką panelu:
GET formularza edycji → parsowanie (CSRF, bieżąca wartość, opcje) →
de-dupe → walidacja opcji w formularzu → POST z podmienionym polem →
weryfikacja (REST, fallback: ponowny GET formularza).

Kolejność walidacji w trasie: id → pole **tylko string/int** (JSON
`42.5`, `true`, tablica = 422 `invalid_payment_type`) → limit 256 znaków
→ resolve w słowniku `payment` → replay Idempotency-Key → dispatch.

Wynik operacji (`result` w odpowiedzi joba): `updated`, `paymentType`
(bieżąca/po zmianie), `verifiedVia` (`rest` | `ui_form`), `message`
(`updated`, `already_set_in_form`, `dry_run_ok`, `payment_option_missing:{id}`,
`save_http_{code}`, `mismatch_after_save`, `mismatch_after_save_ui`,
`edit_get_failed`, `edit_field_missing`, `form_parse_failed`,
`not_configured`…), `wouldSubmit` przy `?dry_run=1`.
Ściana 2FA / zamknięta bramka = job `failed` z `code: "2fa_required"`.

Idempotency-Key: max 64 znaki; walidacja = 422 `invalid_idempotency_key`.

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
| `invalid_payment_type` / `invalid_tag` | 422 | pole nie-string/int (JSON `4.5`, `true`, tablica) |
| `unknown_*` / `ambiguous_*` | 422 | nierozpoznany wpis słownika (+ `candidates` przy ambiguous) |
| `invalid_amount` / `invalid_payment_date` / `invalid_id_external` / `invalid_comment` / `invalid_note_type` | 422 | walidacja pól mutacji |
| `payment_option_missing:{id}` | 502 | opcja nieobecna w formularzu panelu (wynik joba) |
| `apilo_rest_unavailable` | 503 | brak połączenia z Apilo / brak słownika |
| `job_not_found` | 404 | nieznane `jobId` |
| `status_change_failed` | 502 | mutacja nieudana (wynik joba) |
