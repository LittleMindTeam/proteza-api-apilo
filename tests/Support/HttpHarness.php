<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Support;

use ProtezaApi\Gate\Keepalive;
use ProtezaApi\Gate\SessionGate;
use ProtezaApi\Gate\SessionStore;
use ProtezaApi\Http\App;
use ProtezaApi\Http\Ctx;
use ProtezaApi\Http\Limits\ArrayRateLimiter;
use ProtezaApi\Infra\Storage\ArrayStorage;
use ProtezaApi\Ports\Settings\ArraySettings;
use ProtezaApi\Queue\JobRepository;
use ProtezaApi\Queue\JobRunner;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Stół testowy serwisu HTTP: pełny Ctx na portach in-memory + aplikacja Slim
 * + wygodne odpytywanie ($h->get('/health', ['headers' => [...]])).
 */
final class HttpHarness
{
    public function __construct(
        public readonly \Slim\App $app,
        public readonly Ctx $ctx,
        public readonly FakeClock $clock,
        public readonly ArraySettings $settings,
        public readonly JobRepository $jobs,
        public readonly JobRunner $runner,
        public readonly SessionGate $gate,
        public readonly ArrayRateLimiter $limiter,
        public readonly SessionStore $store,
        public readonly Keepalive $keepalive,
        public readonly FakeMailer $mailer,
    ) {
    }

    /**
     * @param array{
     *   settings?: array<string,mixed>, now?: int,
     *   secret?: string, internalSecret?: string,
     *   twoFactor?: callable, probe?: callable, spawn?: callable,
     *   register?: callable(JobRunner): void
     * } $opts
     */
    public static function make(array $opts = []): self
    {
        $clock = new FakeClock($opts['now'] ?? 1_700_000_000);
        $settings = new ArraySettings($opts['settings'] ?? []);
        $storage = new ArrayStorage();
        $jobs = new JobRepository($storage, $clock);
        $runner = new JobRunner($jobs, $clock, $settings, new NullLogger(), $opts['spawn'] ?? null);
        if (isset($opts['register'])) {
            ($opts['register'])($runner);
        }
        $mailer = new FakeMailer();
        $gate = new SessionGate($settings, $clock, new NullLogger(), $mailer, 'admin@example.test');
        $keepalive = new Keepalive($settings, $clock);
        $store = new SessionStore($settings);
        $limiter = new ArrayRateLimiter($clock);

        $ctx = new Ctx(
            settings: $settings,
            clock: $clock,
            jobs: $jobs,
            runner: $runner,
            gate: $gate,
            keepalive: $keepalive,
            store: $store,
            limiter: $limiter,
            logger: new NullLogger(),
            secret: $opts['secret'] ?? 'apa_' . str_repeat('a', 40),
            internalSecret: $opts['internalSecret'] ?? 'api_' . str_repeat('b', 40),
            twoFactor: $opts['twoFactor'] ?? null,
            probe: $opts['probe'] ?? null,
            spawn: $opts['spawn'] ?? null,
        );

        return new self(
            App::create($ctx),
            $ctx,
            $clock,
            $settings,
            $jobs,
            $runner,
            $gate,
            $limiter,
            $store,
            $keepalive,
            $mailer,
        );
    }

    /**
     * @param array{headers?: array<string,string>, json?: array, body?: string,
     *               contentType?: string, ip?: string} $opts
     * @return array{0:int, 1:array|null, 2:\Psr\Http\Message\ResponseInterface}
     */
    public function request(string $method, string $uri, array $opts = []): array
    {
        $factory = new ServerRequestFactory();
        $streamFactory = new StreamFactory();
        $request = $factory->createServerRequest(
            $method,
            'https://proteza.local' . $uri,
            ['REMOTE_ADDR' => $opts['ip'] ?? '10.0.0.1']
        );
        foreach ($opts['headers'] ?? [] as $name => $value) {
            $request = $request->withHeader((string) $name, (string) $value);
        }
        if (isset($opts['json'])) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($streamFactory->createStream((string) json_encode($opts['json'])));
        } elseif (isset($opts['body'])) {
            $request = $request
                ->withHeader('Content-Type', (string) ($opts['contentType'] ?? 'application/json'))
                ->withBody($streamFactory->createStream((string) $opts['body']));
        }

        $response = $this->app->handle($request);
        $decoded = json_decode((string) $response->getBody(), true);

        return [$response->getStatusCode(), is_array($decoded) ? $decoded : null, $response];
    }

    public function authed(array $opts = []): array
    {
        $opts['headers'] = ['Authorization' => 'Bearer ' . $this->ctx->secret] + ($opts['headers'] ?? []);
        return $opts;
    }

    public function internal(array $opts = []): array
    {
        $opts['headers'] = ['Authorization' => 'Bearer ' . $this->ctx->internalSecret] + ($opts['headers'] ?? []);
        return $opts;
    }
}
