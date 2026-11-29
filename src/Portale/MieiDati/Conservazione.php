<?php

declare(strict_types=1);

namespace App\Portale\MieiDati;

/**
 * I tempi di conservazione scritti nel .env (gli stessi che legge privacy.php e applica cron_background.php), per dirli nella pagina «I miei dati».
 * 0 = nessuna scadenza automatica (per i registri il minimo è 1 mese, come nel cron).
 */
final class Conservazione
{
    public function __construct(
        public readonly int $mesiLog = 12,
        public readonly int $mesiPrenotazioni = 0,
        public readonly int $mesiUtenti = 0,
        public readonly int $mesiIncarichi = 0,
        public readonly int $mesiAssistenza = 12,
    ) {
    }

    /** @param callable(string): mixed $leggi il valore di una chiave del .env, null se non c'è */
    public static function da(callable $leggi): self
    {
        $mesi = static fn (string $chiave, int $predefinito): int => max(0, (int) ($leggi($chiave) ?? $predefinito));

        return new self(
            max(1, $mesi('CONSERVAZIONE_LOG_MESI', 12)),
            $mesi('CONSERVAZIONE_PRENOTAZIONI_MESI', 0),
            $mesi('CONSERVAZIONE_UTENTI_MESI', 0),
            $mesi('CONSERVAZIONE_INCARICHI_MESI', 0),
            $mesi('CONSERVAZIONE_ASSISTENZA_MESI', 12),
        );
    }
}
