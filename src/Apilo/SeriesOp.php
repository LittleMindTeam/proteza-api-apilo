<?php

declare(strict_types=1);

namespace ProtezaApi\Apilo;

use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Settings\SettingsInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Predykcja i ciągłość serii numeracji dokumentów — port `SeriesAgent`.
 *
 * Odczyt stanu serii PA/FA prosto z Apilo (logika wczytana z wtyczki):
 *   - `GET /rest/api/finance/documents/?type=5` — paragony (PA),
 *   - `GET /rest/api/finance/documents/?type=1` — faktury (FA),
 *   - paginacja `offset`/`limit` + `totalCount` (Apilo nie ma endpointu
 *     „następny numer" — skanujemy okno ogona i bierzemy najwyższą
 *     sekwencję w bieżącym miesiącu/roku, suffix `B`).
 *
 * Apilo nadaje numer atomowo przy POST (`number: null`) — przewidywany
 * numer służy do ostrzeżenia o rozjeździe ciągłości (`validateContinuity`),
 * nigdy nie jest wysyłany do upstreama.
 *
 * Cache: `cache.series.{PA|FA}` w SettingsInterface, TTL 90 s liczony
 * zegarem (`?refresh=1` go pomija). Błąd pobrania i częściowy skan NIE są
 * cache'owane — kolejne żądanie może strzelić ponownie (koszt jednego
 * GET-a; utrwalenie niepełnego okna zepsułoby predykcję na 90 s).
 *
 * Decyzja W1 (portowana 1:1): przy błędzie NIE fabrykujemy
 * `predictedNumber` — wołający (seriesForOrder / route) raportuje jawny
 * kod `series_*` zamiast zmyślonego „pierwszego numeru miesiąca".
 */
final class SeriesOp
{
    /** Typ finansowy Apilo: paragon (PA). */
    public const FINANCE_TYPE_RECEIPT = 5;

    /** Typ finansowy Apilo: faktura (FA). */
    public const FINANCE_TYPE_INVOICE = 1;

    /** Suffix numeru sklepu (station store). */
    public const STORE_SUFFIX = 'B';

    /** Ile ostatnich dokumentów skanujemy (okno ogona). */
    public const TAIL_WINDOW = 256;

    /** Rozmiar chunka paginacji. */
    public const FETCH_CHUNK = 128;

    /** TTL cache'u stanu serii (wzorzec `series_sync_ttl`). */
    public const CACHE_TTL = 90;

    public function __construct(
        private readonly ApiloRest $rest,
        private readonly SettingsInterface $settings,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Normalizacja wejścia na serię: 'PA'|'pa'|'receipt'|'paragon'|5 → 'PA',
     * 'FA'|'invoice'|'faktura'|1 → 'FA'.
     *
     * @return string|null null = nierozpoznane.
     */
    public static function normalizeSeries(mixed $input): ?string
    {
        if (is_int($input) || (is_string($input) && preg_match('/^\d+$/', $input))) {
            $map = [
                (string) self::FINANCE_TYPE_RECEIPT => 'PA',
                (string) self::FINANCE_TYPE_INVOICE => 'FA',
            ];
            return $map[(string) $input] ?? null;
        }
        if (!is_string($input)) {
            return null;
        }
        $map = [
            'pa'      => 'PA',
            'receipt' => 'PA',
            'paragon' => 'PA',
            'fa'      => 'FA',
            'invoice' => 'FA',
            'faktura' => 'FA',
            'vat'     => 'FA',
        ];
        return $map[strtolower(trim($input))] ?? null;
    }

    /**
     * Stan serii z Apilo: ostatni numer + przewidywany następny.
     *
     * @param string $series  'PA' | 'FA' (i aliases po normalizeSeries).
     * @param bool   $refresh true = pomiń cache.
     * @return array{ok:bool, series:string, lastNumber:string,
     *               predictedNumber:string, totalCount:int, http:int,
     *               cachedAt:int, fresh:bool, code:string, message:string}
     */
    public function predict(string $series, bool $refresh = false): array
    {
        $series = strtoupper(trim($series));
        $out = [
            'ok'              => false,
            'series'          => $series,
            'lastNumber'      => '',
            'predictedNumber' => '',
            'totalCount'      => 0,
            'http'            => 0,
            'cachedAt'        => 0,
            'fresh'           => false,
            'code'            => '',
            'message'         => '',
        ];

        $cacheKey = 'cache.series.' . $series;
        if (!$refresh) {
            $now = $this->clock->now();
            $cached = $this->settings->get($cacheKey, null);
            if (is_array($cached) && isset($cached['at'])
                && ($now - (int) $cached['at']) < self::CACHE_TTL
            ) {
                return array_merge($out, [
                    'ok'              => true,
                    'lastNumber'      => (string) ($cached['lastNumber'] ?? ''),
                    'predictedNumber' => (string) ($cached['predictedNumber'] ?? ''),
                    'totalCount'      => (int) ($cached['totalCount'] ?? 0),
                    'http'            => (int) ($cached['http'] ?? 200),
                    'cachedAt'        => (int) $cached['at'],
                    'fresh'           => false,
                ]);
            }
        }

        $financeType = ('FA' === $series) ? self::FINANCE_TYPE_INVOICE : self::FINANCE_TYPE_RECEIPT;
        $month = (int) gmdate('n');
        $year = (int) gmdate('Y');

        // 1. Probe: totalCount (+ zarazem dostępność upstreama).
        $probe = $this->rest->request(
            'GET',
            sprintf('/rest/api/finance/documents/?type=%d&offset=0&limit=1', $financeType)
        );
        if (!$probe['success'] || !is_array($probe['data'])) {
            $out['http'] = (int) $probe['code'];
            $out['code'] = $this->failureCode($probe);
            $out['message'] = 'Nie udało się odczytać serii ' . $series . ' z Apilo: ' . (string) $probe['message'];
            return $out;
        }

        $total = (int) ($probe['data']['totalCount'] ?? 0);
        if ($total <= 0) {
            $out['ok'] = true;
            $out['http'] = (int) $probe['code'];
            $out['predictedNumber'] = self::buildFirstNumber($series, $month, $year);
            return $this->remember($out, $cacheKey, $series);
        }

        // 2. Skan okna ogona chunkami — najwyższa sekwencja w bieżącym
        //    miesiącu/roku z naszym suffixem.
        $tail = min(self::TAIL_WINDOW, $total);
        $start = max(0, $total - $tail);
        $bestSeq = 0;
        $bestNum = '';
        $seriesSeqLen = 0;
        $http = 200;
        $sawError = false;

        for ($offset = $start; $offset < $total; $offset += self::FETCH_CHUNK) {
            $limit = min(self::FETCH_CHUNK, $total - $offset);
            $resp = $this->rest->request(
                'GET',
                sprintf(
                    '/rest/api/finance/documents/?type=%d&offset=%d&limit=%d',
                    $financeType,
                    $offset,
                    $limit
                )
            );
            if (!$resp['success'] || !is_array($resp['data'])) {
                $http = (int) $resp['code'];
                $sawError = true;
                continue;
            }
            $docs = is_array($resp['data']['documents'] ?? null) ? $resp['data']['documents'] : [];
            foreach ($docs as $doc) {
                if (!is_array($doc)) {
                    continue;
                }
                $raw = trim((string) ($doc['documentNumber'] ?? ''));
                $num = self::normalizeNumber($raw);
                if ('' === $num) {
                    continue;
                }
                $parts = self::parseNumber($num);
                if (null === $parts) {
                    continue;
                }
                if ($parts['series'] !== $series || $parts['suffix'] !== self::STORE_SUFFIX) {
                    continue;
                }
                // Szerokość licznika w oryginale upstreama (niezależnie od
                // miesiąca): Apilo zeruje licznik do stałej szerokości serii
                // ('FA/070/…', 'FM/0380/…') — przy pierwszym numerze
                // miesiąca zgadujemy szerokość po tym, co widać w oknie.
                if (preg_match('/^[A-Z]+\/(\d+)\//i', $raw, $wm) && strlen($wm[1]) > $seriesSeqLen) {
                    $seriesSeqLen = strlen($wm[1]);
                }
                if ($parts['month'] !== $month || $parts['year'] !== $year) {
                    continue;
                }
                if ($parts['sequence'] > $bestSeq) {
                    $bestSeq = $parts['sequence'];
                    // ORYGINAŁ z upstreama (Apilo zera miesiąc do 3 cyfr:
                    // 'PA/42/012/2026/B') — lastNumber i predykcja mają
                    // być w formacie, w jakim Apilo realnie nada numer.
                    $bestNum = $raw;
                }
            }
        }

        $predicted = ('' !== $bestNum)
            ? self::predictNextNumber($bestNum)
            : self::buildFirstNumber($series, $month, $year, $seriesSeqLen);

        // Sukces nawet przy częściowym skanie (`$sawError`) — mamy
        // najlepsze, co upstream dał; `http` raportuje ostatni błąd.
        $out['ok'] = true;
        $out['lastNumber'] = $bestNum;
        $out['predictedNumber'] = $predicted;
        $out['totalCount'] = $total;
        $out['http'] = $sawError ? $http : 200;
        $out['fresh'] = true;

        // Częściowy skan (`$sawError`): wynik bywa niepełny (prawy brzeg
        // okna mógł odpaść) — cache'ujemy tylko pełne odczyty, żeby
        // błędy transportu nie utrwaliły się na 90 s.
        if ($sawError) {
            $this->logger->warning('series: częściowy skan okna', [
                'series' => $series, 'http' => $http, 'last' => $bestNum,
            ]);
            return $out;
        }

        return $this->remember($out, $cacheKey, $series);
    }

    /**
     * Ciągłość numeracji: przewidywany vs faktyczny numer.
     *
     * @return array{ok:bool, warning?:string}
     */
    public static function validateContinuity(string $expected, string $actual): array
    {
        $expected = self::normalizeNumber($expected);
        $actual = self::normalizeNumber($actual);
        if ('' === $expected || '' === $actual) {
            return ['ok' => true];
        }
        $exp = self::parseNumber($expected);
        $act = self::parseNumber($actual);
        if (null === $exp || null === $act) {
            return ['ok' => true];
        }
        if ($exp['sequence'] === $act['sequence']) {
            return ['ok' => true];
        }
        return [
            'ok'      => false,
            'warning' => sprintf('Rozjazd numeracji: oczekiwano %s, otrzymano %s.', $expected, $actual),
        ];
    }

    /** Zapis dobrze odczytanego stanu serii (TTL 90 s). */
    private function remember(array $out, string $cacheKey, string $series): array
    {
        $at = $this->clock->now();
        $this->settings->set($cacheKey, [
            'lastNumber'      => $out['lastNumber'],
            'predictedNumber' => $out['predictedNumber'],
            'totalCount'      => $out['totalCount'],
            'http'            => $out['http'],
            'at'              => $at,
        ]);
        $out['cachedAt'] = $at;
        $out['fresh'] = true;
        $this->logger->info('series: stan serii odświeżony', [
            'series'   => $series,
            'last'     => $out['lastNumber'],
            'predicted' => $out['predictedNumber'],
        ]);
        return $out;
    }

    private function failureCode(array $res): string
    {
        $msg = (string) $res['message'];
        if (false !== strpos($msg, 'apilo_rest_unavailable')
            || false !== strpos($msg, 'apilo_rest_not_connected')
            || false !== strpos($msg, 'Brak połączenia')
        ) {
            return 'apilo_rest_unavailable';
        }
        $code = (int) $res['code'];
        if (in_array($code, [401, 403], true)) {
            return 'series_fetch_unauthorized';
        }
        return 'series_fetch_failed';
    }

    /**
     * Pierwszy numer miesiąca w formacie upstreama — `$seqWidth` z okna
     * skanu ('FA/001', nie 'FA/1'); bez wiedzy o szerokości (1 = domyślna)
     * wychodzi jak w oryginalnym wzorcu.
     */
    private static function buildFirstNumber(string $series, int $month, int $year, int $seqWidth = 1): string
    {
        $w = max(1, $seqWidth);
        return sprintf(
            '%s/%0' . $w . 'd/%03d/%d/%s',
            strtoupper($series),
            1,
            $month,
            $year,
            self::STORE_SUFFIX
        );
    }

    private static function predictNextNumber(string $lastNumber): string
    {
        // Szerokość licznika z ORYGINAŁU upstreama — normalizacja obcina
        // zera ('FA/070' → 70), a Apilo zeruje licznik do stałej szerokości
        // serii: bez tego predykcja wyszłaby 'FA/71' zamiast 'FA/071'.
        $width = 0;
        if (preg_match('/^[A-Z]+\/(\d+)\//i', trim($lastNumber), $m)) {
            $width = strlen($m[1]);
        }
        $parts = self::parseNumber(self::normalizeNumber($lastNumber));
        if (null === $parts) {
            return '';
        }
        $next = $parts['sequence'] + 1;
        $width = max($width, strlen((string) $next));
        return sprintf(
            '%s/%0' . $width . 'd/%03d/%d/%s',
            $parts['series'],
            $next,
            $parts['month'],
            $parts['year'],
            $parts['suffix']
        );
    }

    /**
     * @return array{series:string, sequence:int, month:int, year:int, suffix:string}|null
     */
    private static function parseNumber(string $number): ?array
    {
        $number = self::normalizeNumber($number);
        if (preg_match('/^([A-Z]+)\/(\d+)\/0*(\d+)\/(\d+)\/([A-Z])$/i', $number, $m)) {
            return [
                'series'   => strtoupper($m[1]),
                'sequence' => (int) $m[2],
                'month'    => (int) $m[3],
                'year'     => (int) $m[4],
                'suffix'   => strtoupper($m[5]),
            ];
        }
        return null;
    }

    private static function normalizeNumber(string $number): string
    {
        $number = trim($number);
        if (preg_match('/^([A-Z]+)\/(\d+)\/0*(\d+)\/(\d+)\/([A-Z])$/i', $number, $m)) {
            return strtoupper($m[1]) . '/' . (int) $m[2] . '/' . (int) $m[3] . '/' . $m[4] . '/' . strtoupper($m[5]);
        }
        return strtoupper($number);
    }
}
