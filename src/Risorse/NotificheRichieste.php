<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Sito;
use App\Email\InvioEmail;
use App\Portale\Colori;

/**
 * Le email delle richieste ai laboratori a campioni (modelli «risorsa_richiesta_*» di App\Email\CatalogoRisorse, modificabili dal pannello: nessun testo
 * si scrive qui). Ogni email ha il collegamento alla scheda della richiesta (richiesta_risorsa.php?c=CODICE).
 *
 *  - A chi gestisce la risorsa: nuova richiesta, messaggio di chi ha chiesto, richiesta annullata. I destinatari sono quelli delle prenotazioni
 *    (NotificheRisorse::emailGestori: referenti con le notifiche e indirizzi della risorsa; i gestori dell'area e gli amministratori solo se non c'è nessuno
 *    dei due): si cambia in quel punto solo.
 *  - A chi ha chiesto: presa in carico (con la data stimata), stima cambiata, in lavorazione, pronta, respinta (con il motivo), messaggio del referente.
 *    La chiusura non manda niente.
 * Chi scrive non riceve la propria email: l'attore è tolto dai destinatari (per indirizzo) o, se è chi ha chiesto, la sua email non parte.
 *
 * Le righe delle richieste vengono da RichiestaRisorsaRepository (con nome della risorsa, area e colore).
 */
final class NotificheRichieste
{
    public function __construct(private InvioEmail $invio, private Sito $sito, private NotificheRisorse $risorse, private ?ServiziRisorsaRepository $servizi = null)
    {
    }

    /** Il collegamento alla scheda. @param array<string, mixed> $q */
    public function link(array $q): string
    {
        return $this->sito->urlBase() . '/richiesta_risorsa.php?c=' . urlencode((string) $q['codice']);
    }

    /**
     * Nuova richiesta ai referenti, con le risposte ai campi della risorsa (valori_json della richiesta) in elenco.
     *
     * @param array<string, mixed> $q
     * @param array<string, mixed>|null $attore chi ha inviato la richiesta (non riceve la propria email)
     * @return int quante email sono partite
     */
    public function nuova(array $q, ?array $attore = null): int
    {
        return $this->aiReferenti($q, 'risorsa_richiesta_nuova', [
            'persona' => $this->persona($q), 'email' => (string) $q['email'], 'risorsa' => (string) $q['risorsa_nome'], 'titolo' => (string) $q['titolo'], 'codice' => (string) $q['codice'],
            'campioni' => (string) $q['numero_campioni'], 'descrizione' => InvioEmail::citazione((string) ($q['descrizione'] ?? '')), 'dettagli' => $this->dettagli($q),
        ], $attore);
    }

    /**
     * Un messaggio: se lo scrive chi ha chiesto ($ruolo = richiedente) va ai referenti, se lo scrive un referente va a chi ha chiesto.
     *
     * @param array<string, mixed> $q
     * @param array<string, mixed> $autore riga di utenti di chi scrive
     */
    public function messaggio(array $q, array $autore, string $ruolo, string $testo, string $allegatoNome): int
    {
        $nome = trim((string) ($autore['nome'] ?? '') . ' ' . (string) ($autore['cognome'] ?? ''));
        $corpo = InvioEmail::citazione($testo . ($allegatoNome !== '' ? ($testo !== '' ? "\n" : '') . '📎 ' . $allegatoNome : ''));
        if ($ruolo === StatiRichiesta::RICHIEDENTE) {
            return $this->aiReferenti($q, 'risorsa_richiesta_msg_richiedente', [
                'autore' => $nome, 'risorsa' => (string) $q['risorsa_nome'], 'titolo' => (string) $q['titolo'], 'codice' => (string) $q['codice'], 'messaggio' => $corpo,
            ], $autore);
        }

        return $this->alRichiedente($q, 'risorsa_richiesta_msg_referente', [
            'nome' => $this->persona($q), 'autore' => $nome, 'risorsa' => (string) $q['risorsa_nome'], 'titolo' => (string) $q['titolo'], 'codice' => (string) $q['codice'], 'messaggio' => $corpo,
        ], $autore);
    }

    /**
     * Chi ha chiesto annulla: i referenti lo sanno.
     *
     * @param array<string, mixed> $q
     * @param array<string, mixed>|null $attore
     */
    public function annullata(array $q, string $nota = '', ?array $attore = null): int
    {
        return $this->aiReferenti($q, 'risorsa_richiesta_annullata', [
            'persona' => $this->persona($q), 'email' => (string) $q['email'], 'risorsa' => (string) $q['risorsa_nome'], 'titolo' => (string) $q['titolo'], 'codice' => (string) $q['codice'],
            'nota' => InvioEmail::citazione($nota),
        ], $attore);
    }

    /**
     * Un cambio di stato fatto dal referente: l'email a chi ha chiesto (prendi_in_carico, aggiorna_stima, inizia, pronta, respingi; chiudi no).
     * $q è la richiesta DOPO il cambio (stato, consegna_stimata e motivo_rifiuto nuovi); $dataPrima solo per aggiorna_stima (Y-m-d).
     *
     * @param array<string, mixed> $q
     * @param array<string, mixed>|null $attore
     */
    public function cambioStato(array $q, string $azione, string $nota = '', ?string $dataPrima = null, ?array $attore = null): int
    {
        $chiave = match ($azione) {
            'prendi_in_carico' => 'risorsa_richiesta_presa_in_carico',
            'aggiorna_stima' => 'risorsa_richiesta_stima_cambiata',
            'inizia' => 'risorsa_richiesta_in_lavorazione',
            'pronta' => 'risorsa_richiesta_pronta',
            'respingi' => 'risorsa_richiesta_respinta',
            default => null,
        };
        if ($chiave === null) {
            return 0;
        }
        $dati = [
            'nome' => $this->persona($q), 'risorsa' => (string) $q['risorsa_nome'], 'titolo' => (string) $q['titolo'], 'codice' => (string) $q['codice'],
            'consegna' => self::data((string) ($q['consegna_stimata'] ?? '')), 'data_prima' => self::data((string) $dataPrima),
            'motivo' => (string) ($q['motivo_rifiuto'] ?? ''), 'nota' => InvioEmail::citazione($nota),
        ];

        return $this->alRichiedente($q, $chiave, $dati, $attore);
    }

    /**
     * Il referente ha modificato la richiesta (servizi, quantità, campioni, consegna stimata; R10): l'email a chi ha chiesto, con il prima e il dopo.
     * $q è la richiesta DOPO la modifica; $cambiamenti è l'elenco HTML già pronto (Cambiamenti::html).
     *
     * @param array<string, mixed> $q
     * @param array<string, mixed>|null $attore
     */
    public function modificata(array $q, string $cambiamenti, string $nota = '', ?array $attore = null): int
    {
        return $this->alRichiedente($q, 'risorsa_richiesta_modificata', [
            'nome' => $this->persona($q), 'risorsa' => (string) $q['risorsa_nome'], 'titolo' => (string) $q['titolo'], 'codice' => (string) $q['codice'],
            'cambiamenti' => $cambiamenti, 'nota' => InvioEmail::citazione($nota),
        ], $attore);
    }

    /** @param array<string, mixed> $q @param array<string, scalar|null> $dati @param array<string, mixed>|null $attore */
    private function aiReferenti(array $q, string $chiave, array $dati, ?array $attore): int
    {
        $link = $this->link($q);
        $colore = Colori::valido($q['colore_primario'] ?? '');
        $escludi = strtolower(trim((string) ($attore['email'] ?? '')));
        $n = 0;
        foreach ($this->risorse->emailGestori($q) as $email) {
            if ($escludi !== '' && strtolower($email) === $escludi) {
                continue;
            }
            $n += $this->invio->invia($email, $chiave, $dati, $link, [], '', $colore) ? 1 : 0;
        }

        return $n;
    }

    /** @param array<string, mixed> $q @param array<string, scalar|null> $dati @param array<string, mixed>|null $attore */
    private function alRichiedente(array $q, string $chiave, array $dati, ?array $attore): int
    {
        $email = strtolower(trim((string) ($q['email'] ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 0;
        }
        if ($attore !== null && ((int) ($attore['id'] ?? 0) === (int) ($q['utente_id'] ?? -1) || strtolower(trim((string) ($attore['email'] ?? ''))) === $email)) {
            return 0;   // chi scrive non riceve la propria email
        }

        return $this->invio->invia($email, $chiave, $dati, $this->link($q), [], '', Colori::valido($q['colore_primario'] ?? '')) ? 1 : 0;
    }

    /** I servizi e le analisi scelti (R8) e le risposte ai campi della risorsa come elenco HTML (vuoto se non ce ne sono). @param array<string, mixed> $q */
    private function dettagli(array $q): string
    {
        $righe = [];
        $scelte = !empty($q['id']) && $this->servizi !== null ? $this->servizi->scelteDellaRichiesta((int) $q['id']) : [];
        if ($scelte) {
            $righe[] = ['Servizi e analisi', ServizioServiziRisorsa::testo($scelte)];
        }
        $righe = array_merge($righe, ServizioCampiRisorsa::coppie($q['valori_json'] ?? null));
        if ($righe === []) {
            return '';
        }
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        return '<ul>' . implode('', array_map(static fn (array $r): string => '<li>' . $h($r[0]) . ': <strong>' . $h($r[1]) . '</strong></li>', $righe)) . '</ul>';
    }

    /** @param array<string, mixed> $q */
    private function persona(array $q): string
    {
        return trim((string) ($q['nome'] ?? '') . ' ' . (string) ($q['cognome'] ?? ''));
    }

    private static function data(string $d): string
    {
        $t = $d !== '' ? strtotime($d) : false;

        return $t !== false ? date('d/m/Y', $t) : '';
    }
}
