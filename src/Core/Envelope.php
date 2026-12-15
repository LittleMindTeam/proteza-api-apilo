<?php

declare(strict_types=1);

namespace ProtezaApi\Core;

/**
 * Kontrakt odpowiedzi HTTP — jedyny kształt, jaki widzi klient.
 *
 * Sukces (HTTP 200/202):
 *   { "success": true, ...dane }
 *
 * Błąd (HTTP < 400):
 *   { "success": false, "error": { "code": "...", "message": "...", "status": 422 } }
 *
 * `error.code` jest CZĘŚCIĄ KONTRAKTU — klient czyta kod, nie komunikat
 * (komunikaty mogą się zmieniać). Kodujemy tu dokładnie ten kształt, który
 * wtyczka wp przez rozwój weryfikowała kontraktami testowymi.
 */
final class Envelope
{
    /** Sukces: HTTP 200 (lub 202 przy kolejkowaniu) + success:true. */
    public static function success(array $data = []): array
    {
        return array_merge(['success' => true], $data);
    }

    /** Sukces kolejkowy: HTTP 202 + success:true + jobId. */
    public static function accepted(string $jobId, array $extra = []): array
    {
        return array_merge(['success' => true, 'jobId' => $jobId], $extra);
    }

    /**
     * Błąd: HTTP <status> + success:false + error.{code,message,status}.
     *
     * @param array $extra Pola dodatkowe w error (kontrakt: np.
     *                     nextAttemptAt przy kodach login_* / 429).
     */
    public static function error(string $code, string $message, int $status, array $extra = []): array
    {
        return [
            'success' => false,
            'error'   => array_merge(
                [
                    'code'    => $code,
                    'message' => $message,
                    'status'  => $status,
                ],
                $extra
            ),
        ];
    }
}
