# proteza-api-apilo

**Proteza API dla Apilo — samodzielny serwis + biblioteka. Bez WordPressa.**

A standalone system that gives an Apilo panel a proper REST API: an async job
queue with idempotency, a session gate with cooldown/lockout protection, a
2FA/SMS bridge with pluggable providers, and one uniform response envelope.

> **Status: w budowie** (ekstrakcja logiki z działającej wtyczki
> `apilo-proteza-api` — 658 asercji testów, które przechodzą na DEV).
> Wtyczka WP pozostaje osobnym, działającym projektem — ten repo jest jej
> samodzielnym odpowiednikiem.

## Co dostajesz (kiedy skończymy)

| Element | Opis |
|---|---|
| **Kontrakt REST** | `Bearer` + rate-limit, envelope `{success, error:{code}}`, `202 {jobId}`, `?wait=1`, `dry_run`, `Idempotency-Key` |
| **Kolejka** | backoff, sweep osieroconych zadań, idempotentne ponowienia — storage przez port (`PdoStorage` / MySQL) |
| **SessionGate** | maszyna stanów sesji panelu: cooldown, lockout, least-disclosure `/health` |
| **Most SMS 2FA** | własny REST-webhook + wymienialne źródła SMS (`SmsSourceInterface`), konfigurowalny nadawca/wzorzec kodu/czasy |
| **CLI** | `bin/proteza` — status, kolejkowanie, uruchom serwisu |
| **Dashboard** | lekki panel HTTP: kolejka, logi, sesja |

## Architektura

```
src/
├── Core/       # kontrakt odpowiedzi, wzorce domenowe (bez zależności)
├── Ports/      # interfejsy: Clock, Settings, Http, Storage, Scheduler, Sms, Mailer
├── Infra/      # implementacje portów (Guzzle, PDO, syslog...)
├── Queue/      # runner zadań + backoff + sweep
├── Gate/       # SessionGate
├── Http/       # Slim: trasy, middleware (auth, rate-limit, envelope)
├── Domain/Apilo/  # klient panelu i payloady Apilo
└── Cli/        # konsola
```

Logika przenoszona jest 1:1 z wtyczki (tam: `includes/`), z wołań WordPressa
wyciętych na porty. Wtyczka nie jest zależna od tego repo ani odwrotnie.

## Szybki start (docelowo)

```bash
composer install
cp config/proteza.example.php config/proteza.php   # uzupełnij sekrety
bin/proteza serve
composer test
```

## Licencja

GPL-2.0-or-later — patrz [LICENSE](LICENSE).

## Polski kontekst

`Apilo` to system używany głównie w Polsce — dokumentacja i komunikaty błędów
po polsku są tu celowe; kod i API po angielsku.
