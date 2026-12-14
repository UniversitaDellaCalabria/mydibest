<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Auth\LimiteRichieste;
use App\Core\IndirizzoClient;

/**
 * Una prenotazione mandata da chi prenota: i controlli del modulo, la prenotazione (ServizioRisorse), le email e l'avviso ai gestori, e la frase
 * da mostrare. È la sequenza della pagina dell'area (calendario_area.php), usata anche dall'app (api/app/v1/risorse/prenotazioni): così stesse
 * regole, stessi limiti, stesse email. Chi la chiama ha già controllato l'accesso (e il token).
 */
final class ServizioPrenotaDaModulo
{
    public function __construct(
        private readonly ServizioRisorse $risorse,
        private readonly ServizioCampiRisorsa $campi,
        private readonly ServizioServiziRisorsa $servizi,
        private readonly ServizioMessaggiPrenotazione $messaggi,
        private readonly ServizioDiarioBordo $diario,
        private readonly NotificheRisorse $notifiche,
        private readonly LimiteRichieste $limite,
        private readonly IndirizzoClient $indirizzo,
    ) {
    }

    /**
     * @param array<string, mixed> $utente
     * @param array<string, mixed>|null $r la risorsa scelta
     * @param array<string, mixed> $post i campi del modulo (inizio, n_slot, motivo, ripeti, …)
     * @param array<string, mixed> $files $_FILES
     * @return array{riuscita: bool, tono: string, messaggio: string, codici: list<string>} il messaggio è testo semplice
     */
    public function invia(array $utente, ?array $r, int $paginaId, array $post, array $files = []): array
    {
        $no = static fn (string $messaggio): array => ['riuscita' => false, 'tono' => 'danger', 'messaggio' => $messaggio, 'codici' => []];
        if (!$r || (int) $r['pagina_id'] !== $paginaId) {
            return $no('Risorsa non trovata.');
        }
        if ((int) $r['chiede_motivo'] && trim((string) ($post['motivo'] ?? '')) === '') {
            return $no(($r['tipo'] ?? '') === 'laboratorio' ? 'Indica il titolo della prenotazione.' : 'Indica il motivo della prenotazione.');
        }
        if (!$this->limite->consenti($this->indirizzo->ip() ?? 'unknown', 'prenota_risorsa', 30, 600)) {
            return $no('Troppe richieste: riprova tra qualche minuto.');
        }
        // Campi personalizzati della risorsa e quantità dei contatori (vedi admin: Risorse → «Campi della prenotazione» e «Contatori»)
        [$risposte, $errori] = $this->campi->leggi($this->campi->campi($r), $post);
        // Servizi e analisi del laboratorio e numero di campioni (R8): letti e controllati contro l'elenco della risorsa, non contro quello che dice il browser
        $lettoServizi = ($r['modalita'] ?? 'orario') === 'orario' ? $this->servizi->leggi($r, $post) : null;
        if ($lettoServizi !== null) {
            $errori = array_merge($errori, $lettoServizi['errori']);
        }
        // Descrizione e file allegati (R12, solo laboratori a orario): i file si controllano prima di prenotare (se uno non va non si prenota niente), si salvano dopo
        $file = AllegatiRichieste::elenco($files['allegati'] ?? null);
        $errori = array_merge($errori, $this->messaggi->erroriAllegatiCreazione($r, $file));
        if ($errori) {
            return $no(implode(' ', $errori));
        }
        $conducenti = (int) $r['diario_attivo'] ? $this->diario->coConducentiDaForm($post) : null;
        $motivo = (string) ($post['motivo'] ?? '');
        // un mezzo si prenota «dal… al…» su più giorni (anche con un POST fatto a mano): il servizio rifà tutti i controlli, la sovrapposizione dentro la transazione
        $esito = ($r['modalita'] ?? 'orario') === 'periodo'
            ? $this->risorse->prenotaPeriodo($r, $utente, (string) ($post['inizio'] ?? ''), (string) ($post['fine'] ?? ''), $motivo, ['risposte_json' => $risposte, 'co_conducenti_json' => $conducenti])
            : $this->risorse->prenota($r, $utente, (string) ($post['inizio'] ?? ''), (int) ($post['n_slot'] ?? 1), $motivo, !empty($post['ripeti']) ? (string) ($post['ripeti_fino'] ?? '') : null,
                ['quantita' => array_map('intval', (array) ($post['qta'] ?? [])), 'risposte_json' => $risposte, 'co_conducenti_json' => $conducenti, 'descrizione' => (string) ($post['descrizione'] ?? '')]
                + ($lettoServizi !== null ? ['servizi' => $lettoServizi] : []), (string) ($post['frequenza'] ?? 'settimana'));
        if ($esito['errore']) {
            return $no($esito['errore']);
        }

        $pren = array_values(array_filter(array_map(fn (string $c): ?array => $this->risorse->prenotazione($c), $esito['codici'])));
        $erroreFile = $this->messaggi->allegaAllaCreazione($r, $utente, $esito['codici'], $file);
        if ($pren) {
            $this->notifiche->emailPrenotazione($pren[0], 'registrata', array_slice($pren, 1), $esito['saltate']);
            $this->notifiche->notificaGestori($pren[0], 'nuova', count($pren));
        }
        $messaggio = ($esito['stato'] === 'da_approvare' ? "Richiesta inviata: riceverai un'email quando sarà approvata." : 'Prenotazione confermata.')
            . ((int) ($r['ritiro_riconsegna'] ?? 0) === 1 ? ' Quando prendi il mezzo e quando lo riporti segnalo dalla prenotazione (qui sotto): «Ritiro e riconsegna».' : '')
            . (count($pren) > 1 ? ' Date prenotate: ' . count($pren) . '.' : '')
            . ($esito['saltate'] ? ' Non disponibili e quindi saltate: ' . implode(', ', array_map(static fn (string $d): string => date('d/m', (int) strtotime($d)), array_keys($esito['saltate']))) . '.' : '')
            . " Ti abbiamo inviato un'email di riepilogo."
            . ($erroreFile !== null ? " Ma i file allegati non si sono salvati ($erroreFile): puoi mandarli dai messaggi della prenotazione." : '');

        return ['riuscita' => true, 'tono' => ($esito['saltate'] || $erroreFile !== null) ? 'warning' : 'success', 'messaggio' => $messaggio, 'codici' => $esito['codici']];
    }
}
