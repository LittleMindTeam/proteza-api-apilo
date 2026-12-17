<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Odczyty dokumentów zamówienia — port helperów `OrderDocumentAgent`:
 * lista, proforma (PDF base64), generyczny PDF dowolnego dokumentu
 * i stan serii w kontekście zamówienia (A4b).
 *
 * Odczyt BEZ kolejki i bez flag (niczego nie zmieniamy w Apilo):
 *   1. `GET /rest/api/orders/documents/map/` → typ po `key`
 *      (na żywo `E_PRO_FORMA` = 10; NIE hardkodujemy),
 *   2. `GET /rest/api/orders/{id}/documents/?limit=512` → lista,
 *   3. `GET /rest/api/orders/{id}/media/{doc}/` → binarka (%PDF-).
 *
 * Wystawianie dokumentów (`POST …/documents/`) to osobna operacja
 * kolejkowana — tu jest wyłącznie odczyt.
 */
final class DocumentReads
{
    /** `key` proformy w mapie dokumentów Apilo (id odczytywane z mapy). */
    public const PROFORMA_KEY = 'E_PRO_FORMA';

    /** `key` paragonu (brama płatności + druk fiskalny). */
    public const TYPE_RECEIPT = 'E_RECEIPT';

    /** `key` faktury sprzedaży (brama płatności). */
    public const TYPE_INVOICE = 'E_INVOICE';

    public function __construct(
        private readonly ApiloRest $rest,
        private readonly SeriesOp $series,
        private readonly ?MapCache $docTypes = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /* ================================================================== *
     * Lista dokumentów (proxy odczytowe)
     * ================================================================== */

    /**
     * Dokumenty zamówienia z Apilo.
     *
     * @return array{success:bool, documents:list<array>, totalCount:int,
     *               code:string, http:int, message:string}
     */
    public function listDocuments(string $orderId): array
    {
        $res = $this->rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/documents/?limit=512');
        if (!$res['success']) {
            $msg = $this->failureMessage($res);
            return [
                'success'    => false,
                'documents'  => [],
                'totalCount' => 0,
                'code'       => $this->failureCode((int) $res['code'], $msg),
                'http'       => $this->failureHttp((int) $res['code'], $msg),
                'message'    => $msg,
            ];
        }
        $docs = is_array($res['data']['documents'] ?? null) ? $res['data']['documents'] : [];
        return [
            'success'    => true,
            'documents'  => array_values($docs),
            'totalCount' => (int) ($res['data']['totalCount'] ?? count($docs)),
            'code'       => 'ok',
            'http'       => (int) $res['code'],
            'message'    => '',
        ];
    }

    /**
     * Stan serii w kontekście zamówienia (A4b): paymentStatus bramki +
     * istniejący dokument + predykcja w jednym odczycie.
     *
     * Każdy etap nieudany = `success:false` z kodem (`order_fetch_failed` /
     * `order_fetch_unauthorized` / `apilo_rest_unavailable` /
     * `order_not_found` / `series_fetch_*`), bez kolejki.
     *
     * @param string $series 'PA' | 'FA'.
     * @param bool   $refresh true = pomiń cache serii.
     * @return array{success:bool, code?:string, message?:string,
     *               retryable?:bool, order?:array, existing?:?array,
     *               existingKnown?:bool, series?:array}
     */
    public function seriesForOrder(string $orderId, string $series = 'PA', bool $refresh = false): array
    {
        // 1. Zamówienie — brama płatności + ref.
        $res = $this->rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/');
        if (!$res['success'] || !is_array($res['data'])) {
            $code = (int) $res['code'];
            $msg = (string) $res['message'];
            $codeStr = (404 === $code)
                ? 'order_not_found'
                : ((0 === $code || in_array($code, [500, 502, 503, 504], true))
                    ? ((false !== strpos($msg, 'apilo_rest_unavailable')
                        || false !== strpos($msg, 'apilo_rest_not_connected')
                        || false !== strpos($msg, 'Brak połączenia'))
                        ? 'apilo_rest_unavailable'
                        : 'order_fetch_failed')
                    : 'order_fetch_unauthorized');
            return [
                'success'   => false,
                'code'      => $codeStr,
                'message'   => 'Nie udało się odczytać zamówienia z Apilo: ' . ('' !== $msg ? $msg : 'HTTP ' . $code),
                'retryable' => in_array($codeStr, ['apilo_rest_unavailable', 'order_fetch_failed'], true),
            ];
        }
        $order = $res['data'];
        $paymentStatus = (int) ($order['paymentStatus'] ?? -1);

        $orderBlock = [
            'apiloOrderId'  => (string) ($order['apiloOrderId'] ?? $orderId),
            'number'        => (string) ($order['number'] ?? ''),
            'paymentStatus' => $paymentStatus,
            'paid'          => (2 === $paymentStatus),
        ];

        // 2. Seria — predykcja (W1: `ok:false` zawsze jako błąd).
        $p = $this->series->predict($series, $refresh);
        if (empty($p['ok'])) {
            $code = (string) ($p['code'] ?: 'series_fetch_failed');
            return [
                'success'   => false,
                'code'      => $code,
                'message'   => (string) $p['message'],
                'retryable' => in_array($code, ['apilo_rest_unavailable', 'series_fetch_failed'], true),
                'order'     => $orderBlock,
            ];
        }

        // 3. Istniejący dokument wybranego typu (mapa typów; bez mapy
        //    pomijamy etap — nie blokuje to serii; `existingKnown:false`
        //    mówi FE, że `existing: null` to „nie wiem", nie „brak").
        $existing = null;
        $existingKnown = false;
        $docType = $this->keyToDocType('PA' === $series ? self::TYPE_RECEIPT : self::TYPE_INVOICE);
        if (null !== $docType) {
            $found = $this->findExistingDocument($orderId, $docType);
            $existingKnown = !empty($found['ok']);
            if (is_array($found['document'] ?? null)) {
                $doc = $found['document'];
                $existing = [
                    'number'     => trim((string) ($doc['number'] ?? '')),
                    'idExternal' => trim((string) ($doc['idExternal'] ?? '')),
                    'exists'     => true,
                ];
            }
        }

        return [
            'success'       => true,
            'order'         => $orderBlock,
            'existing'      => $existing,
            'existingKnown' => $existingKnown,
            'series'        => [
                'ok'              => true,
                'series'          => (string) $p['series'],
                'lastNumber'      => (string) $p['lastNumber'],
                'predictedNumber' => (string) $p['predictedNumber'],
                'totalCount'      => (int) $p['totalCount'],
                'cachedAt'        => (int) $p['cachedAt'],
                'fresh'           => (bool) $p['fresh'],
                'cacheSeconds'    => SeriesOp::CACHE_TTL,
            ],
        ];
    }

    /* ================================================================== *
     * Proforma: mapa → lista → PDF
     * ================================================================== */

    /**
     * Pobiera proformę zamówienia (PDF jako base64).
     *
     * @return array{success:bool, code?:string, http?:int, message?:string,
     *               document?:array, pdfBase64?:string, size?:int}
     */
    public function fetchProforma(string $orderId): array
    {
        if ('' === $orderId) {
            return [
                'success' => false,
                'code'    => 'invalid_order_id',
                'http'    => 422,
                'message' => 'Podaj identyfikator zamówienia Apilo.',
            ];
        }

        // 1. Typ proformy z mapy (na żywo 10) — nie hardkodujemy.
        $typeId = $this->keyToDocType(self::PROFORMA_KEY);
        if (null === $typeId) {
            return [
                'success' => false,
                'code'    => 'doc_map_unavailable',
                'http'    => 503,
                'message' => 'Nie udało się odczytać mapy typów dokumentów z Apilo.',
            ];
        }

        // 2. Lista dokumentów — filtrujemy po typie u nas (nie zależymy od
        //    semantyki query `?type=`; kompatybilne z typem-int w odpowiedzi).
        $list = $this->listDocuments($orderId);
        if (!$list['success']) {
            return [
                'success' => false,
                'code'    => (string) $list['code'],
                'http'    => (int) ($list['http'] ?? 502),
                'message' => (string) $list['message'],
            ];
        }

        $match = [];
        foreach ($list['documents'] as $doc) {
            if (!is_array($doc)) {
                continue;
            }
            $docType = $doc['type'] ?? null;
            $docType = is_array($docType) ? ($docType['id'] ?? 0) : (int) $docType;
            if ($docType === $typeId) {
                $match[] = $doc;
            }
        }
        if ([] === $match) {
            return [
                'success' => false,
                'code'    => 'proforma_not_found',
                'http'    => 404,
                'message' => 'Zamówienie nie ma jeszcze proformy (Apilo wystawia ją automatycznie — spróbuj ponownie później).',
            ];
        }

        // Najnowsza, gdy proform jest kilka.
        usort($match, static fn (array $a, array $b): int =>
            strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
        $doc = $match[0];
        $docId = (int) ($doc['id'] ?? 0);
        if ($docId < 1) {
            return [
                'success' => false,
                'code'    => 'proforma_invalid',
                'http'    => 502,
                'message' => 'Apilo zwróciło proformę bez identyfikatora dokumentu.',
            ];
        }

        // 3. PDF z /media/{doc}/.
        $media = $this->rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/media/' . $docId . '/', null, true);
        if (!$media['success']) {
            $msg = $this->failureMessage($media);
            return [
                'success' => false,
                'code'    => $this->failureCode((int) $media['code'], $msg),
                'http'    => $this->failureHttp((int) $media['code'], $msg),
                'message' => 'Nie udało się pobrać PDF-a proformy: ' . $msg,
            ];
        }
        if (0 !== strpos($media['raw'], '%PDF')) {
            return [
                'success' => false,
                'code'    => 'proforma_pdf_invalid',
                'http'    => 502,
                'message' => 'Apilo nie zwróciło pliku PDF (odpowiedź nie jest dokumentem %PDF).',
            ];
        }

        $this->logger->info('proforma: pobrano PDF', [
            'order' => $orderId, 'docId' => $docId, 'bytes' => strlen($media['raw']),
        ]);

        return [
            'success'   => true,
            'document'  => $doc,
            'pdfBase64' => base64_encode($media['raw']),
            'size'      => strlen($media['raw']),
        ];
    }

    /* ================================================================== *
     * Generyczny PDF dowolnego dokumentu (faza D)
     * ================================================================== */

    /**
     * PDF dokumentu zamówienia (`{document}` = id z listy dokumentów).
     *
     * @return array{success:bool, code?:string, http?:int, message?:string,
     *               pdfBase64?:string, size?:int}
     */
    public function fetchMedia(string $orderId, int $docId): array
    {
        if ('' === $orderId || $docId < 1) {
            return [
                'success' => false,
                'code'    => 'invalid_document_id',
                'http'    => 422,
                'message' => 'Podaj id zamówienia i id dokumentu z listy GET /orders/{id}/documents.',
            ];
        }

        $media = $this->rest->request('GET', '/rest/api/orders/' . rawurlencode($orderId) . '/media/' . $docId . '/', null, true);
        if (!$media['success']) {
            $msg = $this->failureMessage($media);
            return [
                'success' => false,
                'code'    => $this->failureCode((int) $media['code'], $msg),
                'http'    => $this->failureHttp((int) $media['code'], $msg),
                'message' => 'Nie udało się pobrać dokumentu ' . $docId . ': ' . $msg,
            ];
        }
        if (0 !== strpos($media['raw'], '%PDF')) {
            return [
                'success' => false,
                'code'    => 'document_pdf_invalid',
                'http'    => 502,
                'message' => 'Apilo nie zwróciło pliku PDF (odpowiedź nie jest dokumentem %PDF).',
            ];
        }

        $this->logger->info('document: pobrano PDF', [
            'order' => $orderId, 'docId' => $docId, 'bytes' => strlen($media['raw']),
        ]);

        return [
            'success'   => true,
            'pdfBase64' => base64_encode($media['raw']),
            'size'      => strlen($media['raw']),
        ];
    }

    /* ================================================================== *
     * Pomocnicze
     * ================================================================== */

    /**
     * Id typu dokumentu z (cache'owanego) katalogu po `key`
     * ('E_RECEIPT' → 21) — null, gdy katalog niedostępny lub brak keya.
     */
    private function keyToDocType(string $key): ?int
    {
        if (!$this->docTypes instanceof MapCache) {
            return null;
        }
        $cat = $this->docTypes->get();
        if (empty($cat['ok'])) {
            return null;
        }
        foreach ($cat['items'] as $row) {
            if (is_array($row) && (string) ($row['key'] ?? '') === $key) {
                return (int) ($row['id'] ?? 0) ?: null;
            }
        }
        return null;
    }

    /**
     * Pre-check: pierwszy dokument wybranego typu na zamówieniu.
     *
     * @return array{ok:bool, document:?array}
     */
    private function findExistingDocument(string $orderId, int $docType): array
    {
        $list = $this->listDocuments($orderId);
        if (!$list['success']) {
            // Transport/awaria = nie wiemy, czy dokument już nie istnieje.
            return ['ok' => false, 'document' => null];
        }
        foreach ($list['documents'] as $doc) {
            if (!is_array($doc)) {
                continue;
            }
            $dt = $doc['type'] ?? null;
            $dt = is_array($dt) ? (int) ($dt['id'] ?? 0) : (int) $dt;
            if ($dt === $docType) {
                return ['ok' => true, 'document' => $doc];
            }
        }
        return ['ok' => true, 'document' => null];
    }

    /** Stabilna przyczyna błędu transportu (S2: surowce tylko do logu). */
    private function failureMessage(array $res): string
    {
        $msg = (string) $res['message'];
        if (0 === (int) $res['code']) {
            return 'Brak połączenia z Apilo: ' . ('' !== $msg ? $msg : 'nieznany błąd');
        }
        // S2: data_text upstream (surowy JSON Apilo) tylko do logu.
        if ('' !== (string) ($res['data_text'] ?? '')) {
            $this->logger->error('document: odpowiedź błędna upstreama', [
                'http' => (int) $res['code'],
                'data_text' => mb_substr((string) $res['data_text'], 0, 300),
            ]);
        }
        return 'Apilo zwróciło HTTP ' . (int) $res['code'] . '.';
    }

    private function failureCode(int $code, string $message): string
    {
        if (false !== strpos($message, 'apilo_rest_unavailable')
            || false !== strpos($message, 'Brak połączenia')
            || false !== strpos($message, 'apilo_rest_not_connected')
        ) {
            return 'apilo_rest_unavailable';
        }
        if (404 === $code) {
            return 'order_not_found';
        }
        if (in_array($code, [401, 403], true)) {
            return 'order_fetch_unauthorized';
        }
        return 'order_fetch_failed';
    }

    private function failureHttp(int $code, string $message): int
    {
        $failCode = $this->failureCode($code, $message);
        if ('apilo_rest_unavailable' === $failCode) {
            return 503;
        }
        if ('order_not_found' === $failCode) {
            return 404;
        }
        if ('order_fetch_unauthorized' === $failCode) {
            return 401;
        }
        return 502;
    }
}
