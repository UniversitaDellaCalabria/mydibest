<?php

declare(strict_types=1);

namespace App\SosAule;

use App\Core\Esito;

/**
 * Un pulsante di chi interviene (sos_interventi.php e l'app, api/app/v1/sos/azione): il passaggio di stato (ServizioSos) e, se è riuscito,
 * gli avvisi (NotificheSos). Chi può vedere la segnalazione lo controlla chi chiama; chi può fare il passaggio lo dice ServizioSos.
 */
final class AzioniIntervento
{
    public function __construct(private readonly ServizioSos $servizio, private readonly NotificheSos $notifiche)
    {
    }

    /**
     * @param array<string, mixed> $utente la riga di utenti di chi preme
     * @param array<string, mixed> $prima la segnalazione com'è prima del passaggio (serve a sapere a quale studente viene tolta)
     * @param array<string, mixed> $dati azione, studente, esito, nota, a_chi, minuti
     */
    public function esegui(array $utente, array $prima, array $dati): Esito
    {
        $id = (int) $prima['id'];
        $azione = RegoleSos::testo($dati, 'azione');
        $minuti = RegoleSos::testo($dati, 'minuti');
        $minuti = $minuti === '' ? null : (ctype_digit($minuti) && strlen($minuti) < 6 ? (int) $minuti : -1);

        $esito = match ($azione) {
            'prendi' => $this->servizio->prendi($id, $utente),
            'ci_penso_io' => $this->servizio->ciPensoIoStudente($id, $utente),
            'riprendi' => $this->servizio->riprendi($id, $utente),
            'affida' => $this->servizio->affida($id, $utente, (int) RegoleSos::testo($dati, 'studente')),
            'sto_andando' => $this->servizio->staAndando($id, $utente),
            'risolta' => $this->servizio->risolta($id, $utente, $minuti),
            'non_risolta' => $this->servizio->nonRisolta($id, $utente, (int) RegoleSos::testo($dati, 'esito'), RegoleSos::testo($dati, 'nota'), $minuti),
            'inoltra' => $this->servizio->inoltra($id, $utente, RegoleSos::testo($dati, 'a_chi')),
            'chiudi' => $this->servizio->chiudiNonRisolta($id, $utente, RegoleSos::testo($dati, 'nota')),
            default => Esito::errore('Pulsante non riconosciuto: riprova.'),
        };
        if ($esito->riuscito) {
            match ($azione) {
                'prendi', 'riprendi', 'sto_andando', 'ci_penso_io' => $this->notifiche->staArrivando($id, $utente),
                'affida' => $this->notifiche->affidata($id, $utente),
                'non_risolta' => $this->notifiche->nonRisolta($id, $utente),
                'risolta', 'inoltra', 'chiudi' => $this->notifiche->chiusa($id, $utente),
                default => null,
            };
            // era ancora «In attesa»: l'hanno ricevuta anche gli altri, che ora sanno che non serve andare
            if ((string) $prima['stato'] === 'inviata' && in_array($azione, ['prendi', 'ci_penso_io', 'affida'], true)) {
                $this->notifiche->presa($id, $utente);
            }
            $this->notifiche->tolta($prima, $utente);
        }

        return $esito;
    }
}
