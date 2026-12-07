<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Auth\UtenteRepository;
use App\Core\Orologio;

/**
 * Ritiro e riconsegna di un mezzo, come il check-in e il check-out di LibreBooking. Tutta la logica sta qui: la pagina (prenotazione_mezzo.php) legge, chiama e
 * mostra. La stessa pagina è la scheda del viaggio di ogni prenotazione di un mezzo «dal… al…» (modalita = 'periodo') e di una risorsa con il diario di bordo o
 * con il ritiro acceso (anche a orario).
 *
 *  - Interruttore «Ritiro e riconsegna» (risorse.ritiro_riconsegna, v170), indipendente dal diario: ritiro e riconsegna si vedono e si fanno SOLO con
 *    l'interruttore acceso (haRitiro); con l'interruttore spento la scheda del viaggio mostra solo il diario e i messaggi, e la prenotazione non è mai «da
 *    riconsegnare» (niente email del cron, niente voce in «Cose da fare»). Lo accendono e spengono il pannello e «Gestisci la risorsa».
 *
 *  - Chi può: chi ha prenotato, un altro conducente indicato nella prenotazione (per email verificata) e chi gestisce la risorsa (PermessiRisorsa). Chiunque
 *    altro è rifiutato, anche con un POST fatto a mano.
 *  - «Ho ritirato il mezzo»: da 1 ora prima dell'inizio, solo per una prenotazione confermata (non da approvare) e una volta sola.
 *  - «Ho riconsegnato il mezzo»: con i km letti al contachilometri (un numero intero). Se i km sono inferiori agli ultimi km noti del mezzo (l'ultima
 *    riconsegna e l'ultima riga del diario di bordo) è un AVVISO, non un blocco: la riconsegna si registra lo stesso. Se arriva PRIMA della fine
 *    prenotata, la fine diventa l'ora di riconsegna arrotondata allo slot successivo e la fine di prima resta in fine_originale: il mezzo torna libero.
 *  - «Da riconsegnare»: una prenotazione confermata finita da più di 2 ore (e da meno di 30 giorni) senza riconsegna: compare in «Cose da fare» e parte un'email
 *    al giorno a chi ha prenotato (PromemoriaPrenotazioni).
 *  - Riconsegna insieme al diario (D2): se il mezzo ha il diario E il ritiro accesi e il viaggio non ha ancora nessuna tratta (chiedeTratta), la riconsegna chiede
 *    anche la tratta (chi guidava, luogo di partenza e di arrivo, km iniziali, litri e note; km finali = quelli della riconsegna, data = il giorno della riconsegna;
 *    «Chi guidava» vuoto = chi ha prenotato, D3) e salva tratta e riconsegna in UNA transazione: se una delle due non va, niente è scritto. Le regole della tratta sono quelle di
 *    ServizioDiarioBordo::leggiTratta (km finali sotto gli iniziali bloccano, km iniziali sotto gli ultimi noti avvisano). Con tratte già scritte la riconsegna
 *    chiede solo i km, come prima.
 */
final class ServizioMezzo
{
    /** Quanto prima dell'inizio si può segnare il ritiro. */
    public const ANTICIPO_RITIRO_MINUTI = 60;

    public function __construct(
        private RisorsaRepository $risorse,
        private DiarioBordoRepository $diario,
        private PermessiRisorsa $permessi,
        private Orologio $orologio,
        private ServizioDiarioBordo $diarioBordo,
    ) {
    }

    /** @return array<string, mixed>|null la prenotazione (con risorsa e area) per codice, solo se è di un mezzo prenotato a periodo o di una risorsa con il diario di bordo o il ritiro */
    public function perCodice(string $codice): ?array
    {
        $p = $codice !== '' ? $this->risorse->prenotazione($codice) : null;
        if ($p === null) {
            return null;
        }
        $r = $this->risorse->perId((int) $p['risorsa_id']);

        return $r !== null && ((string) ($r['modalita'] ?? 'orario') === 'periodo' || (int) ($r['diario_attivo'] ?? 0) === 1 || (int) ($r['ritiro_riconsegna'] ?? 0) === 1)
            ? $p + ['risorsa_riga' => $r] : null;
    }

    /** La prenotazione è di un mezzo prenotato «dal… al…»? (la sua scheda è quella del viaggio) @param array<string, mixed> $p con risorsa_riga */
    public function eAPeriodo(array $p): bool
    {
        return (string) ($p['risorsa_riga']['modalita'] ?? 'orario') === 'periodo';
    }

    /** Il mezzo della prenotazione ha il ritiro e la riconsegna accesi (v170)? @param array<string, mixed> $p con risorsa_riga */
    public function haRitiro(array $p): bool
    {
        return (int) ($p['risorsa_riga']['ritiro_riconsegna'] ?? 0) === 1;
    }

    /**
     * La riconsegna chiede anche la prima tratta del diario (D2)? Sì se il mezzo ha il diario di bordo e il ritiro accesi e il viaggio non ha ancora nessuna tratta.
     *
     * @param array<string, mixed> $p con risorsa_riga
     */
    public function chiedeTratta(array $p): bool
    {
        return $this->haRitiro($p) && (int) ($p['risorsa_riga']['diario_attivo'] ?? 0) === 1 && $this->diario->ultimaTratta((int) $p['id']) === null;
    }

    /**
     * La risorsa è un mezzo, cioè ha senso mostrarle gli interruttori «Diario di bordo» e «Ritiro e riconsegna»? Un «Auto o mezzo», una risorsa «dal… al…» o una
     * che ne ha già uno acceso (per poterlo spegnere).
     *
     * @param array<string, mixed> $risorsa
     */
    public static function eUnMezzo(array $risorsa): bool
    {
        return (string) ($risorsa['tipo'] ?? '') === 'veicolo' || (string) ($risorsa['modalita'] ?? 'orario') === 'periodo'
            || (int) ($risorsa['diario_attivo'] ?? 0) === 1 || (int) ($risorsa['ritiro_riconsegna'] ?? 0) === 1;
    }

    /**
     * Chi può segnare il ritiro e la riconsegna: chi ha prenotato, un altro conducente indicato (email verificata) e chi gestisce la risorsa.
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $p prenotazione
     */
    public function puoOperare(?array $utente, array $p): bool
    {
        if (!$utente || empty($utente['id'])) {
            return false;
        }
        if ((int) ($p['utente_id'] ?? 0) === (int) $utente['id']) {
            return true;
        }
        $email = (string) UtenteRepository::emailVerificata($utente);
        if ($email !== '') {
            foreach (ServizioDiarioBordo::coConducenti($p) as $c) {
                if (($c['email'] ?? '') === $email) {
                    return true;
                }
            }
        }

        return $this->permessi->puoGestire($utente, ['id' => (int) $p['risorsa_id'], 'pagina_id' => (int) $p['pagina_id']]);
    }

    /**
     * In che punto è la prenotazione: 'in_approvazione' | 'annullata' | 'da_ritirare' | 'in_corso' | 'da_riconsegnare' | 'riconsegnata'.
     * da_ritirare = confermata e non ancora ritirata (anche se l'inizio è lontano); in_corso = ritirata e non ancora riconsegnata; da_riconsegnare = finita da più
     * di 2 ore senza riconsegna.
     *
     * @param array<string, mixed> $p
     */
    public function punto(array $p): string
    {
        $stato = (string) $p['stato'];
        if ($stato === 'da_approvare') {
            return 'in_approvazione';
        }
        if ($stato !== 'confermata') {
            return 'annullata';
        }
        if (!empty($p['riconsegnata_il'])) {
            return 'riconsegnata';
        }
        $adesso = $this->orologio->adesso()->getTimestamp();
        if ((int) strtotime((string) $p['fine']) < $adesso - 2 * 3600) {
            return 'da_riconsegnare';
        }

        return !empty($p['ritirata_il']) ? 'in_corso' : 'da_ritirare';
    }

    /** Il ritiro si può segnare ora? (confermata, mai ritirata, da 1 ora prima dell'inizio, non finita da più di 30 giorni) */
    public function puoRitirare(array $p): bool
    {
        return $this->punto($p) === 'da_ritirare'
            && (int) strtotime((string) $p['inizio']) - self::ANTICIPO_RITIRO_MINUTI * 60 <= $this->orologio->adesso()->getTimestamp();
    }

    /** La riconsegna si può segnare ora? (confermata, non ancora riconsegnata, ritiro già possibile) */
    public function puoRiconsegnare(array $p): bool
    {
        return in_array($this->punto($p), ['da_ritirare', 'in_corso', 'da_riconsegnare'], true)
            && (int) strtotime((string) $p['inizio']) - self::ANTICIPO_RITIRO_MINUTI * 60 <= $this->orologio->adesso()->getTimestamp();
    }

    /**
     * Gli ultimi km noti del mezzo (esclusa questa prenotazione): i più recenti tra le tratte del diario e le riconsegne (DiarioBordoRepository::ultimiKm, per
     * momento: non il più alto né l'ultimo per sola data). null se non se ne sa nessuno.
     *
     * @param array<string, mixed> $p
     */
    public function ultimiKm(array $p): ?int
    {
        return $this->diario->ultimiKm((int) $p['risorsa_id'], (int) $p['id']);
    }

    /**
     * I km proposti alla riconsegna: i km finali dell'ultima tratta del diario di QUESTO viaggio (null se il viaggio non ha tratte).
     *
     * @param array<string, mixed> $p
     */
    public function kmProposti(array $p): ?int
    {
        $t = $this->diario->ultimaTratta((int) $p['id']);

        return $t !== null && $t['km_finali'] !== null ? (int) $t['km_finali'] : null;
    }

    /**
     * «Ho ritirato il mezzo». Ritorna un messaggio d'errore, null se è andata bene.
     *
     * @param array<string, mixed>|null $utente
     */
    public function ritira(?array $utente, string $codice): ?string
    {
        $p = $this->perCodice($codice);
        if ($p === null || !$this->puoOperare($utente, $p)) {
            return 'Questa prenotazione non è tua.';
        }
        if (!$this->haRitiro($p)) {
            return 'Per questo mezzo non si segnano ritiro e riconsegna.';
        }
        if ($this->punto($p) === 'in_approvazione') {
            return 'La prenotazione deve prima essere approvata.';
        }
        if (!empty($p['ritirata_il'])) {
            return 'Il ritiro è già stato segnato.';
        }
        if (!$this->puoRitirare($p)) {
            return $this->punto($p) === 'da_ritirare' ? 'Il ritiro si segna da 1 ora prima dell\'inizio della prenotazione.' : 'Per questa prenotazione non si può segnare il ritiro.';
        }

        return $this->risorse->segnaRitiro((int) $p['id'], $this->orologio->adesso()->format('Y-m-d H:i:s')) ? null : 'Il ritiro è già stato segnato.';
    }

    /**
     * «Ho riconsegnato il mezzo» con i km al contachilometri. Ritorna [errore, avviso]: con un errore non si è registrato niente; l'avviso (km inferiori agli
     * ultimi noti, o fine anticipata) accompagna una riconsegna riuscita.
     * Se la riconsegna chiede anche la tratta (chiedeTratta, D2), $tratta porta i campi del modulo (t_conducente, t_partenza_luogo, t_arrivo_luogo, t_km_iniziali, t_litri,
     * t_note): tratta e riconsegna si salvano insieme o per niente. Un POST fatto a mano senza tratta è rifiutato come una tratta sbagliata.
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $tratta
     * @return array{0: ?string, 1: ?string}
     */
    public function riconsegna(?array $utente, string $codice, string $km, array $tratta = []): array
    {
        $p = $this->perCodice($codice);
        if ($p === null || !$this->puoOperare($utente, $p)) {
            return ['Questa prenotazione non è tua.', null];
        }
        if (!$this->haRitiro($p)) {
            return ['Per questo mezzo non si segnano ritiro e riconsegna.', null];
        }
        if (!empty($p['riconsegnata_il'])) {
            return ['Il mezzo è già stato riconsegnato.', null];
        }
        if (!$this->puoRiconsegnare($p)) {
            return [$this->punto($p) === 'in_approvazione' ? 'La prenotazione deve prima essere approvata.' : 'Per questa prenotazione non si può segnare la riconsegna.', null];
        }
        $km = trim($km);
        if ($km === '' || preg_match('/^\d{1,7}$/', $km) !== 1) {
            return ['Scrivi i km che leggi sul contachilometri (un numero intero).', null];
        }
        $kmInt = (int) $km;
        $conTratta = $this->chiedeTratta($p);
        $avvisi = [];
        $ultimi = $this->ultimiKm($p);
        if (!$conTratta && $ultimi !== null && $kmInt < $ultimi) {   // con la tratta l'avviso è quello dei km iniziali (leggiTratta): uno solo
            $avvisi[] = 'I km che hai scritto (' . number_format($kmInt, 0, ',', '.') . ') sono inferiori agli ultimi km noti del mezzo (' . number_format($ultimi, 0, ',', '.') . '): la riconsegna è registrata, ma controlla di aver letto bene il contachilometri.';
        }
        $ultimaTratta = $this->kmProposti($p);
        if ($ultimaTratta !== null && $ultimaTratta !== $kmInt) {
            $avvisi[] = 'I km della riconsegna (' . number_format($kmInt, 0, ',', '.') . ') non tornano con l\'ultima tratta del diario (' . number_format($ultimaTratta, 0, ',', '.') . '): la riconsegna è registrata, ma controlla i km.';
        }
        $adesso = $this->orologio->adesso()->getTimestamp();
        $fine = (int) strtotime((string) $p['fine']);
        $nuovaFine = null;
        if ($adesso < $fine) {
            $nuovaFine = $this->fineAnticipata($p, $adesso, $fine);
            if ($nuovaFine !== null) {
                $avvisi[] = 'Hai riconsegnato prima della fine prenotata: il mezzo torna libero dalle ' . date('H:i \d\e\l d/m/Y', (int) strtotime($nuovaFine)) . '.';
            }
        }
        if (!$conTratta) {
            if (!$this->risorse->segnaRiconsegna((int) $p['id'], date('Y-m-d H:i:s', $adesso), $kmInt, $nuovaFine)) {
                return ['La riconsegna è già stata segnata.', null];
            }

            return [null, $avvisi ? implode(' ', $avvisi) : null];
        }

        // D2: prima la tratta (i suoi km iniziali si confrontano con gli ultimi noti SENZA questa riconsegna), poi la riconsegna; un errore annulla tutte e due
        $viaggio = array_merge($p, ['riconsegnata_il' => date('Y-m-d H:i:s', $adesso)]);   // il giorno della riconsegna è dentro il viaggio
        try {
            $avvisoTratta = $this->diario->transazione(function () use ($viaggio, $utente, $tratta, $km, $kmInt, $adesso, $nuovaFine): ?string {
                [$errore, $avviso] = $this->diarioBordo->aggiungiTratta($viaggio, $utente, $this->campiTratta($viaggio, $tratta, $km, $adesso));
                if ($errore !== null) {
                    throw new \DomainException($errore);
                }
                if (!$this->risorse->segnaRiconsegna((int) $viaggio['id'], date('Y-m-d H:i:s', $adesso), $kmInt, $nuovaFine)) {
                    throw new \DomainException('La riconsegna è già stata segnata.');
                }

                return $avviso;
            });
        } catch (\DomainException $e) {
            return [$e->getMessage(), null];
        }
        if ($avvisoTratta !== null) {
            array_unshift($avvisi, $avvisoTratta);
        }

        return [null, $avvisi ? implode(' ', $avvisi) : null];
    }

    /**
     * Chi ha prenotato, come nome del conducente («Nome Cognome»; senza nome, l'email): è quello proposto in «Chi guidava» e quello che vale se il campo è vuoto (D3).
     *
     * @param array<string, mixed> $p
     */
    public function conducentePrenotazione(array $p): string
    {
        $chi = trim((string) ($p['nome'] ?? '') . ' ' . (string) ($p['cognome'] ?? ''));

        return $chi !== '' ? $chi : (string) ($p['email'] ?? '');
    }

    /**
     * I campi della tratta scritta con la riconsegna, nella forma di ServizioDiarioBordo::leggiTratta: data = il giorno della riconsegna (dentro il viaggio), chi
     * guida = «Chi guidava» del modulo (t_conducente) o, se è vuoto, chi HA PRENOTATO (non chi riconsegna: può essere il referente), km finali = quelli della
     * riconsegna; luoghi, km iniziali, litri e note dal modulo. Le ore restano vuote (sono facoltative).
     *
     * @param array<string, mixed> $viaggio
     * @param array<string, mixed> $tratta
     * @return array<string, string>
     */
    private function campiTratta(array $viaggio, array $tratta, string $km, int $adesso): array
    {
        [$dal, $al] = ServizioDiarioBordo::giorniDelViaggio($viaggio);
        $oggi = date('Y-m-d', $adesso);
        $v = static fn (string $k): string => trim((string) ($tratta['t_' . $k] ?? ''));

        return [
            't_data' => $oggi < $dal ? $dal : ($oggi > $al ? $al : $oggi),
            't_conducente' => $v('conducente') !== '' ? $v('conducente') : $this->conducentePrenotazione($viaggio),
            't_partenza_luogo' => $v('partenza_luogo'), 't_arrivo_luogo' => $v('arrivo_luogo'),
            't_km_iniziali' => $v('km_iniziali'), 't_km_finali' => $km,
            't_litri' => $v('litri'), 't_note' => $v('note'),
        ];
    }

    /**
     * La nuova fine di una prenotazione riconsegnata in anticipo: l'ora di riconsegna arrotondata allo slot successivo (a passi di durata_slot dalla mezzanotte), mai
     * prima di un slot dopo l'inizio e mai dopo la fine prenotata (se l'arrotondamento la raggiunge, la fine non cambia: null).
     *
     * @param array<string, mixed> $p
     * @return string|null «Y-m-d H:i:s» o null se la fine resta com'è
     */
    private function fineAnticipata(array $p, int $adesso, int $fine): ?string
    {
        $durata = max(5, (int) ($p['risorsa_riga']['durata_slot'] ?? 30)) * 60;
        $mezzanotte = (int) strtotime(date('Y-m-d', $adesso) . ' 00:00:00');
        $nuova = $mezzanotte + (int) (ceil(($adesso - $mezzanotte) / $durata) * $durata);
        if ($nuova <= $adesso) {
            $nuova += $durata;
        }
        $nuova = max($nuova, (int) strtotime((string) $p['inizio']) + $durata);

        return $nuova < $fine ? date('Y-m-d H:i:s', $nuova) : null;
    }
}
