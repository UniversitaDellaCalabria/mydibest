<?php

declare(strict_types=1);

namespace Unical\USign;

/**
 * Qualunque errore nel parlare con U-Sign. getMessage() è in italiano, da mostrare; il testo originale del servizio resta in
 * $messaggio e $descrizione (per i log). In nessuno dei tre compare un token di processo per intero.
 */
final class ErroreUSign extends \RuntimeException
{
    /**
     * @param int $codiceHttp il codice d'errore (dal corpo della risposta o dall'HTTP); 0 se il servizio non ha risposto
     * @param ?string $codiceConfirma per esempio CONFIRMA_ERROR_50
     */
    public function __construct(
        string $testo,
        public readonly int $codiceHttp = 0,
        public readonly string $messaggio = '',
        public readonly string $descrizione = '',
        public readonly ?string $codiceConfirma = null,
    ) {
        parent::__construct($testo, $codiceHttp);
    }

    /** @param list<string> $token i token della chiamata, da mascherare */
    public static function daRisposta(
        int $codice,
        #[\SensitiveParameter] string $messaggio,
        #[\SensitiveParameter] string $descrizione,
        #[\SensitiveParameter] array $token = [],
    ): self {
        $messaggio = self::maschera($messaggio, $token);
        $descrizione = self::maschera($descrizione, $token);
        $confirma = MessaggiErrore::codiceConfirma($messaggio . ' ' . $descrizione);

        return new self(MessaggiErrore::traduci($codice, $messaggio, $descrizione), $codice, $messaggio, $descrizione, $confirma);
    }

    /**
     * Lascia di ogni token solo i primi 4 caratteri. Oltre ai token passati nasconde tutto ciò che ne ha la forma
     * (UUID o lunga sequenza esadecimale), nel caso il servizio ne citi altri.
     *
     * @param list<string> $token
     */
    public static function maschera(string $testo, #[\SensitiveParameter] array $token = []): string
    {
        $corto = static fn (string $t): string => (strlen($t) > 4 ? substr($t, 0, 4) : '') . '…';
        foreach ($token as $t) {
            if ($t !== '') {
                $testo = str_replace([$t, rawurlencode($t)], $corto($t), $testo);
            }
        }

        return (string) preg_replace_callback(
            '/\b(?:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9a-f]{32,})\b/i',
            static fn (array $m): string => $corto($m[0]),
            $testo,
        );
    }
}
