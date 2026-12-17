<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Apilo;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\ApiloRest;
use ProtezaApi\Apilo\OAuthRefresher;
use ProtezaApi\Core\Deadline;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Tests\Support\FakeClock;

/**
 * Kontrakt odświeżania tokenu OAuth (faza E) — seam `ApiloRest::$refresher`.
 *
 * Zakres:
 *  - brak konfiguracji (refresh_token / kredensjały / endpoint) = false
 *    bez żądania;
 *  - sukces: HTTP 201 z accessToken + refreshToken → rotacja pary,
 *    `token_expires_at`, kasowanie backoffu, Basic auth + grantType;
 *  - łańcuch zerwany: 201 bez refreshToken → false i STARA para
 *    nienaruszona;
 *  - odrzucenie (4xx/5xx) i błąd transportu → backoff 300 s × 4^(n-1),
 *    sufit 6 h, bramka bez żądania w oknie;
 *  - token już świeży (podwójna kontrola pod lockiem) → true bez żądania;
 *  - wyczerpany `Deadline` → false bez żądania i bez backoffu;
 *  - integracja z ApiloRest: 401 → refresh → pojedynczy retry z nowym
 *    Bearerem.
 *
 * Zero sieci: FakeHttpClient (skrypty), ArraySettings (lock pass-through),
 * FakeClock (czas stoi).
 */
final class OAuthRefresherTest extends TestCase
{
    private const ENDPOINT = 'https://api.apilo.example';

    private FakeHttpClient $http;
    private ArraySettings $settings;
    private FakeClock $clock;
    private OAuthRefresher $refresher;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->settings = new ArraySettings(['apilo' => [
            'api_endpoint'      => self::ENDPOINT,
            'access_token'      => 'AT1',
            'refresh_token'     => 'RT1',
            'rest_client_id'    => 'cid',
            'rest_client_secret' => 'sec',
        ]]);
        $this->clock     = new FakeClock();
        $this->refresher = new OAuthRefresher($this->http, $this->settings, $this->clock);
    }

    protected function tearDown(): void
    {
        Deadline::clear();
    }

    /** Odpowiedź sukcesu 201 (rotacja pary toków). */
    private function success201(int $ttlSeconds = 7200): string
    {
        return (string) json_encode([
            'accessToken'         => 'AT2',
            'refreshToken'        => 'RT2',
            'accessTokenExpireAt' => date('Y-m-d H:i:s', $this->clock->now() + $ttlSeconds),
        ]);
    }

    /* ======================= konfiguracja ================================ */

    public function testMissingRefreshTokenSkipsWithoutRequest(): void
    {
        $this->settings->set('apilo.refresh_token', '');

        self::assertFalse(($this->refresher)());
        self::assertCount(0, $this->http->requests, 'bez refresh tokena zero żądań');
    }

    public function testMissingClientCredentialsSkipWithoutRequest(): void
    {
        $this->settings->set('apilo.rest_client_secret', '');

        self::assertFalse(($this->refresher)());
        self::assertCount(0, $this->http->requests, 'bez kredensjałów zero żądań');
    }

    public function testMissingEndpointSkipsWithoutRequest(): void
    {
        $this->settings->set('apilo.api_endpoint', '');

        self::assertFalse(($this->refresher)());
        self::assertCount(0, $this->http->requests);
    }

    /* ========================== sukces ==================================== */

    public function testSuccessfulRefreshRotatesPairAndClearsBackoff(): void
    {
        $expiresAt = date('Y-m-d H:i:s', $this->clock->now() + 7200);
        $this->http->script('POST', '/rest/auth/token/', 201, $this->success201());
        $this->settings->set('apilo.refresh_backoff_failures', 4); // poprzedni pass
        $this->settings->set('apilo.refresh_backoff_retry_at', $this->clock->now() - 1);

        self::assertTrue(($this->refresher)());

        self::assertSame('AT2', $this->settings->get('apilo.access_token'));
        self::assertSame('RT2', $this->settings->get('apilo.refresh_token'), 'rotacja refresh tokena');
        self::assertSame($expiresAt, $this->settings->get('apilo.token_expires_at'));
        self::assertSame(0, $this->settings->get('apilo.refresh_backoff_failures'), 'sukces kasuje backoff');
        self::assertSame(0, $this->settings->get('apilo.refresh_backoff_retry_at'));

        $req = $this->http->requests[0];
        self::assertSame(self::ENDPOINT . '/rest/auth/token/', $req['url']);
        self::assertSame(
            ['grantType' => 'refresh_token', 'token' => 'RT1'],
            $req['options']['json']
        );
        self::assertSame(
            'Basic ' . base64_encode('cid:sec'),
            $req['options']['headers']['Authorization']
        );
    }

    public function testFreshTokenSkipsRequestUnderLock(): void
    {
        // Ktoś już odświeżył (podwójna kontrola po przejęciu locka).
        $this->settings->set(
            'apilo.token_expires_at',
            date('Y-m-d H:i:s', $this->clock->now() + 3600)
        );

        self::assertTrue(($this->refresher)(), 'token świeży = odświeżenie niepotrzebne');
        self::assertCount(0, $this->http->requests, 'zero żądań — rotacja jednorazowa');
    }

    /* ====================== błędy i backoff =============================== */

    public function testRejectedRefreshBacksOffAndGateStopsRequests(): void
    {
        $this->http->script('POST', '/rest/auth/token/', 400, '{"message":"bad grant"}');

        self::assertFalse(($this->refresher)());
        self::assertSame(1, $this->settings->get('apilo.refresh_backoff_failures'));
        self::assertSame(
            $this->clock->now() + 300,
            $this->settings->get('apilo.refresh_backoff_retry_at'),
            'pierwsze okno = 300 s'
        );

        // W oknie bramka nie uderza w endpoint.
        self::assertFalse(($this->refresher)());
        self::assertSame(1, $this->http->countRequests('POST', '/rest/auth/token/'));
    }

    public function testBackoffGrowsExponentiallyUpToCap(): void
    {
        $this->http->always('POST', '/rest/auth/token/', 500, '');

        self::assertFalse(($this->refresher)());
        self::assertSame($this->clock->now() + 300, $this->settings->get('apilo.refresh_backoff_retry_at'));

        $this->clock->advance(301);
        self::assertFalse(($this->refresher)());
        self::assertSame($this->clock->now() + 1200, $this->settings->get('apilo.refresh_backoff_retry_at'), '300 × 4');

        $this->clock->advance(1201);
        self::assertFalse(($this->refresher)());
        self::assertSame($this->clock->now() + 4800, $this->settings->get('apilo.refresh_backoff_retry_at'), '300 × 4²');

        // Sufit 6 h niezależnie od liczby prób.
        $this->settings->set('apilo.refresh_backoff_failures', 9);
        $this->settings->set('apilo.refresh_backoff_retry_at', 0);
        self::assertFalse(($this->refresher)());
        self::assertSame(
            $this->clock->now() + OAuthRefresher::BACKOFF_MAX,
            $this->settings->get('apilo.refresh_backoff_retry_at'),
            'sufit 21600 s'
        );
    }

    public function testResponseWithoutRefreshTokenKeepsExistingPair(): void
    {
        // 201 z accessToken, ALE bez refreshToken = zerwany łańcuch rotacji.
        $this->http->script('POST', '/rest/auth/token/', 201, (string) json_encode(['accessToken' => 'AT2']));

        self::assertFalse(($this->refresher)());
        self::assertSame('AT1', $this->settings->get('apilo.access_token'), 'stary access nienaruszony');
        self::assertSame('RT1', $this->settings->get('apilo.refresh_token'), 'stary refresh nienaruszony');
        self::assertSame(1, $this->settings->get('apilo.refresh_backoff_failures'));
    }

    public function testResponseWithoutAccessTokenIsFailure(): void
    {
        $this->http->script('POST', '/rest/auth/token/', 201, (string) json_encode(['refreshToken' => 'RT2']));

        self::assertFalse(($this->refresher)());
        self::assertSame('RT1', $this->settings->get('apilo.refresh_token'));
        self::assertSame(1, $this->settings->get('apilo.refresh_backoff_failures'));
    }

    public function testTransportFailureBacksOff(): void
    {
        $this->http->failWith('POST', '/rest/auth/token/', 'connection refused');

        self::assertFalse(($this->refresher)());
        self::assertSame(1, $this->settings->get('apilo.refresh_backoff_failures'));
        self::assertSame(0, $this->settings->get('apilo.refresh_backoff_last_http'));
    }

    public function testExhaustedDeadlineSkipsWithoutRequestOrBackoff(): void
    {
        Deadline::set(1); // mniej niż SLACK_S = 2 s do końca

        self::assertFalse(($this->refresher)());
        self::assertCount(0, $this->http->requests, 'bez budżetu nie startujemy POST-a');
        self::assertSame(0, (int) $this->settings->get('apilo.refresh_backoff_failures', 0), 'to nie jest awaria endpointu');
    }

    /* ======================= integracja z ApiloRest ======================= */

    public function testRestRefreshesOnceAndRetriesWithNewBearer(): void
    {
        $this->http->script('GET', '/rest/api/orders/1/', 401, '{}');
        $this->http->script('POST', '/rest/auth/token/', 201, $this->success201());
        $this->http->script('GET', '/rest/api/orders/1/', 200, '{"id":"1"}');

        $rest = new ApiloRest($this->http, $this->settings);
        $rest->tokenProvider = fn (): string => (string) $this->settings->get('apilo.access_token', '');
        $rest->refresher     = $this->refresher;

        $out = $rest->request('GET', '/rest/api/orders/1/');

        self::assertTrue($out['success']);
        self::assertSame(['id' => '1'], $out['data']);
        self::assertCount(3, $this->http->requests, '401 + refresh + retry');
        self::assertSame('Bearer AT1', $this->http->requests[0]['options']['headers']['Authorization']);
        self::assertSame('Bearer AT2', $this->http->requests[2]['options']['headers']['Authorization'], 'retry z nowym tokenem');
        self::assertSame('AT2', $this->settings->get('apilo.access_token'));
    }

    public function testRestKeeps401WhenRefreshIsNotConfigured(): void
    {
        $this->settings->set('apilo.refresh_token', '');
        $this->http->script('GET', '/rest/api/orders/1/', 401, '{}');

        $rest = new ApiloRest($this->http, $this->settings);
        $rest->tokenProvider = fn (): string => 'AT1';
        $rest->refresher     = $this->refresher;

        $out = $rest->request('GET', '/rest/api/orders/1/');

        self::assertFalse($out['success']);
        self::assertSame(401, $out['code']);
        self::assertCount(1, $this->http->requests, 'bez refresh = bez ponowienia');
    }
}
