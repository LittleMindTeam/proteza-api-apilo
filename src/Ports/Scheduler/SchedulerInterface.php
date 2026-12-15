<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Scheduler;

/**
 * Harmonogram zadań okresowych (sonda sesji, sweep kolejki).
 *
 * Wzorzec z wtyczki: WP-Cron na prod bywa MARTWY, więc podstawą jest
 * sweep on-request/workerowy, a harmonogram tylko przyspiesza — tu:
 * `dueTasks()` zwraca zadania, których okno minęło, a serwis (albo crontab
 * zewnętrzny) je odpala. Implementacja wspólna dla wielu workerów.
 */
interface SchedulerInterface
{
    /** Zarejestruj zadanie okresowe (co ile sekund ma wracać). */
    public function register(string $task, int $intervalSeconds): void;

    public function unregister(string $task): void;

    /** Nazwy zadań, których okno minęło na podanej chwili. */
    public function dueTasks(int $now): array;

    /** Zapisz, że zadanie właśnie wybiegło (przesuwa jego okno). */
    public function markRan(string $task, int $at): void;
}
