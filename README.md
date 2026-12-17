# proteza-api-apilo

**Proteza API dla Apilo — samodzielny serwis + biblioteka.**

> Unofficial third-party tool, not affiliated with Apilo Sp. z o.o.
> „Apilo” jest znakiem towarowym Apilo Sp. z o.o.; projekt używa tej nazwy
> wyłącznie w celach identyfikacyjnych.

Standalone system, który daje panelowi Apilo porządne API REST: asynchroniczną
kolejkę zadań z idempotencją, bramkę sesji panelu (cooldown / lockout / 2FA),
most SMS dla kodów jednorazowych i jednolitą kopertę odpowiedzi.

Standalone: cała logika siedzi w `src/`, a wołania infrastruktury
(storage, poczta, źródła SMS, transport HTTP) idą przez porty
(`Ports/`) — bez frameworka aplikacyjnego i bez zależności od
zewnętrznych systemów; każdy port da się podmienić własną
implementacją.

> **Status: fazy A–C gotowe** — REST, mutacje REST i panel-flow zamówień
> (457 testów / 1970 asercji zielone; 17 testów integracyjnych MySQL
> pomijanych bez `PROTEZA_TEST_DSN`, z DSNem komplet).
> Znane luki opisuje sekcja „Znane luki”.

## Dlaczego ten projekt istnieje

Oficjalne REST API Apilo (`developer.apilo.cloud`) to kilkadziesiąt
synchronicznych endpointów zasobów na OAuth — zamówienia, magazyn,
przesyłki, dokumenty. W praktyce integracji brakuje w nim jednak dokładnie
tego, czego potrzebuje niezawodna automatyzacja:

- **brak webhooków** — API jest pull-only: o zmianach dowiadujesz się
  dopiero, gdy sam o nie zapytasz,
- **brak modelu zadań** — każde wołanie jest natychmiastowe: żadnego
  `jobId`, kolejki, ponowień ani idempotencji; operacja przerwana
  rate-limitem czy zrywanym połączeniem po prostu ginie,
- **panel to nie API** — logowanie do panelu, sesja, handshake 2FA
  i odbiór kodu SMS nie istnieją po stronie API,
- **brak warstwy spinającej** — OAuth, mapy słowników, mapowanie polskich
  nazw statusów na ID i jednolita koperta odpowiedzi zostają do zrobienia
  po stronie każdego integrującego.

Dlatego endpointy tego serwisu to właśnie te miejsca, których oficjalne
API Apilo nie obsługuje:

| Nasz endpoint | Czego brakuje w oficjalnym API |
|---|---|
| `GET /session/status`, `POST /session/2fa`, `POST /session/unblock` | panelowe logowanie i 2FA — poza API w ogóle |
| `POST /webhook/sms` | webhooków brak — kod SMS do 2FA trzeba łapać we własnym zakresie |
| `POST /orders/{id}/status` → `202 {jobId}` + `GET /jobs/{id}` | kolejka zadań z idempotencją i ponowieniami; API jest synchroniczne |
| `GET /orders/statuses` + status **po polskiej nazwie** | API podaje tylko mapę ID — tu sami ją mapujemy (cache, backoff, kandydaci przy literówce) |
| `POST /orders/{id}/payment-type` → `202 {jobId}` | oficjalne API nie ma mutacji `paymentType` — robimy to ścieżką panelu UI (formularz + CSRF), z `?dry_run=1` i weryfikacją po zapisie |

Oficjalne API jest tam, gdzie pasuje (`ApiloRest` robi zwykłe odczyty
i mutacje przez OAuth) — ten serwis dokłada to, czego w nim nie ma.

## Co jest w środku

| Element | Opis |
|---|---|
| **Kontrakt REST** | `Bearer` + rate-limit, envelope `{success, error:{code}}`, `202 {jobId}`, `?wait=1`, `dry_run`, `Idempotency-Key` |
| **Kolejka** | atomiczny claim, backoff, sweep osieroconych zadań, idempotencja scope'owana `sha256(op\|order\|klucz)`; storage przez port (`PdoStorage`/MySQL albo `ArrayStorage`/dev) |
| **SessionGate** | maszyna stanów sesji panelu: lock, cooldowny 300/900/3600, lockout po 4 rejectach, least-disclosure `/health` |
| **2FA panelu** | `ApiloClient` + transport cURL z jarem cookie, auto-handshake z keepalive'u, bramka przed rate-limitem |
| **Most SMS 2FA** | webhook `POST /webhook/sms` → skrzynka (ring buffer) → `SmsOtpBridge` wybiera świeży kod; wymienialne źródła (`SmsSourceInterface`) |
| **Warstwa REST Apilo** | `ApiloRest` (OAuth Bearer, deadline inline), 4 słowniki przez `MapCache` (stale-while-error, backoff), proxy odczytów, mutacja `order.status` |
| **CLI** | `bin/proteza` — install / health / queue:work / queue:run / queue:recent / maps:refresh |
| **Dashboard** | `public/dashboard.html` — health, sesja, lookup joba, słownik statusów (sekret tylko w localStorage) |

## Architektura

```
src/
├── Bootstrap.php  # złożenie serwisu z config (jedyne miejsce z concrete)
├── Core/          # Envelope + Deadline (kontrakt odpowiedzi, budżet inline)
├── Ports/         # interfejsy: Clock, Settings, Http, Storage, Scheduler, Sms, Mailer
├── Infra/         # implementacje: Guzzle, PDO/MySQL, cURL panelu, webhook SMS,
│                  #   NativeMailer, ErrorLogLogger
├── Queue/         # JobRepository + JobRunner (claim/backoff/sweep/spawn)
├── Gate/          # SessionGate, Keepalive, SessionStore (jar sesji)
├── Apilo/         # ApiloClient (panel/2FA), ApiloRest, MapCache, MapResolver,
│                  #   OrderStatusOp, SmsOtpBridge
├── Http/          # Slim: trasy, AuthMiddleware, RateLimit, Ctx, OpDispatcher
└── Cli/           # komendy Symfony Console
bin/proteza        # CLI
public/            # front controller + dashboard (Apache/nginx docroot)
config/            # proteza.example.php (wzór) + proteza.docker.php (env)
tests/             # PHPUnit (unit + HTTP + integracja MySQL gate'owana DSN)
```

## Szybki start

```bash
composer install
cp config/proteza.example.php config/proteza.php   # uzupełnij sekrety!
php bin/proteza install                           # DDL tabel (wymaga MySQL)
php -S 127.0.0.1:8080 -t public                   # albo: composer serve
php bin/proteza queue:work                        # worker kolejki (drugi terminal)
```

Baza: example config domyślnie celuje w
`mysql:host=127.0.0.1;dbname=proteza` (user `proteza`) — zmień
`storage.dsn` albo ustaw env `PROTEZA_DB_DSN` / `PROTEZA_DB_USER` /
`PROTEZA_DB_PASS`. Bez działającego MySQL-a `install` kończy się
czytelnym błędem z podpowiedzią.

Sekrety (generuj, nie kopiuj z przykładu):

```bash
php -r 'echo "apa_".bin2hex(random_bytes(24))."\n"."api_".bin2hex(random_bytes(24))."\n";'
```

Bez skonfigurowanych kredensów Apilo (`apilo.access_token`) mutacje i
słowniki zwracają `503 apilo_rest_unavailable` — to oczekiwane: bez
słownika statusów trasa nie rozpoznaje nazwy i nie tworzy joba.

Testy: `composer test` (bez MySQL) albo
`PROTEZA_TEST_DSN='mysql:host=…;dbname=…' composer test` (z integracją).

### Docker

```bash
cp .env.example .env   # uzupełnij sekrety (patrz komentarze w pliku)
docker compose up -d --build
docker compose exec -T web php bin/proteza install   # DDL — bez tego /health=500 i worker w restart loopie
```

`docker-compose` stawia: **mysql** (dane na wolumenie), **web**
(Apache + PHP-FPM-less, docroot `public/`, healthcheck `/health`) i
**worker** (`bin/proteza queue:work`). Konfiguracja kontenera czyta samo
zmienne środowiskowe (`config/proteza.docker.php` — zero sekretów w repo).

## Konfiguracja

Wzór: [`config/proteza.example.php`](config/proteza.example.php) — sekcje
`server`, `app` (`env`, `base_url` do loopbacka spawnera), `mail`, `auth`
(`secret` = `apa_`+48hex, `internal_secret` = `api_`+48hex), `storage`
(`dsn` pusty = tryb Array bez MySQL), `apilo` (`api_endpoint` = host BEZ
`/rest/api`, `access_token`), `sms`, `limits`, `queue`, `gate`, `keepalive`,
`session`, `features`.

Ścieżkę pliku ustawia env `PROTEZA_CONFIG` (domyślnie `config/proteza.php`).

## HTTP — trasy

Pełny kontrakt (koperta, autoryzacja, kody błędów): [docs/API.md](docs/API.md).

```
GET  /health                       publiczny, least-disclosure
GET  /session/status               main Bearer, ?probe=1 = żywa sonda
POST /session/2fa                  main Bearer, bramka przed rate-limitem
POST /session/unblock              main Bearer, {confirm:"unblock"}
GET  /jobs/{id}                    main Bearer
GET  /orders/statuses|payment-types|tags|documents/map   słowniki (MapCache)
GET  /orders                       list + filtr (proxy REST Apilo)
GET  /orders/{id}                  szczegóły
GET  /documents/series             serie numeracji (odczyt, bez kolejki)
GET  /orders/{id}/documents|documents/series|proforma   odczyty (proxy)
GET  /orders/{id}/media/{document} plik dokumentu (proxy)
GET  /products/{sku}               produkt po SKU (proxy)
POST /orders                       utworzenie draftu (kolejka)
POST /orders/{id}/payment-type     panel flow: zmiana formy płatności
POST /orders/{id}/status           mutacja przez kolejkę (idempotencja)
POST /orders/{id}/prices           panel flow: zmiana cen pozycji
POST /orders/{id}/items            panel flow: dopisanie pozycji
POST /orders/{id}/items:remove     panel flow: usunięcie pozycji
POST /orders/{id}/invoice-address  panel flow: dane nabywcy na fakturę
POST /orders/{id}/payments         wpłata (kolejka)
POST /orders/{id}/notes            notatka (kolejka)
POST|DELETE /orders/{id}/tags[/{tag}]  tagi (kolejka)
POST /orders/{id}/document         wystawienie dokumentu (flaga features.document)
POST /webhook/sms                  X-Webhook-Secret albo internal Bearer → 202
POST /internal/jobs/{id}/run       internal Bearer (loopback spawnera)
POST /internal/session/probe       internal Bearer (keepalive)
```

## Znane luki (świadome, nie przypadki)

1. **`sms.driver=pull` niezaimplementowany** — działa tylko `webhook`
   (bootstrap loguje warning i nie podpina źródła).
2. **Brak panel-fallbacku mutacji** — błąd 401/403/5xx z REST nie jest
   ratowany przez panel UI (w wtyczce była faza C); kończy się jako
   `status_change_failed`.
3. **OAuth refresh tokena nie podpięty** — seam `ApiloRest::refresher`
   pusty, 401 = pojedynczy retry bez odświeżenia (wymaga znanego endpointu
   tokena).
4. **Panel-fallback statusu jeszcze nieprzeniesiony** — działają już
   wszystkie operacje panel-flowu (`payment-type`, `prices`, `items`,
   `items:remove`, `invoice-address`) oraz `create`, `status`,
   `payment`, `note`, `tag`, `document`; brakuje ratowania zmiany
   statusu przez panel UI po błędzie REST (w wtyczce: faza D)
   i podpięcia OAuth refresh (faza E).
5. **Rate-limit w pamięci procesu** (`ArrayRateLimiter`) — przy wielu
   workerach podmień implementację na dzieloną (ta sama sygnatura).
6. **Brak trasy `GET /jobs` (lista)** — kontrakt jej nie definiuje;
   dashboard/pytania idą przez `/health` + `GET /jobs/{id}`.

## Licencja

GPL-2.0-or-later — patrz [LICENSE](LICENSE).

## Polski kontekst

`Apilo` to system używany głównie w Polsce — dokumentacja i komunikaty błędów
po polsku są tu celowe; kod i API po angielsku.
