<?php

declare(strict_types=1);

namespace ProtezaApi\Queue;

use ProtezaApi\Core\Deadline;
use ProtezaApi\Ports\Clock\ClockInterface;
use ProtezaApi\Ports\Settings\SettingsInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Wykonawca zadań — rejestr handlerów, lock, tryby uruchomienia.
 *
 * Trzy tryby (jak we wtyczce, PLAN §4 — async domyślnie):
 *
 *  1. `?wait=1` — inline w żądaniu (budżet 55 s z Deadline), odpowiedź =
 *     gotowy wynik;
 *  2. async — spawner (w serwisie HTTP: nieblokujący POST do własnego
 *     /internal/jobs/{id}/run; bez spawnu: inline) zaraz po 202;
 *  3. odbiór — sweep(): queued starsze niż 3 s + running po padnięciu
 *     wykonawcy, z podstawy on-request/workerowej i schedulera.
 *
 * Równoległość: atomiczny claim (queued→running) + lock na job_id —
 * drugi proces nie wykona tego samego zadania.
 *
 * @phpstan-type Job array<string, mixed>
 */
final class JobRunner
{
    /** @var array<string, callable> handler: fn(array $job): array{success:bool, retryable?:bool, ...} */
    private array $handlers = [];

    /** @var null|callable(string): bool */
    private $spawner;

    public function __construct(
        private readonly JobRepository $repo,
        private readonly ClockInterface $clock,
        private readonly SettingsInterface $settings,
        private readonly LoggerInterface $logger = new NullLogger(),
        ?callable $spawner = null,
    ) {
        $this->spawner = $spawner;
    }

    /** Rejestruje handler operacji (np. 'payment-type'). */
    public function register(string $operation, callable $handler): void
    {
        $this->handlers[$operation] = $handler;
    }

    public function hasHandler(string $operation): bool
    {
        return isset($this->handlers[$operation]);
    }

    /**
     * Uruchamia zadanie i zwraca jego stan PO wykonaniu.
     *
     * @return Job|null null = brak zadania o tym id.
     */
    public function run(string $id): ?array
    {
        $job = $this->repo->get($id);
        if (null === $job) {
            return null;
        }
        if (!in_array($job['state'], ['queued', 'running'], true)) {
            return $job; // done / failed — stan końcowy
        }

        // R9: backoff — zadanie czeka na swój termin (next_run_at).
        // Bezpośredni run() (spawner, wait=1, ręczny) też go respektuje,
        // więc przyczynowa awaria nie dostaje strzałów co request.
        if ('queued' === $job['state']
            && !empty($job['next_run_at'])
            && strtotime($job['next_run_at'] . ' UTC') > $this->clock->now()
        ) {
            return $job;
        }

        $lock = 'apa_job_' . $id;
        if (!$this->repo->lock($lock)) {
            // Żywy proces trzyma locka (wykonuje albo właśnie odzyskuje)
            // — nie dublujemy. Brak locka + `running` = proces padł.
            return $job;
        }

        try {
            $job = $this->repo->get($id); // odśwież po przejęciu locka

            if ('running' === $job['state']) {
                // Lock wolny, a job `running` = wykonawca nie żyje
                // (padnięcie PHP w trakcie: timeout/OOM/deploy) — R2.
                if ((int) $job['attempts'] >= JobPolicy::MAX_ATTEMPTS) {
                    $new = $this->repo->fail($id, 'stale_running: wykonawca zada nie zyje, pula prob wyczerpana', false);
                    $this->logger->error('job stale_running wyczerpany', ['jobId' => $id, 'op' => $job['operation'], 'state' => $new]);
                    return $this->repo->get($id);
                }
                $this->repo->recoverStaleRunning($id);
                $this->logger->warning('job stale_running odzyskany', [
                    'jobId'    => $id,
                    'op'       => $job['operation'],
                    'attempts' => (int) $job['attempts'],
                ]);
                $job = $this->repo->get($id);
            }

            if ('queued' !== ($job['state'] ?? '')) {
                return $job; // zdążyło się zmienić (ktoś skończył/odzyskał)
            }

            if (!$this->repo->claim($id)) {
                return $this->repo->get($id);
            }
            $job = $this->repo->get($id);

            $handler = $this->handlers[$job['operation']] ?? null;
            if (null === $handler) {
                $new = $this->repo->fail($id, 'no_handler: ' . $job['operation'], false);
                $this->logger->error('job bez handlera', ['jobId' => $id, 'op' => $job['operation'], 'state' => $new]);
                return $this->repo->get($id);
            }

            $result = $handler($job);

            if (is_array($result) && !empty($result['success'])) {
                $this->repo->finish($id, $result);
                $this->logger->info('job done', ['jobId' => $id, 'op' => $job['operation']]);
            } else {
                $message = is_array($result)
                    ? (string) ($result['message'] ?? 'handler_failed')
                    : 'handler_returned_non_array';
                $retryable = is_array($result) && !empty($result['retryable']);
                // R4: budżet inline wyczerpany — transportowe niepowodzenie
                // NIE pada na stałe, tylko wraca do queued. Błędy
                // walidacji Apilo (422, 401, 2fa_required...) nie są na
                // liście i zostają trwałe.
                if (!$retryable && Deadline::exhausted() && $this->isTransportFail($message)) {
                    $retryable = true;
                }
                // Zachowaj wynik (success=false + ewentualny code, np.
                // '2fa_required') — klient rozpoznaje go przez GET /jobs.
                $keep = is_array($result) && array_key_exists('code', $result)
                    ? [
                        'success' => false,
                        'code'    => (string) $result['code'],
                        'message' => $message,
                    ]
                    : null;
                $new = $this->repo->fail($id, $message, $retryable, $keep);
                $this->logger->error('job nieudany', ['jobId' => $id, 'op' => $job['operation'], 'state' => $new, 'msg' => $message]);
            }
        } catch (\Throwable $e) {
            // S3: do klienta (GET /jobs/{id}) tylko stabilny kod klasy —
            // message wyjątku PHP może zawierać ścieżki i fragmenty SQL.
            // Pełna treść do logu.
            $this->logger->error('job wyjątek', [
                'jobId'     => $id,
                'op'        => $job['operation'] ?? '',
                'exception' => get_class($e) . ': ' . $e->getMessage(),
            ]);
            $this->repo->fail($id, 'exception: ' . get_class($e), true);
        } finally {
            $this->repo->unlock($lock);
        }

        return $this->repo->get($id);
    }

    /**
     * Start wykonania: inline (wait) albo spawner.
     *
     * @param Job   $job  wiersz zadania.
     * @param bool  $wait true = wykonaj teraz i zwróć gotowy wynik.
     * @return Job stan zadania PO dispatchu.
     */
    public function dispatch(array $job, bool $wait): array
    {
        if ($wait) {
            // R4: egzekwuj budżet 55 s z kontraktu. Transporty nie
            // startują zapytania bez resztki czasu, więc operacja zamiast
            // wisieć do zerwania przez nginx wraca do kolejki — a my
            // dokończymy ją asynchronicznie (klient czyta GET /jobs/{id}).
            $budget = (int) $this->settings->get('queue.inline_budget_s', JobPolicy::INLINE_BUDGET_S);
            Deadline::set($budget);
            try {
                $state = $this->run((string) $job['id']) ?? $job;
            } finally {
                Deadline::clear(); // zawsze, także przy wyjątku
            }
            // Spawn tylko gdy nie ma aktywnego backoffu (R9) — pętla
            // spawn-run odpuści i tak przez guard, więc byłby bezcelowy.
            if ('queued' === ($state['state'] ?? '') && empty($state['next_run_at'])) {
                $this->spawn((string) $job['id']);
            }
            return $state;
        }
        // Najpierw próbujemy spawner — wraca natychmiast z 202.
        if ($this->spawn((string) $job['id'])) {
            return $job;
        }
        // Loopback padł → wykonaj inline (lepiej późno niż wcale),
        // o ile zadanie nie ruszyło samo (claim chroni przed dublem).
        $state = $this->run((string) $job['id']);
        return $state ?? $job;
    }

    /**
     * Nieblokujące uruchomienie zadania. Bez skonfigurowanego spawnera
     * (testy, CLI bez HTTP) = false → dispatch schodzi inline.
     */
    private function spawn(string $id): bool
    {
        if (null === $this->spawner) {
            return false;
        }
        return (bool) ($this->spawner)($id);
    }

    /**
     * Odbiór uwięzionych zadań (sieć bezpieczeństwa): retencja +
     * stale_queued + stale_running. Wołane on-request (po auth), przez
     * schedulera i z CLI `queue:work` — cron to PRZYSPIESZENIE, nie
     * jedyny mechanizm (wzorzec: WP-Cron na prod bywa martwy).
     *
     * @return int ile zadań podjętych do wykonania.
     */
    public function sweep(int $queuedLimit = 1, int $runningLimit = 1): int
    {
        // S6: retencja kolejki — throttle interwałem (domyślnie 6 h).
        $interval = (int) $this->settings->get('queue.purge_interval_s', JobPolicy::PURGE_INTERVAL_S);
        $lastPurge = (int) $this->settings->get('queue.last_purge', 0);
        if ($this->clock->now() - $lastPurge >= $interval) {
            $this->settings->set('queue.last_purge', $this->clock->now());
            $purged = $this->repo->purgeFinished(JobPolicy::RETENTION_DAYS);
            if ($purged > 0) {
                $this->logger->info('purga kolejki', ['event' => 'purge_finished', 'removed' => $purged]);
            }
        }

        $taken = 0;
        // queued starsze niż 3 s, z szacunkiem na backoff (next_run_at).
        foreach ($this->repo->staleQueued(3, $queuedLimit) as $job) {
            $this->run((string) $job['id']);
            $taken++;
        }
        // Odzyskiwanie `running` po padnięciu wykonawcy (R2): run() pod
        // wolnym lockiem resetuje do queued i wykonuje ponownie.
        foreach ($this->repo->staleRunning(120, $runningLimit) as $job) {
            $this->run((string) $job['id']);
            $taken++;
        }
        return $taken;
    }

    /** Czy message wygląda na transportowy problem (R4: kandydat do retry po wyczerpaniu budżetu). */
    private function isTransportFail(string $message): bool
    {
        foreach ([
            'inline_budget',
            'edit_get_failed',
            'save_http_0',
            'prefetch_failed',
            'apilo_rest_',
            'Brak połączenia',
            'relogin_failed',
            // Zapis ok, a budżet skończył się PRZED weryfikacją REST:
            // mutacja jest zastosowana, powtórka jest bezpieczna
            // (idempotencja → already_in_sync), a bez tego needle job
            // padałby na stałe mimo udanej zmiany.
            'verify_unavailable',
        ] as $needle) {
            if (false !== stripos($message, $needle)) {
                return true;
            }
        }
        return false;
    }
}
