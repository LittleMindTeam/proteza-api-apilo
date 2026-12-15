<?php

declare(strict_types=1);

namespace ProtezaApi\Http;

/**
 * Błąd kontraktowy trasy — rzucany w handlerze, łapany przez ErrorMiddleware
 * i zamieniany na envelop `{success:false, error:{code,message,status,...}}`.
 *
 * `errorCode` jest CZĘŚCIĄ kontraktu (klient czyta kod, nie komunikat).
 */
final class HttpError extends \RuntimeException
{
    /** @param array $extra np. ['nextAttemptAt' => 1700000600] */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $extra = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function of(string $code, string $message, int $status, array $extra = []): self
    {
        return new self($code, $message, $status, $extra);
    }
}
