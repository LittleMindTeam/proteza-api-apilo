<?php

declare(strict_types=1);

namespace ProtezaApi\Http\Middleware;

use ProtezaApi\Http\Ctx;
use ProtezaApi\Http\HttpError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Rate-limit (S1): klucz = REMOTE_ADDR (bez X-Forwarded-For —
 * samospoofowalny; za proxy sprawdzić topologię IP).
 *
 *  - `/health`        — bucket `health` (domyślnie 120 / 60 s),
 *  - `POST /session/2fa` — bucket `2fa` (10 / 600 s) obsługiwany w HANDLERZE
 *    po sprawdzeniu bramki (kontrakt: zamknięta bramka NIE zużywa próby),
 *  - wszystko inne    — bucket `global` (180 / 60 s).
 *
 * Odpowiedź przekroczenia: 429 `rate_limited`.
 */
final class RateLimitMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Ctx $ctx)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '0.0.0.0');

        if ('/session/2fa' === $path) {
            // globalny bucket też obowiązuje 2FA; bucket `2fa` — w handlerze.
            $this->consume('global', $ip, 'limits.global', [180, 60]);
            return $handler->handle($request);
        }

        if ('/health' === $path || str_starts_with($path, '/health')) {
            $this->consume('health', $ip, 'limits.health', [120, 60]);
            return $handler->handle($request);
        }

        $this->consume('global', $ip, 'limits.global', [180, 60]);
        return $handler->handle($request);
    }

    /** @param array{0:int,1:int} $default [limit, okno_s] */
    private function consume(string $bucket, string $ip, string $settingsKey, array $default): void
    {
        $conf = $this->ctx->settings->get($settingsKey, $default);
        $limit = (int) ($conf[0] ?? $default[0]);
        $window = (int) ($conf[1] ?? $default[1]);

        if (!$this->ctx->limiter->hit($bucket, $ip, $limit, $window)) {
            throw HttpError::of('rate_limited', 'Przekroczony limit żądań — spróbuj za chwilę.', 429);
        }
    }
}
