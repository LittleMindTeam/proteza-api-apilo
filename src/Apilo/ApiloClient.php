<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Core\Deadline;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Gate\SessionStore;
use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Settings\SettingsInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Klient panelu Apilo (UI): logowanie, ściana 2FA, sonda sesji, pobieranie
 * stron z re-loginem. Port z wtyczki `includes/Session/ApiloClient.php`
 * (832 linie) na porty nowego systemu:
 *
 *  - cURL + jar        → PanelTransportInterface (jar w SessionStore),
 *  - get_option        → SettingsInterface (`apilo.*`, `session.*`),
 *  - Log::push (WP)    → LoggerInterface,
 *  - SessionGate stat. → instancja z constructor injection,
 *  - most SMS          → SmsOtpBridge (Ports/Sms).
 *
 * Bramka: ta klasa NIE robi begin()/end() wokół seamu `twoFactor()` —
 * robi to handler HTTP (App::twoFactor). Klient woła bramkę tylko przy
 * re-logowaniu w `fetchPageWithRellogin()` (wzór z wtyczki, tam begin
 * należy do ścieżki relogin).
 *
 * Seamy dla Ctx (wstrzykiwane jako [client, 'method']):
 *  - twoFactor(string $code): array{success, code, gateOutcome, message}
 *  - probe(): array{result: alive|dead|not_configured|..., state: string}
 */
final class ApiloClient
{
    /** Domyślny timeout żądania panelu (s) — jak we wtyczce. */
    private const TIMEOUT = 28;

    /** @var string Login właściciela bieżącego jara. */
    private string $sessionUser = '';

    public function __construct(
        private readonly SettingsInterface $settings,
        private readonly PanelTransportInterface $transport,
        private readonly SessionStore $store,
        private readonly SessionGate $gate,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger = new NullLogger(),
        private ?SmsOtpBridge $sms = null,
    ) {
    }

    public function setSmsBridge(?SmsOtpBridge $bridge): void
    {
        $this->sms = $bridge;
    }

    /* ================================================================== *
     * Konfiguracja + stan sesji (bez sieci — GET /session/status)
     * ================================================================== */

    /** @return array{user:string, pass:string, base:string} */
    public function credentials(): array
    {
        return [
            'user' => (string) $this->settings->get('apilo.ui_login', ''),
            'pass' => (string) $this->settings->get('apilo.ui_password', ''),
            'base' => rtrim((string) $this->settings->get('apilo.panel_base', ''), '/'),
        ];
    }

    public function isConfigured(): bool
    {
        $c = $this->credentials();
        return '' !== $c['user'] && '' !== $c['pass'] && '' !== $c['base'];
    }

    /** Zapisuje ostatni znany stan sesji: active | need_2fa | expired | not_configured. */
    public function rememberState(string $state, string $source = ''): void
    {
        $now = $this->clock->now();
        $this->settings->set('session.state', $state);
        $this->settings->set('session.last_check_at', $now);
        $this->settings->set('session.last_check_text', date('Y-m-d H:i:s', $now));
        $this->settings->set('session.last_check_source', $source);
    }

    /** @return array{state:string, at:int, at_text:string, source:string} */
    public function lastState(): array
    {
        $stored = (string) $this->settings->get('session.state', '');
        $out = [
            'state'   => in_array($stored, ['active', 'need_2fa', 'expired', 'not_configured'], true) ? $stored : 'unknown',
            'at'      => (int) $this->settings->get('session.last_check_at', 0),
            'at_text' => (string) $this->settings->get('session.last_check_text', ''),
            'source'  => (string) $this->settings->get('session.last_check_source', ''),
        ];
        return $out;
    }

    /* ================================================================== *
     * Detekcja ścian panelu (czyste funkcje — port 1:1)
     * ================================================================== */

    /** Czy odpowiedź to strona logowania (302 → /authorization/login albo formularz hasła). */
    public static function looksLikeLoginPage(string $body, string $redirect): bool
    {
        if (false !== stripos($redirect, '/authorization/login')) {
            return true;
        }
        return false !== stripos($body, 'name="_password"');
    }

    /** Czy odpowiedź to ściana 2FA (formularz OTP). */
    public static function looksLike2faPage(string $body, string $redirect): bool
    {
        if (false !== stripos($redirect, '/authorization/2fa')) {
            return true;
        }
        return false !== stripos($body, 'name="_auth_code"')
            || false !== stripos($body, '/authorization/2fa_check');
    }

    /**
     * Czy przy tym GET-ie warto ponowić login (jedna powtórka).
     * Ściany 2FA nie uruchamiają powtórki; błędy sieciowe (code 0 / 404 /
     * 5xx) też nie — re-login unieważnia sesję per login.
     */
    public static function needsRelogin(int $code, string $body, string $redirect): bool
    {
        $onLogin = self::looksLikeLoginPage($body, $redirect);
        $on2fa   = self::looksLike2faPage($body, $redirect);
        return !$on2fa && ($onLogin || (200 === $code && '' === $body));
    }

    /** Komunikat blokady 2FA — jedno źródło prawdy. */
    public static function message2faWall(): string
    {
        return 'Panel Apilo wymaga potwierdzenia 2FA (kod jednorazowy) przy logowaniu konta — sesja nieaktywna do czasu domknięcia 2FA.';
    }

    /** Wartość <input name="X" value="..."> z HTML (podwójne lub jedne cudzysłowy). */
    public static function extractInputValue(string $html, string $name): string
    {
        $q = preg_quote($name, '/');
        if (preg_match('/<input[^>]*\bname=["\']' . $q . '["\'][^>]*>/i', $html, $m)) {
            return self::attr($m[0], 'value');
        }
        return '';
    }

    public static function attr(string $tagOrAttrs, string $name): string
    {
        $q = preg_quote($name, '/');
        if (preg_match('/' . $q . '\s*=\s*"([^"]*)"/i', $tagOrAttrs, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (preg_match('/' . $q . "\s*=\s*'([^']*)'/i", $tagOrAttrs, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return '';
    }

    /* ================================================================== *
     * Sesja cookie (jar)
     * ================================================================== */

    /**
     * Uruchamia blok pracy w sesji cookie: init jara → praca → persist
     * zawsze w finally (nawet po błędzie — jary ze ścianą 2FA są nieszkodliwe).
     *
     * @param callable fn(ApiloClient $client, array{user,pass,base} $credentials): array
     * @return array Wynik callbacku albo {success:false, code:cookie_temp_failed}.
     */
    public function withSession(callable $fn): array
    {
        $credentials = $this->credentials();
        if (!$this->openJar($credentials['user'])) {
            return ['success' => false, 'code' => 'cookie_temp_failed', 'message' => 'cookie_temp_failed'];
        }
        try {
            return $fn($this, $credentials);
        } finally {
            $this->closeJar();
        }
    }

    private function openJar(string $user): bool
    {
        if (!$this->transport->beginJar($this->store->load($user))) {
            return false;
        }
        $this->sessionUser = $user;
        return true;
    }

    /** Persist jara ZAWSZE — odczyt sklepu tylko gdy mamy login. */
    private function closeJar(): void
    {
        if ('' === $this->sessionUser) {
            $this->transport->endJar();
            return;
        }
        $jar = $this->transport->endJar();
        if ('' !== $jar) {
            $this->store->save($this->sessionUser, $jar);
        }
        $this->sessionUser = '';
    }

    /** Podmienia roboczy jar zawartością ze sklepu (wyścig 2FA — bez persistu). */
    private function reloadJar(): void
    {
        if ('' === $this->sessionUser) {
            return;
        }
        $jar = $this->store->load($this->sessionUser);
        if ('' !== $jar) {
            $this->transport->reloadJar($jar);
        }
    }

    /**
     * Żądanie przez transport z guardem budżetu inline (R4): przy wyczerpanym
     * budżecie nie otwieramy połączenia — code 0 + `budget: 1`.
     *
     * @param array<string, string|list<string>>|null $postFields
     * @param list<string>                            $extraHeaders
     * @return array{code:int, body:string, redirect:string, budget?:int}
     */
    private function http(string $method, string $url, ?array $postFields = null, array $extraHeaders = []): array
    {
        if (Deadline::exhausted()) {
            return ['code' => 0, 'body' => '', 'redirect' => '', 'budget' => 1];
        }
        return $this->transport->request($method, $url, $postFields, $extraHeaders);
    }

    /**
     * Publiczny dostęp do transportu panelu W OBRĘBIE sesji (jara) —
     * operacje panel-flow (payment-type, panel-fallback statusu) zapisują
     * i odpytują formularz tym samym clientem, co fetchPageWithRellogin.
     *
     * Wołaj z poziomu withSession() (albo wewnątrz callbacku, który dostał
     * clienta) — poza jarem transport zgłasza błąd.
     *
     * @param array<string, string|list<string>>|null $postFields pola formularza (POST).
     * @return array{code:int, body:string, redirect:string, budget?:int}
     */
    public function request(string $method, string $url, ?array $postFields = null, array $extraHeaders = []): array
    {
        return $this->http($method, $url, $postFields, $extraHeaders);
    }

    /* ================================================================== *
     * Logowanie
     * ================================================================== */

    /**
     * POST /authorization/check/ po GET login (CSRF).
     *
     * @return array{success:bool, wall:string, message:string}
     *         wall: '' | 'login' | '2fa'
     */
    public function login(string $base, string $user, string $pass): array
    {
        $loginUrl = $base . '/authorization/login/';
        $page = $this->http('GET', $loginUrl);
        if (200 !== (int) ($page['code'] ?? 0) || '' === (string) ($page['body'] ?? '')) {
            $this->logger->error('login: GET strony logowania nieudany', ['step' => 'get_login', 'code' => $page['code'] ?? 0]);
            return ['success' => false, 'wall' => '', 'message' => 'Nie udało się otworzyć strony logowania Apilo.'];
        }

        $csrf = self::extractInputValue((string) $page['body'], '_csrf_token');
        if ('' === $csrf) {
            // Aktywna sesja: GET /authorization/login/ nie zwraca formularza.
            $this->logger->error('login: brak CSRF', ['step' => 'csrf']);
            return ['success' => false, 'wall' => '', 'message' => 'Brak tokenu CSRF na stronie logowania Apilo.'];
        }

        $check = $this->http(
            'POST',
            $base . '/authorization/check/',
            [
                '_username'   => $user,
                '_password'   => $pass,
                '_auth'       => '',
                '_csrf_token' => $csrf,
            ],
            ['Referer: ' . $loginUrl]
        );

        $code = (int) ($check['code'] ?? 0);
        $body = (string) ($check['body'] ?? '');
        $loc  = (string) ($check['redirect'] ?? '');

        if ($code >= 400) {
            $this->logger->error('login: HTTP >= 400', ['step' => 'check', 'code' => $code]);
            return ['success' => false, 'wall' => '', 'message' => 'Błąd HTTP przy logowaniu do Apilo.'];
        }
        if (self::looksLikeLoginPage($body, $loc)) {
            $this->rememberState('expired', 'login');
            $this->logger->error('login: odrzucony', ['step' => 'check', 'wall' => 'login']);
            return ['success' => false, 'wall' => 'login', 'message' => 'Nieprawidłowy login lub hasło do panelu Apilo.'];
        }
        if (self::looksLike2faPage($body, $loc)) {
            $this->rememberState('need_2fa', 'login');
            $this->logger->info('login: ściana 2FA', ['step' => 'check', 'wall' => '2fa']);
            return ['success' => false, 'wall' => '2fa', 'message' => self::message2faWall()];
        }

        $this->rememberState('active', 'login');
        $this->logger->info('login: OK', ['step' => 'check']);
        return ['success' => true, 'wall' => '', 'message' => ''];
    }

    /**
     * Sonda sesji: GET /authorization/login/ z zapisanym jar (zero logowania,
     * zero SMS). Niepewność (błąd sieci → pusty body i redirect) = 'alive':
     * przy usterce sieci handshake mógłby niepotrzebnie zużyć SMS.
     *
     * @return string alive | dead | not_configured | cookie_temp_failed
     */
    public function sessionAlive(): string
    {
        $c = $this->credentials();
        if ('' === $c['user'] || '' === $c['pass'] || '' === $c['base']) {
            $this->rememberState('not_configured', 'probe');
            return 'not_configured';
        }
        if (!$this->openJar($c['user'])) {
            return 'cookie_temp_failed';
        }
        try {
            $probe = $this->http('GET', $c['base'] . '/authorization/login/');
            $body  = (string) ($probe['body'] ?? '');
            $redir = (string) ($probe['redirect'] ?? '');
            $state = (self::looksLikeLoginPage($body, $redir) || self::looksLike2faPage($body, $redir))
                ? 'dead'
                : 'alive';
            $this->rememberState('alive' === $state ? 'active' : 'expired', 'probe');
            // martwy stan zawsze do logu (on uruchamia auto-handshake)
            $this->logger->info('sonda sesji', ['result' => $state, 'code' => $probe['code'] ?? 0]);
            return $state;
        } finally {
            $this->closeJar();
        }
    }

    /**
     * Seam Ctx `probe` — sonda dla /session/status?probe=1 i keepalive.
     *
     * @return array{result:string, state:string}
     */
    public function probe(): array
    {
        $result = $this->sessionAlive();
        return ['result' => $result, 'state' => $this->lastState()['state']];
    }

    /**
     * GET strony z jednym odświeżeniem sesji. Operacja NIE loguje się sama
     * przy ścianie 2FA (need_2fa → kod 'need_2fa' w gate, bez żądań);
     * re-login przechodzi przez SessionGate (lock + cooldown).
     *
     * Wymaga otwartego jara — wołaj przez withSession().
     *
     * @return array{body:string, code:int, redirect:string, ok:bool, on_login:bool,
     *               on_2fa:bool, retried:bool, relogin_error:string, gate:string,
     *               budget:int, diag:array<string,mixed>}
     */
    public function fetchPageWithRellogin(string $url): array
    {
        $c       = $this->credentials();
        $attempt = $this->http('GET', $url);
        $code    = (int) ($attempt['code'] ?? 0);
        $body    = (string) ($attempt['body'] ?? '');
        $redirect = (string) ($attempt['redirect'] ?? '');

        $onLogin      = self::looksLikeLoginPage($body, $redirect);
        $on2fa        = self::looksLike2faPage($body, $redirect);
        $retried      = false;
        $reloginError = '';
        $gateCode     = '';

        if (self::needsRelogin($code, $body, $redirect)) {
            if ('need_2fa' === $this->lastState()['state']) {
                // Sesja czeka na kod 2FA — POST /authorization/check/ tylko
                // odbiłby się od ściany (limitowany budżet checków). Ścieżka
                // BEZ żądań: gate 'need_2fa' → agenci mapują na 2fa_required.
                $on2fa        = true;
                $gateCode     = 'need_2fa';
                $reloginError = self::message2faWall();
            } else {
                $refusal = $this->gate->begin('relogin');
                if (null !== $refusal) {
                    $gateCode     = (string) $refusal['code'];
                    $reloginError = (string) $refusal['message'];
                    $this->logger->info('bramka odmówiła relogin', [
                        'event' => 'refused', 'via' => 'relogin', 'code' => $gateCode,
                        'next'  => (int) $refusal['nextAttemptAt'],
                    ]);
                } else {
                    $outcome = 'infra'; // gdyby login() rzucił wyjątek
                    try {
                        $retried = true;
                        $relogin = $this->login($c['base'], $c['user'], $c['pass']);
                        $outcome = self::loginGateOutcome($relogin);
                        if (empty($relogin['success'])) {
                            $reloginError = (string) ($relogin['message'] ?? '');
                            if ('2fa' === ($relogin['wall'] ?? '')) {
                                $on2fa = true;
                            }
                        } else {
                            $attempt  = $this->http('GET', $url);
                            $code     = (int) ($attempt['code'] ?? 0);
                            $body     = (string) ($attempt['body'] ?? '');
                            $redirect = (string) ($attempt['redirect'] ?? '');
                            $onLogin  = self::looksLikeLoginPage($body, $redirect);
                            $on2fa    = self::looksLike2faPage($body, $redirect);
                        }
                    } finally {
                        $this->gate->end($outcome);
                    }
                }
            }
        }

        $diag = [
            'code'     => $code,
            'on_login' => $onLogin,
            'on_2fa'   => $on2fa,
            'retried'  => $retried,
            'redirect' => mb_substr($redirect, 0, 200),
        ];
        if ('' !== $reloginError) {
            $diag['relogin_error'] = mb_substr($reloginError, 0, 200);
        }
        if ('' !== $gateCode) {
            $diag['gate'] = $gateCode;
        }
        if (200 === $code && '' !== $body) {
            $diag['body_len'] = strlen($body);
        }

        return [
            'body'          => $body,
            'code'          => $code,
            'redirect'      => $redirect,
            'ok'            => 200 === $code && '' !== $body && !$onLogin && !$on2fa,
            'on_login'      => $onLogin,
            'on_2fa'        => $on2fa,
            'retried'       => $retried,
            'relogin_error' => $reloginError,
            'gate'          => $gateCode,
            // Budżet inline z ostatniego http() — operacje panel-flow mapują
            // go na `inline_budget_exceeded` (1:1 ze wtyczką, page['budget']).
            'budget'        => (int) ($attempt['budget'] ?? 0),
            'diag'          => $diag,
        ];
    }

    /**
     * Wynik `login()` → werdykt SessionGate.
     * ok: sukces albo ściana 2FA (codzienny, oczekiwany stan — nie liczymy
     * jako reject); reject: wall=login; infra: nie doszło do weryfikacji.
     */
    public static function loginGateOutcome(array $login): string
    {
        if (!empty($login['success']) || '2fa' === ($login['wall'] ?? '')) {
            return 'ok';
        }
        if ('login' === ($login['wall'] ?? '')) {
            return 'reject';
        }
        return 'infra';
    }

    /* ================================================================== *
     * 2FA
     * ================================================================== */

    /**
     * Seam Ctx `twoFactor` — ciało handshakeu BEZ bramki (bramkę trzyma
     * handler HTTP w App: begin → rate-limit → ten seam → end).
     *
     * @param string $code Kod OTP; '' = kod z mostu SMS (auto-handshake E3).
     * @return array{success:bool, code:string, gateOutcome:string, message:string}
     */
    public function twoFactor(string $code = ''): array
    {
        try {
            $out = $this->runTwoFactor($code);
        } catch (\Throwable $e) {
            // Wyjątek = awaria po naszej stronie → infra (cooldown, nie 'none').
            $this->logger->error('2FA: wyjątek w handshakeu', ['exception' => $e::class]);
            return [
                'success'    => false,
                'code'       => 'apilo_2fa_failed',
                'gateOutcome' => 'infra',
                'message'    => 'Potwierdzenie 2FA nie powiodło się.',
            ];
        }
        $out['gateOutcome'] = self::gateOutcome((string) ($out['code'] ?? 'apilo_2fa_failed'));
        return $out;
    }

    /**
     * Kod wyniku handshakeu → werdykt bramki (port 1:1).
     *
     * - ''      — sukces;
     * - reject  — Apilo odrzuciło (login_failed / invalid_code);
     * - none    — brak kontaktu z panelem (konfiguracja / cookie);
     * - infra   — awaria po naszej stronie albo panel nieosiągalny.
     */
    public static function gateOutcome(string $code): string
    {
        if ('' === $code) {
            return 'ok';
        }
        if (in_array($code, ['login_failed', 'invalid_code'], true)) {
            return 'reject';
        }
        if (in_array($code, ['not_configured', 'cookie_temp_failed'], true)) {
            return 'none';
        }
        return 'infra';
    }

    /**
     * Pełny handshake 2FA od zera — ciało bez bramki, wołane wyłącznie
     * przez twoFactor().
     *
     *   1. POST /authorization/check/ → ściana 2FA (CSRF sesji 2FA);
     *   2. GET /authorization/2fa/    → świeży token + trigger SMS;
     *   3. POST /authorization/2fa_check/ z `_auth_code`, `_csrf_token`,
     *      `_auth`, `_trusted=1`;
     *   4. odpowiedź WCIĄŻ formularzem 2FA = zły kod — wtedy sondujemy
     *      świeższy jar (wyścig z drugim handshake).
     *
     * @return array{success:bool, code:string, message:string}
     */
    private function runTwoFactor(string $code = ''): array
    {
        $c = $this->credentials();
        $out = ['success' => false, 'code' => 'apilo_2fa_failed', 'message' => 'Potwierdzenie 2FA nie powiodło się.'];

        if ('' === $c['user'] || '' === $c['pass'] || '' === $c['base']) {
            $out['code']    = 'not_configured';
            $out['message'] = 'Brak konfiguracji panelu Apilo (login/hasło/base).';
            return $out;
        }
        // Chwila startu próby: kod z mostku TYLKO jeśli powstał po tym
        // momencie — inaczej stary (ale świeży) kod z poprzedniej próby
        // wygra wyścig z nadjeżdżającym SMS-em (invalid_code pali cooldown).
        $since = $this->clock->now();
        if (!$this->openJar($c['user'])) {
            $out['code']    = 'cookie_temp_failed';
            $out['message'] = 'Nie udało się przygotować jara sesji.';
            return $out;
        }

        try {
            // 1) POST check — oczekiwana ściana 2FA (hasło poprawne).
            $login = $this->login($c['base'], $c['user'], $c['pass']);
            $wall  = (string) ($login['wall'] ?? '');
            if ('' === $wall && !empty($login['success'])) {
                return ['success' => true, 'code' => '', 'message' => 'already_authenticated'];
            }
            if ('2fa' !== $wall) {
                if ('login' === $wall) {
                    // Apilo ODRZUCIŁO hasło — realny reject (bramka liczy).
                    $out['code']    = 'login_failed';
                    $out['message'] = (string) ($login['message'] ?? 'Logowanie do panelu Apilo nie powiodło się.');
                    return $out;
                }
                // wall='' — awaria po NASZEJ stronie (GET/CSRF/HTTP). Sondujemy
                // aktywną sesję TYLKO przy poprawnym HTTP: probe na żywym URL
                // zawsze „wygląda" jak login, a przy code=0 pusty redirect
                // wyglądałby jak „już zlogowany" — oba fałszywe werdykty.
                $probe = $this->http('GET', $c['base'] . '/authorization/login/');
                $pcode = (int) ($probe['code'] ?? 0);
                $pbody = (string) ($probe['body'] ?? '');
                $predir = (string) ($probe['redirect'] ?? '');
                if (200 === $pcode
                    && !self::looksLikeLoginPage($pbody, $predir)
                    && !self::looksLike2faPage($pbody, $predir)) {
                    return ['success' => true, 'code' => '', 'message' => 'already_authenticated'];
                }
                $out['code']    = 'login_unavailable';
                $out['message'] = (string) ($login['message'] ?? 'Panel Apilo chwilowo nieosiągalny — logowanie odłożone.');
                return $out;
            }

            // 2) Świeży formularz OTP — TO wywołanie triggeruje SMS z kodem.
            $twoUrl = $c['base'] . '/authorization/2fa/';
            $page   = $this->http('GET', $twoUrl);
            $body   = (string) ($page['body'] ?? '');
            if (!self::looksLike2faPage($body, (string) ($page['redirect'] ?? ''))) {
                $out['code']    = 'wall_missing';
                $out['message'] = 'Nie udało się otworzyć strony potwierdzenia 2FA w Apilo.';
                return $out;
            }
            $csrf = self::extractInputValue($body, '_csrf_token');
            if ('' === $csrf) {
                $out['code']    = 'csrf_missing';
                $out['message'] = 'Brak tokenu CSRF na stronie potwierdzenia 2FA Apilo.';
                return $out;
            }
            $trusted = self::extractInputValue($body, '_trusted');
            if ('' === $trusted) {
                $trusted = '1'; // checkbox „ufaj urządzeniu" niezaznaczony nie wysyła value.
            }
            $auth = self::extractInputValue($body, '_auth');

            // 3) Brak kodu ręcznego → most SMS (E3).
            if ('' === trim($code)) {
                if (null === $this->sms) {
                    $out['code']    = 'code_required';
                    $out['message'] = 'Wymagany kod 2FA — podaj kod z SMS (most SMS nie jest jeszcze włączony).';
                    return $out;
                }
                $wait = (int) $this->settings->get('sms.wait_seconds', 25);
                $hit  = $this->sms->waitForCode($wait, $since);
                if (null === $hit) {
                    $out['code']    = 'sms_timeout';
                    $out['message'] = 'Kod SMS z Apilo nie dotarł w wymaganym czasie — wpisz kod ręcznie albo spróbuj ponownie.';
                    $this->logger->error('2FA: timeout mostu SMS', ['step' => 'sms_wait']);
                    return $out;
                }
                $code = $hit['code'];
            }

            // 4) Wysyłka kodu.
            $check = $this->http(
                'POST',
                $c['base'] . '/authorization/2fa_check/',
                [
                    '_auth_code'  => $code,
                    '_csrf_token' => $csrf,
                    '_auth'       => $auth,
                    '_trusted'    => $trusted,
                ],
                ['Referer: ' . $twoUrl]
            );
            $checkBody = (string) ($check['body'] ?? '');

            // 5) Wciąż formularz 2FA = zły kod — ale może drugi handshake
            //    (keep-alive / inny klient) zdążył zweryfikować sesję.
            if (self::looksLike2faPage($checkBody, (string) ($check['redirect'] ?? ''))) {
                $this->reloadJar();
                $probe  = $this->http('GET', $c['base'] . '/authorization/login/');
                $pbody  = (string) ($probe['body'] ?? '');
                $predir = (string) ($probe['redirect'] ?? '');
                if (!self::looksLikeLoginPage($pbody, $predir)
                    && !self::looksLike2faPage($pbody, $predir)) {
                    $this->rememberState('active', '2fa_reprobe');
                    $this->logger->info('2FA: zweryfikowane reprobe (wyścig)', ['step' => '2fa_check']);
                    return ['success' => true, 'code' => '', 'message' => 'already_authenticated'];
                }
                $out['code']    = 'invalid_code';
                $out['message'] = 'Kod 2FA nieprawidłowy lub wygasły — sprawdź godzinę i wpisz kod ponownie.';
                $this->rememberState('need_2fa', '2fa_check');
                $this->logger->error('2FA: zły kod', ['step' => '2fa_check']);
                return $out;
            }

            $this->rememberState('active', '2fa_check');
            $this->logger->info('2FA:OK', ['step' => '2fa_check']);
            return ['success' => true, 'code' => '', 'message' => 'two_factor_verified'];
        } finally {
            $this->closeJar();
        }
    }
}
