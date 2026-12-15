<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Infra;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use ProtezaApi\Infra\Http\LoopbackSpawner;
use Psr\Log\AbstractLogger;

/**
 * Spawner loopback — reguły zwrotu z review fazy 6 (🟠 fałszywy sukces):
 *
 *  - 2xx                  → true,
 *  - read-timeout         → true  (żądanie doszło),
 *  - nie-2xx              → false (zła konfiguracja base_url/sekretu),
 *  - connect/refused/DNS  → false (żądanie nie doszło).
 */
final class LoopbackSpawnerTest extends TestCase
{
    /** Prosty logger-pułapka na warningi. */
    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{level:string, message:string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
            }
        };
    }

    /** @param list<Response|\Throwable> $queue */
    private function spawner(array $queue, AbstractLogger $logger): LoopbackSpawner
    {
        $mock = new MockHandler($queue);
        $client = new GuzzleClient([
            'http_errors' => false,
            'handler' => HandlerStack::create($mock),
        ]);

        return new LoopbackSpawner(
            'http://web.internal',
            'api_' . str_repeat('b', 40),
            250,
            $logger,
            $client,
        );
    }

    public function testTwoHundredTwoIsSuccess(): void
    {
        $logger = $this->logger();
        $spawner = $this->spawner([new Response(202, [], '{"accepted":true}')], $logger);

        self::assertTrue($spawner->spawn('apa_1'));
        self::assertSame([], $logger->records, 'brak warningów na sukcesie');
    }

    public function testNon2xxIsFailureNotSuccess(): void
    {
        // Regresja: http_errors=false + brak sprawdzenia statusu liczył 401
        // jako udany spawn → cicha degradacja async do kolejki z opóźnieniem.
        $logger = $this->logger();
        $spawner = $this->spawner([new Response(401, [], '{"error":"invalid_token"}')], $logger);

        self::assertFalse($spawner->spawn('apa_1'), '401 = błąd konfiguracji, nie sukces');
        self::assertCount(1, $logger->records, 'warning z kodem HTTP');
        self::assertStringContainsString('nie-2xx', $logger->records[0]['message']);
    }

    public function testConnectRefusedIsFailure(): void
    {
        $logger = $this->logger();
        $spawner = $this->spawner([
            new ConnectException(
                'cURL error 7: Failed to connect to web.internal port 80 after 0 ms: Connection refused',
                new Request('POST', 'http://web.internal/internal/jobs/apa_1/run'),
            ),
        ], $logger);

        self::assertFalse($spawner->spawn('apa_1'), 'brak TCP = żądanie nie doszło');
        self::assertCount(1, $logger->records);
        self::assertStringContainsString('brak połączenia', $logger->records[0]['message']);
    }

    public function testConnectTimeoutIsFailure(): void
    {
        // Regresja: stary kod łapał „Connection timed out" (error 28) jako
        // sukces — przy martwym base_url każdy spawn byłby fałszywy.
        $logger = $this->logger();
        $spawner = $this->spawner([
            new ConnectException(
                'cURL error 28: Connection timed out after 5001 milliseconds with 0 bytes received',
                new Request('POST', 'http://web.internal/internal/jobs/apa_1/run'),
            ),
        ], $logger);

        self::assertFalse($spawner->spawn('apa_1'), 'connect-timeout = żądanie nie doszło');
        self::assertCount(1, $logger->records);
    }

    public function testReadTimeoutIsSuccess(): void
    {
        // Żądanie DOSZŁO (połączenie nawiązane), serwer kończy job w tle.
        $logger = $this->logger();
        $spawner = $this->spawner([
            new ConnectException(
                'cURL error 28: Operation timed out after 251 milliseconds with 0 bytes received',
                new Request('POST', 'http://web.internal/internal/jobs/apa_1/run'),
            ),
        ], $logger);

        self::assertTrue($spawner->spawn('apa_1'), 'read-timeout = sukces');
        self::assertSame([], $logger->records);
    }

    public function testInvokeIsCompatibleWithJobRunnerCallable(): void
    {
        $spawner = $this->spawner([new Response(202)], $this->logger());
        self::assertTrue(($spawner)('apa_1'));
    }
}
