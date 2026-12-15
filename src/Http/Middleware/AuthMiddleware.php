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
 * Auth endpointów: `Authorization: Bearer <secret>` (API §1).
 *
 *  - `/health`      — publiczna, bez auth;
 *  - `/internal/*`  — OSOBNY sekret wewnętrzny; main Bearer ich NIE otwiera
 *                     (klient zewnętrzny nie ruszy runnera jobów);
 *  - pozostałe       — główny sekret.
 *
 * Porównanie przez `hash_equals`; brak skonfigurowanego sekretu = 401
 * `invalid_token` (nie ujawniamy stanu konfiguracji).
 *
 * Po udanym main-secie: on-request sweep (API §4.3) — queued > 3 s
 * odbierane przy żądaniu z prawidłowym Bearerem (sieć bezpieczeństwa,
 * gdy spawner nie wystartował). Wyciszalne `queue.sweep_on_request=false`.
 */
final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Ctx $ctx)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        if ('/health' === $path || str_starts_with($path, '/health')) {
            return $handler->handle($request);
        }

        // Webhook SMS — sekret dostawcy (X-Webhook-Secret) sprawdza sam
        // handler: dostawca nie zna naszego Bearer-a i nie musi go znać.
        // Tylko POST: GET idzie zwykłą ścieżką (401/405 bez obchodzenia
        // auth — żaden oracle istnienia trasy dla anonima).
        if ('/webhook/sms' === $path && 'POST' === $request->getMethod()) {
            return $handler->handle($request->withAttribute('auth_scope', 'webhook'));
        }

        $isInternal = str_starts_with($path, '/internal');
        $expected = $isInternal ? $this->ctx->internalSecret : $this->ctx->secret;
        $label = $isInternal ? 'internal' : 'main';

        $header = (string) $request->getHeaderLine('Authorization');
        if ('' === $header) {
            throw HttpError::of('missing_token', 'Wymagany nagłówek Authorization: Bearer <secret>.', 401);
        }
        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            throw HttpError::of('invalid_token_format', 'Token musi być przesłany jako Authorization: Bearer <secret>.', 401);
        }
        // Brak skonfigurowanego sekretu albo zły token → ten sam kod (L2).
        if ('' === $expected || !hash_equals($expected, (string) $m[1])) {
            $this->ctx->logger->warning('auth: odrzucony token', ['route' => $path, 'scope' => $label]);
            throw HttpError::of('invalid_token', 'Nieprawidłowy token dostępu.', 401);
        }

        $request = $request->withAttribute('auth_scope', $label);

        // On-request sweep — tylko dla głównego sekretu (nie /internal).
        if (!$isInternal && (bool) $this->ctx->settings->get('queue.sweep_on_request', true)) {
            try {
                $this->ctx->runner->sweep(1, 1);
            } catch (\Throwable $e) {
                $this->ctx->logger->error('sweep on-request nieudany', ['exception' => get_class($e) . ': ' . $e->getMessage()]);
            }
        }

        return $handler->handle($request);
    }
}
