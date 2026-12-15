<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Http;

/**
 * Odpowiedź HTTP w wersji, której potrzebuje kod domenowy:
 * status, nagłówek, surowe ciało i JSON. Bez PSR-7 w warstwie logiki —
 * implementacja klienta (Guzzle) konwertuje na ten obiekt.
 */
final class Response
{
    public function __construct(
        private readonly int $statusCode,
        private readonly array $headers,
        private readonly string $body,
    ) {
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    /** Wartość nagłówka (pierwsza, niezależnie od wielkości liter). */
    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                if (is_array($value)) {
                    return isset($value[0]) ? (string) $value[0] : null;
                }
                return (string) $value;
            }
        }
        return null;
    }

    public function body(): string
    {
        return $this->body;
    }

    /** Zdekodowany JSON albo null, gdy ciała nie jest JSON-em. */
    public function json(): ?array
    {
        if ($this->body === '') {
            return null;
        }
        $decoded = json_decode($this->body, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function isSuccess(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }
}
