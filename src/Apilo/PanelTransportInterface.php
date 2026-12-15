<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

/**
 * Transport panelu Apilo z sesją cookie (jar) — szew między logiką
 * panelu a cURL.
 *
 * Jar ma cykl życia dopasowany do sesji roboczej klienta:
 *
 *   beginJar($persisted)  → wczytanie zapisanej sesji (SessionStore)
 *   request(...)          → dowolna liczba żądań w obrębie jednego jara
 *   reloadJar($fresh)     → podmiana jara zawartością ze sklepu (wyścig 2FA:
 *                           drugi handshake zweryfikował sesję)
 *   endJar()              → zrzut zawartości + sprzątanie (wynik ZAWSZE
 *                           trafia do sklepu — także po błędzie)
 *
 * Zwracany kształt request() jest tożsamy ze starym klientem wtyczki:
 *   {code:int, body:string, redirect:string, budget?:int}
 * `budget: 1` = żądanie nie wystartowało, bo wyczerpano budżet inline (R4).
 */
interface PanelTransportInterface
{
    /** @return bool false = nie udało się przygotować jara (cookie_temp_failed). */
    public function beginJar(string $persistedJar): bool;

    /**
     * @param array<string, string|list<string>>|null $postFields
     * @param list<string>                            $extraHeaders
     * @return array{code:int, body:string, redirect:string, budget?:int}
     */
    public function request(string $method, string $url, ?array $postFields = null, array $extraHeaders = []): array;

    /** Podmienia roboczy jar zawartością ze sklepu (bez zrzutu). */
    public function reloadJar(string $jar): void;

    /** Zrzut zawartości jara + zamknięcie. Pusty string = brak jara. */
    public function endJar(): string;
}
