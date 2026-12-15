<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Infra;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Bootstrap;

/**
 * Bootstrap: składanie serwisu z konfiguracji (bez HTTP-opakowania
 * tam, gdzie wystarczy Ctx; z Slim dla /health).
 */
final class BootstrapTest extends TestCase
{
    protected function setUp(): void
    {
        ini_set('error_log', '/dev/null'); // logger bootuje warningami do error_log
    }

    /** Konfiguracja w trybie ArrayStorage (brak storage.dsn). */
    private function config(array $over = []): array
    {
        return array_replace_recursive([
            'app' => ['env' => 'test', 'base_url' => ''],
            'auth' => [
                'secret' => 'apa_' . str_repeat('c', 48),
                'internal_secret' => 'api_' . str_repeat('d', 48),
            ],
            'storage' => ['dsn' => ''],
            'apilo' => ['api_endpoint' => 'https://api.apilo.example', 'access_token' => 'tok'],
            'sms' => ['driver' => 'webhook', 'webhook_secret' => 'wh'],
        ], $over);
    }

    public function testConfigMissingFileGivesActionableError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/proteza\.example\.php/');
        Bootstrap::config('/tmp/definitely-missing-proteza-config.php');
    }

    public function testConfigRejectsNonArray(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'proteza-cfg-');
        file_put_contents($file, '<?php return "nie tablica";');
        try {
            $this->expectException(\RuntimeException::class);
            Bootstrap::config($file);
        } finally {
            @unlink($file);
        }
    }

    public function testBootWiresAllSeams(): void
    {
        $ctx = Bootstrap::boot($this->config());

        self::assertSame('apa_' . str_repeat('c', 48), $ctx->secret);
        self::assertTrue(is_callable($ctx->twoFactor), 'seam 2FA podpięty');
        self::assertTrue(is_callable($ctx->probe), 'seam sondy podpięty');
        self::assertNotNull($ctx->rest, 'ApiloRest podpięty');
        self::assertCount(4, (array) $ctx->maps, 'cztery słowniki');
        self::assertArrayHasKey('statuses', (array) $ctx->maps);
        self::assertArrayHasKey('docTypes', (array) $ctx->maps);
        self::assertInstanceOf(\ProtezaApi\Infra\Sms\WebhookSmsSource::class, $ctx->sms);
        self::assertInstanceOf(
            \ProtezaApi\Infra\Storage\ArrayStorage::class,
            $this->storageOf($ctx),
            'bez dsn = ArrayStorage'
        );
    }

    private function storageOf(\ProtezaApi\Http\Ctx $ctx): \ProtezaApi\Ports\Storage\StorageInterface
    {
        $ref = new \ReflectionProperty(\ProtezaApi\Queue\JobRepository::class, 'storage');
        return $ref->getValue($ctx->jobs);
    }

    public function testBootWithPullDriverDisablesSmsBridge(): void
    {
        // sms.driver=pull NIE jest zaimplementowany (świadoma luka) —
        // bootstrap nie podpina źródła i loguje warning.
        $ctx = Bootstrap::boot($this->config(['sms' => ['driver' => 'pull']]));
        self::assertNull($ctx->sms, 'pull = brak źródła, webhook odpowiada 503');
    }

    public function testBootWithoutBaseUrlHasNoLoopbackSpawner(): void
    {
        $ctx = Bootstrap::boot($this->config());
        $ref = new \ReflectionProperty(\ProtezaApi\Queue\JobRunner::class, 'spawner');
        self::assertNull($ref->getValue($ctx->runner), 'bez base_url = dispatch inline');
    }

    public function testAppRejectsEmptySecretOnHttpEntry(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'proteza-cfg-');
        file_put_contents($file, '<?php return ' . var_export($this->config([
            'auth' => ['secret' => ''],
        ]), true) . ';');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('/auth\.secret/');
            Bootstrap::app($file);
        } finally {
            @unlink($file);
        }
    }

    public function testHealthEndpointThroughBootstrappedApp(): void
    {
        $ctx = Bootstrap::boot($this->config());
        $app = \ProtezaApi\Http\App::create($ctx);

        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())
            ->createServerRequest('GET', 'https://svc.local/health');
        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertTrue($body['success']);
        self::assertSame('test', $body['env'] ?? null);

        // /session/status bez tokenu = 401 (auth działa w pełnym stosie).
        $req2 = (new \Slim\Psr7\Factory\ServerRequestFactory())
            ->createServerRequest('GET', 'https://svc.local/session/status');
        self::assertSame(401, $app->handle($req2)->getStatusCode());
    }
}
