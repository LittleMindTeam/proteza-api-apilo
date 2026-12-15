<?php

declare(strict_types=1);

namespace ProtezaApi\Ports\Sms;

/**
 * Źródło przychodzących SMS-ów — główny szew konfigurowalności mostu 2FA.
 *
 * W wtyczce most był zżyty z jedną instalacją (jeden hook, jedna tabela,
 * jeden klient bramki). Tutaj dostawca SMS jest wymienialny: własny
 * REST-webhook, pull z API operatora, stara tabela — byle implementacja
 * umiała zwrócić SMS-y z ostatnich chwil.
 *
 * Kolejność wątków 2FA: panel pyta o kod → serwis woła
 * OtpFetcher (Core), który pyra TO źródło o SMS-y z $since.
 */
interface SmsSourceInterface
{
    /**
     * SMS-y z chwili >= $since (unix ts), najnowsze na końcu.
     *
     * @return iterable<InboundSms>
     */
    public function since(int $since): iterable;
}
