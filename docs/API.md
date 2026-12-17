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
| `POST /orders/{id}/status` | `{ "status": … }` — resolve w słowniku `statuses`; **panel fallback** (patrz niżej) |
| `POST /orders/{id}/prices` | `{ "items": [{sku\|name, price, qty?, qtyModified?}] }` — **panel flow** (patrz niżej) |
| `POST /orders/{id}/items` | `{ "items": [{sku\|name, price, qty?}] }` — **panel flow** |
| `POST /orders/{id}/items:remove` | `{ "targets": [{sku\|name, index?}] }` — **panel flow** |
| `POST /orders/{id}/invoice-address` | `{ "addr": {…} }` (alias `address`) — **panel flow** |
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

#### `POST /orders/{id}/prices|items|items:remove|invoice-address` — panel flow (UI)

Cztery mutacje, których REST Apilo nie obsługuje PUT-em (albo wcale) —
idą ścieżką formularza edycji, jak `payment-type`. Walidacja payloadu
kończy się **422 PRZED koleijką** (zero jobów):

| Trasa | Ciało | Błędy walidacji |
|---|---|---|
| `/prices` | `{ "items": [{ "sku"\|"name", "price" (liczba ≥ 0), "qty"?, "qtyModified"? }] }` | `invalid_items` |
| `/items` | `{ "items": [{ "sku"\|"name", "price", "qty"? (≥ 1) }] }` | `invalid_items` |
| `/items:remove` | `{ "targets": [{ "sku"\|"name", "index"? }] }` | `invalid_targets` |
| `/invoice-address` | `{ "addr": {…} }` (alias `address`; klucze `name`, `companyName`, `companyTaxNumber`, `streetName`, `streetNumber`, `zipCode`, `city`, `country`, `email`, `phone`, `type`) | `invalid_addr` |

Wspólny przebieg: guard (konfiguracja panelu / budżet inline) →
**prefetch REST** (co faktycznie wymaga zmiany — de-dupe `already_*`
przy zeru żądań; `invoice-address` prefetchu nie ma, upstream nie ma
`addressInvoice`) → sesja panelu: GET formularza → parsowanie (CSRF,
wiersze, stawki VAT) → dopasowanie → [`?dry_run=1`: `wouldSubmit`,
**zero zapisu`] → POST CAŁEGO formularza z `order[button]` pustym →
weryfikacja (REST; dla adresu faktury ponowny GET formularza,
`verifiedVia: ui_form`).

Uwagi kontraktu:

- **usunięcie** kasuje WSZYSTKIE klucze `order[orderItems][{idx}][…]`
  danego wiersza bez renumeracji pozostałych; bramki w kolejności:
  `already_paid` → `ambiguous:{nazwa}` → `service_not_removable` →
  `already_absent` → `cannot_remove_last_item` (zamówienia nie wolno
  opróżnić — przesyłki się nie liczą);
- **ceny**: format kwot niemiecki (`2799,50`); netto przeliczane tylko
  gdy pole netto było wypełnione; `qty` wpisywane wyłącznie przy fladze
  `qtyModified`, przed kontrolą ceny; tolerancja `0.005`;
- walidator `qty` wymaga liczby całkowitej ≥ 1 — ułamek (`0.5`, `0`)
  to 422 `invalid_items`, **nie** ciche ucięcie do 0 (inaczej plan
  z `qty=0` nigdy nie pchałby ilości, a klient dostałby „sukces"
  bez zmiany);
- prefetch/weryfikacja czytają przez REST: odpowiedź 2xx **bez
  czytelnego JSON-a liczy się jako nieudany odczyt** (`prefetch_failed`,
  `verify_unavailable`) — nie mylimy jej z pustym zamówieniem (jak
  `fetch_order_raw` we wtyczce);
- **dodawanie**: `productId` ze szukajki panelu w sesji
  (`/warehouse/product/search/?q=…`), fallback = powiązanie z innego
  wiersza zamówienia; stawka VAT musi istnieć w formularzu;
- **faktura**: `order[isInvoice]='1'` doklejane zawsze; sukces zapisu =
  redirect do `/order/order/detail/`; weryfikacja porównuje tylko
  zarządzane pola (pozostałe pola formularza przechodzą bez zmian);
- guard `not_configured` jest **świadomie nierówny** (jak w wtyczce):
  `prices`/`items:remove`/`invoice-address` ustawiają tylko `message`,
  `items` także `code`;
- wyczerpany budżet inline = `inline_budget_exceeded` z
  `retryable: true` (job wraca do `queued`), zanim ktokolwiek otworzy
  sesję. Próg to `Deadline::exhausted()` = `remaining() <= SLACK_S`
  (**2 s** zapasu); wtyczka użyła tu 15 s (`MIN_OP_BUDGET_S`). Port
  startuje flow przy każdym zapasie ≥ ~2 s — w oknie 2–15 s (strefa
  divergencji) operacja może przejść **sukcesem** albo skończyć się
  innym błędem transportowym (`prefetch_failed`, `edit_get_failed`,
  `save_http_{code}` — wszystkie z retry), podczas gdy wtyczka już na
  starcie zwracała `inline_budget_exceeded`;
- kolejność walidacji **payload → id** (1:1 z wtyczką): te cztery trasy
  parsują ciało żądania **zanim** sprawdzą format `{id}` ze ścieżki,
  więc złe id + zły payload zgłasza błąd payloadu (`invalid_items`,
  `invalid_targets`, `invalid_addr`). Pozostałe mutacje
  (`payment-type`, `status`, `payments`, `notes`, `tags`, `document`)
  walidują id **pierwsze** — w portcie w handlerze, we wtyczce
  w `dispatch_op` — i tam złe id + zły payload daje błąd id.

`message` w wyniku operacji: `updated`, `added`, `removed`,
`already_in_sync`, `already_present`, `already_absent`,
`already_set_in_form`, `dry_run_ok`, `missing_position:{nazwa}`,
`no_position_match:{nazwa}`, `product_not_found:{SKU}`,
`product_type_invalid:{SKU}`, `tax_option_missing:{stawka}`,
`ambiguous:{nazwa}`, `service_not_removable`, `cannot_remove_last_item`,
`already_paid`, `prefetch_failed`, `edit_get_failed`,
`edit_missing_items`, `parse_form_failed`, `save_http_{code}`,
`save_not_confirmed`, `verify_unavailable`, `verify_unconfirmed:{…}`,
`remove_unconfirmed`, `not_configured`, `inline_budget_exceeded`,
`relogin_failed`, `agent_failed`, `cookie_temp_failed` (z warstwy
sesji panelu), `2fa_required` (ściana 2FA / zamknięta bramka = job
`failed` z `code: "2fa_required"`; jej `message` to pełne zdanie
z `ApiloClient::message2faWall()`, nie kod).

#### `POST /orders/{id}/status` — panel fallback (faza D)

Zmiana statusu idzie PUT-em przez REST (`{"status": <int>}`), z
weryfikacją niezależnym GET (`verifiedVia: rest`). **Wyłącznie jako
fallback** — gdy PUT padnie kwalifikowaną awarią, operacja automatycznie
powtarza zmianę ścieżką panelu UI; klient nie wybiera trasy (brak pola
`via`):

| Zdarzenie | Zachowanie |
|---|---|
| PUT z HTTP `0, 401, 403, 429, 500, 502, 503, 504` | wejście w fallback panelowy |
| PUT z HTTP `400` / `404` | **bez panelu** (odpowiedź definitywna: `invalid_status_upstream` / `order_not_found`) |
| `304` z PUT | sukces `already_in_status` (kontrakt upstreama, nie błąd) |
| `?dry_run=1` | zero PUT, zero panelu; `wouldSubmit` + `dryRun: true` |

Przepływ panelowy (w sesji cookie panelu): GET detailu → badge
„Status:" + dropdown „Zmień status" → de-duplikat `already_in_status`
(zero zapisu) → GET linku `/order/order/change-status/{nr}/{id}/{csrf}/`
→ read-after-write: **najpierw niezależny REST GET**, a gdy padnie —
ponowny GET detailu i badge (`verifiedVia: rest | panel`).

Kontrakt wyniku:

- `fallbackFrom` = kod awarii REST, która uruchomiła panel (np.
  `apilo_rest_unavailable`, `status_change_failed`) — obecne **tylko**
  na ścieżce panelowej;
- kody panelu: `panel_unavailable` (brak konfiguracji panelu),
  `panel_detail_failed` (GET detailu nieudany), `2fa_required`
  (ściana 2FA / zamknięta bramka), `panel_parse_failed`
  (nieczytelny badge albo dropdown), `status_option_missing`
  (celu nie ma w dropdownie), `panel_change_failed` (HTTP GET zmiany
  spoza 2xx), `verify_failed` (po zapisie panel nadal pokazuje stary
  status);
- `retryable`: `verify_failed` zawsze; `panel_change_failed` tylko dla
  HTTP `0, 429, 500, 502, 503, 504` (reguła panelowa — 401/403 panelu
  to problem sesji, nie wyleczy go backoff); gdy panel padnie **bez**
  własnego `retryable`, a awaria REST była retrywalna (0/429/5xx) —
  `retryable` dziedziczone z niej. Przy sukcesie panelu mimo awarii
  REST wynik jest finalny (bez `retryable`);
- 401 REST + panel padł **bez** własnego retryu → bez `retryu`
  (żadna ze stron nie była przejściowa w sensie backoffu).

### Kolejka

`GET /jobs/{id}` (main Bearer) — stan joba: `state`
(`queued|running|done|failed`), `attempts`, `result`, `error`, czasy.
**Nie ma trasy listy** — listę daje `queue.counts` w `/health`.

**Retry po wyczerpaniu budżetu inline (R4):** nieudany job z
transportowym `message` wraca do `queued` (z backoffiem), gdy `Deadline`
jest wyczerpany — na liście igieł `isTransportFail` jest także
`verify_unavailable`. To **świadoma poprawka kontraktu**: zapis w panelu
już się wtedy udał, więc powtórka jest bezpieczna (idempotencja →
`already_in_sync` / `already_present` / `already_absent`), a bez tej
igły job padałby na stałe mimo udanej zmiany; `MAX_ATTEMPTS = 3`
kapuje pętlę. Igła jest też w wtyczce na DEV — bez niej (wersja na
produkcji) `verify_unavailable` przy wyczerpanym budżecie kończy job
na stałe jako `failed`.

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
| `invalid_items` / `invalid_targets` / `invalid_addr` | 422 | payload panel-flowu (ceny / pozycje / adres faktury) przed koleijką |
| `payment_option_missing:{id}` | 502 | opcja nieobecna w formularzu panelu (wynik joba) |
| `apilo_rest_unavailable` | 503 | brak połączenia z Apilo / brak słownika |
| `job_not_found` | 404 | nieznane `jobId` |
| `status_change_failed` | 502 | mutacja nieudana (wynik joba) |
| `panel_unavailable` / `panel_detail_failed` / `panel_parse_failed` / `panel_change_failed` / `status_option_missing` / `verify_failed` | 502 | fallback panelowy statusu nieudany (wynik joba; `fallbackFrom` = kod awarii REST) |

**401/403 od upstreama Apilo** (to NIE jest nasze 401 `invalid_token`):
zanim błąd powróci, `ApiloRest` jednorazowo odświeża token OAuth
(`POST {api_endpoint}/rest/auth/token/`, `grantType=refresh_token`,
Basic auth, rotacja pary toków) i ponawia zapytanie z nowym Bearerem.
Gdy odświeżenie nie jest skonfigurowane (`PROTEZA_APILO_REFRESH_TOKEN`),
backoff jest aktywny (300 s × 4ⁿ, sufit 6 h) albo zabrakło
budżetu inline — żądanie odświeżania nie startuje i operacja kończy się
błędem bez ponowienia. Klient nie widzi samego odświeżenia, tylko wynik
operacji.
