<?php

declare(strict_types=1);

namespace App\Portale\Revisione;

use App\Auth\ServizioUtenti;
use App\Core\Orologio;
use App\Core\Sito;
use App\Email\InvioEmail;
use App\Sistema\ImpostazioniSistemaRepository;

/**
 * Promemoria della Revisione dei permessi (cron_background.php): se l'ultima revisione ha più di 182 giorni un'email agli amministratori; al massimo
 * una ogni 7 giorni (lo ricorda un file in cache/). Se non c'è mai stata una revisione, il primo giro segna l'inizio del conteggio senza scrivere a
 * nessuno e i 182 giorni partono da lì.
 */
final class PromemoriaRevisione
{
    public const OGNI_GIORNI = 7;

    public function __construct(
        private readonly ImpostazioniSistemaRepository $impostazioni,
        private readonly ServizioUtenti $utenti,
        private readonly InvioEmail $invio,
        private readonly Sito $sito,
        private readonly Orologio $orologio
    ) {
    }

    /** La riga per l'esito del cron: vuota se non c'è niente da dire. */
    public function cron(): string
    {
        $adesso = $this->orologio->adesso()->getTimestamp();
        $ultima = $this->impostazioni->revisionePermessiIl();
        $da = $ultima ?? $this->impostazioni->inizioConteggioRevisioneIl();
        if ($da === null) {
            $this->impostazioni->segnaInizioConteggioRevisione($adesso);

            return "- Revisione dei permessi: inizio del conteggio.\n";
        }
        if (!ImpostazioniSistemaRepository::revisioneDaFare($da, $adesso)) {
            return '';
        }
        $cartella = $this->sito->radice() . '/cache';
        $file = $cartella . '/revisione_permessi_avviso.txt';
        if (is_file($file) && $adesso - (int) file_get_contents($file) < self::OGNI_GIORNI * 86400) {
            return '';
        }
        if (!is_dir($cartella)) {
            @mkdir($cartella, 0755, true);
        }
        // senza poter ricordare l'invio, l'email partirebbe a ogni giro del cron: meglio non mandarla e dirlo
        if (!is_writable($cartella)) {
            return "- Revisione dei permessi: promemoria non mandato, la cartella cache/ non è scrivibile.\n";
        }
        $dati = ['ultima' => $ultima === null ? 'mai' : date('d/m/Y', $ultima)];
        $link = $this->sito->urlBase() . '/admin/revisione_permessi.php';
        $inviate = 0;
        foreach ($this->utenti->emailAmministratori() as $a) {
            if ($this->invio->invia($a, 'sistema_revisione_permessi', $dati, $link)) {
                $inviate++;
            }
        }
        if ($inviate === 0) {
            return "- Revisione dei permessi: promemoria non partito, si riprova al prossimo giro.\n";
        }
        file_put_contents($file, (string) $adesso);

        return "- Revisione dei permessi da fare: promemoria a $inviate amministratori.\n";
    }
}
