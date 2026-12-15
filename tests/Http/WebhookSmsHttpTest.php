<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Apilo\SmsOtpBridge;
use ProtezaApi\Infra\Sms\WebhookSmsSource;
use ProtezaApi\Tests\Support\HttpHarness;

/**
 * POST /webhook/sms — wejście SMS do skrzynki mostu 2FA (faza 6).
 *
 * Auth: X-Webhook-Secret (sekret dostawcy) albo Bearer sekretu
 * wewnętrznego. Ścieżka jest POZA /internal/* — auth handlerowe.
 */
final class WebhookSmsHttpTest extends TestCase
{
    private HttpHarness $h;
    private WebhookSmsSource $sms;

    protected function setUp(): void
    {
        $this->h = HttpHarness::make([
            'settings' => ['sms' => [
                'webhook_secret' => 'whsec_test',
                // Most szuka fragmentu nadawcy w polu `from`.
                'sender' => '+48500111222',
            ]],
        ]);
        $this->sms = new WebhookSmsSource($this->h->settings, $this->h->clock);
        $this->h->ctx->sms = $this->sms;
    }

    private function payload(array $over = []): array
    {
        return ['from' => '+48500111222', 'text' => 'kod weryfikacyjny to 123456'] + $over;
    }

    public function testAcceptsWithWebhookSecret(): void
    {
        [$status, $body] = $this->h->request('POST', '/webhook/sms', [
            'headers' => ['X-Webhook-Secret' => 'whsec_test'],
            'json' => $this->payload(),
        ]);

        self::assertSame(202, $status);
        self::assertTrue($body['success']);
        self::assertTrue($body['accepted']);

        $inbox = iterator_to_array($this->sms->since(0), false);
        self::assertCount(1, $inbox);
        self::assertSame('+48500111222', $inbox[0]->from);
    }

    public function testAcceptsWithInternalBearer(): void
    {
        // Klient, który umie wysłać Authorization — sekret wewnętrzny działa.
        [$status] = $this->h->request('POST', '/webhook/sms', $this->h->internal([
            'json' => $this->payload(),
        ]));
        self::assertSame(202, $status);
        self::assertCount(1, iterator_to_array($this->sms->since(0), false));
    }

    public function testMainBearerDoesNotOpenWebhook(): void
    {
        // Główny sekret NIE jest sekretem webhooka — 401.
        [$status, $body] = $this->h->request('POST', '/webhook/sms', $this->h->authed([
            'json' => $this->payload(),
        ]));
        self::assertSame(401, $status);
        self::assertSame('invalid_token', $body['error']['code']);
    }

    public function testMissingOrWrongSecretIs401(): void
    {
        foreach ([null, 'zly_sekret', ''] as $secret) {
            $headers = null === $secret ? [] : ['X-Webhook-Secret' => $secret];
            [$status, $body] = $this->h->request('POST', '/webhook/sms', [
                'headers' => $headers,
                'json' => $this->payload(),
            ]);
            self::assertSame(401, $status, 'sekret: ' . var_export($secret, true));
            self::assertSame('invalid_token', $body['error']['code']);
        }
        self::assertCount(0, iterator_to_array($this->sms->since(0), false), 'odrzucone = nic w skrzynce');
    }

    public function testUnconfiguredWebhookSecretRejectsEverything(): void
    {
        // Pusty sekret w konfiguracji = webhook wyłączony (nie „każdy może").
        $h = HttpHarness::make(['settings' => ['sms' => ['webhook_secret' => '']]]);
        $h->ctx->sms = new WebhookSmsSource($h->settings, $h->clock);

        [$status, $body] = $h->request('POST', '/webhook/sms', [
            'headers' => ['X-Webhook-Secret' => ''],
            'json' => $this->payload(),
        ]);
        self::assertSame(401, $status);
        self::assertSame('invalid_token', $body['error']['code']);
    }

    public function testMissingBridgeIs503AfterAuth(): void
    {
        // Sekret OK, ale most niepodpięty (ctx->sms = null) → 503.
        $h = HttpHarness::make(['settings' => ['sms' => ['webhook_secret' => 'whsec_test']]]);
        [$status, $body] = $h->request('POST', '/webhook/sms', [
            'headers' => ['X-Webhook-Secret' => 'whsec_test'],
            'json' => $this->payload(),
        ]);
        self::assertSame(503, $status);
        self::assertSame('sms_bridge_unavailable', $body['error']['code']);
    }

    public function testInvalidPayloadIs422(): void
    {
        $bad = [
            'brak from' => ['text' => 'kod 123456'],
            'brak text' => ['from' => '+481'],
            'from za długi' => ['from' => str_repeat('a', 65), 'text' => 'x'],
            'receivedAt z przyszłości' => $this->payload([
                'receivedAt' => $this->h->clock->now() + 3600,
            ]),
        ];
        foreach ($bad as $label => $json) {
            [$status, $body] = $this->h->request('POST', '/webhook/sms', [
                'headers' => ['X-Webhook-Secret' => 'whsec_test'],
                'json' => $json,
            ]);
            self::assertSame(422, $status, $label);
            self::assertSame('invalid_sms_payload', $body['error']['code'], $label);
        }
        self::assertCount(0, iterator_to_array($this->sms->since(0), false));
    }

    public function testInvalidUtf8PayloadIs422(): void
    {
        // Body form-urlencoded z błędnym UTF-8 (0xB1 bez kontynuacji) —
        // odrzucamy 422, zanim zniekształcenie trafiłoby do ring buffera.
        $body = 'from=%2B48500111222&text=' . rawurlencode("kod \xB1 zly");
        [$status, $resp] = $this->h->request('POST', '/webhook/sms', [
            'headers' => ['X-Webhook-Secret' => 'whsec_test'],
            'body' => $body,
            'contentType' => 'application/x-www-form-urlencoded',
        ]);
        self::assertSame(422, $status);
        self::assertSame('invalid_sms_payload', $resp['error']['code']);
        self::assertCount(0, iterator_to_array($this->sms->since(0), false), 'zły UTF-8 nie trafia do skrzynki');
    }

    public function testGetOnWebhookPathRequiresAuth(): void
    {
        // Bypass auth dotyczy tylko POST — GET bez tokenu idzie zwykłą
        // ścieżką (401, nie 405: brak oracle istnienia trasy dla anonima).
        [$status, $body] = $this->h->request('GET', '/webhook/sms');
        self::assertSame(401, $status);
        self::assertSame('missing_token', $body['error']['code']);
    }

    public function testBridgeReadsCodeDeliveredByWebhook(): void
    {
        // Pełny przepływ: webhook → skrzynka → most 2FA znajduje kod.
        [$status] = $this->h->request('POST', '/webhook/sms', [
            'headers' => ['X-Webhook-Secret' => 'whsec_test'],
            'json' => $this->payload(),
        ]);
        self::assertSame(202, $status);

        $bridge = new SmsOtpBridge($this->sms, $this->h->settings, $this->h->clock);
        $best = $bridge->bestCode($this->h->clock->now() - 30);

        self::assertNotNull($best, 'most znajduje kod dostarczony webhookowi');
        self::assertSame('123456', $best['code']);
    }

    public function testStaleSmsIsNotPickedByBridge(): void
    {
        // SMS sprzed okna świeżości (max_age_seconds=300) most pomija.
        $old = $this->h->clock->now() - 600;
        $this->sms->push('+48500111222', 'kod weryfikacyjny to 111111', $old);

        $bridge = new SmsOtpBridge($this->sms, $this->h->settings, $this->h->clock);
        self::assertNull($bridge->bestCode($this->h->clock->now() - 30));
    }

    public function testRateLimitStillAppliesToWebhook(): void
    {
        // limits.global: [180, 60] — webhook też jest limity (bucket global).
        $h = HttpHarness::make([
            'settings' => [
                'sms' => ['webhook_secret' => 'whsec_test'],
                'limits' => ['global' => [2, 60]],
            ],
        ]);
        $h->ctx->sms = new WebhookSmsSource($h->settings, $h->clock);

        $opts = ['headers' => ['X-Webhook-Secret' => 'whsec_test'], 'json' => $this->payload()];
        self::assertSame(202, $h->request('POST', '/webhook/sms', $opts)[0]);
        self::assertSame(202, $h->request('POST', '/webhook/sms', $opts)[0]);

        [$status, $body] = $h->request('POST', '/webhook/sms', $opts);
        self::assertSame(429, $status, 'trzeci strzał ponad limitem');
        self::assertSame('rate_limited', $body['error']['code']);
    }
}
