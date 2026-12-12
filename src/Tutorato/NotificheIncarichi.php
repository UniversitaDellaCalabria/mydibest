<?php

declare(strict_types=1);

namespace App\Tutorato;

use App\Auth\ServizioUtenti;
use App\Email\InvioEmail;

/** Email dell'iter della lettera di incarico: allo studente, al docente, al direttore e all'operatore che protocolla. */
final class NotificheIncarichi
{
    public function __construct(private InvioEmail $email, private OperatoriUfficio $operatori, private ServizioUtenti $utenti)
    {
    }

    /**
     * Email dal catalogo dei modelli (testi modificabili dalla pagina «Email» del pannello): oggetto, testo e pulsante vengono dal modello, il
     * colore è quello del Tutorato; sotto il pulsante con il link personale si aggiunge che non va inoltrato.
     *
     * @param array<string, scalar|null> $dati valori dei segnaposto
     * @param list<array{path: string, nome: string}> $allegati
     */
    public function inviaModello(?string $a, string $chiave, array $dati, string $link = '', array $allegati = []): void
    {
        $this->email->invia($a, $chiave, $dati, $link, $allegati, $link !== '' ? "<p style='font-size:12px;color:#64748b;'>Il link è personale: non inoltrarlo.</p>" : '');
    }

    /**
     * Chi riceve la lettera firmata: l'operatore scelto nel bando, altrimenti chi ha il compito «Bandi», altrimenti gli amministratori.
     *
     * @param array<string, mixed> $i
     * @return list<string>
     */
    public function emailOperatori(array $i): array
    {
        $o = !empty($i['operatore_id']) ? $this->operatori->perId((int) $i['operatore_id']) : null;
        if ($o) {
            return [$o['email']];
        }
        $e = array_column($this->operatori->delCompito('bandi'), 'email');

        return $e ?: $this->utenti->emailAmministratori();
    }
}
