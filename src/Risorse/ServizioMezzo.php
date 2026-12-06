<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Auth\UtenteRepository;
use App\Core\Orologio;

/**
 * Ritiro e riconsegna di un mezzo prenotato «dal… al…» (risorsa con modalita = 'periodo'), come il check-in e il check-out di LibreBooking. Tutta la logica sta
 * qui: la pagina (prenotazione_mezzo.php) legge, chiama e mostra. La stessa pagina è la scheda del viaggio di ogni prenotazione di una risorsa con il diario di
 * bordo acceso (anche a orario): perCodice la trova anche per quelle, ma ritiro e riconsegna restano solo dei mezzi «dal… al…».
 *
 *  - Chi può: chi ha prenotato, un altro conducente indicato nella prenotazione (per email verificata) e chi gestisce la risorsa (PermessiRisorsa). Chiunque
 *    altro è rifiutato, anche con un POST fatto a mano.
 *  - «Ho ritirato il mezzo»: da 1 ora prima dell'inizio, solo per una prenotazione confermata (non da approvare) e una volta sola.
 *  - «Ho riconsegnato il mezzo»: con i km letti al contachilometri (un numero intero). Se i km sono inferiori agli ultimi km noti del mezzo (l'ultima
 *    riconsegna e l'ultima riga del diario di bordo) è un AVVISO, non un blocco: la riconsegna si registra lo stesso. Se arriva PRIMA della fine
 *    prenotata, la fine diventa l'ora di riconsegna arrotondata allo slot successivo e la fine di prima resta in fine_originale: il mezzo torna libero.
 *  - «Da riconsegnare»: una prenotazione confermata finita da più di 2 ore (e da meno di 30 giorni) senza riconsegna: compare in «Cose da fare» e parte un'email
 *    al giorno a chi ha prenotato (PromemoriaPrenotazioni).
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
    ) {
    }

    /** @return array<string, mixed>|null la prenotazione (con risorsa e area) per codice, solo se è di un mezzo prenotato a periodo o di una risorsa con il diario di bordo */
    public function perCodice(string $codice): ?array
    {
        $p = $codice !== '' ? $this->risorse->prenotazione($codice) : null;
        if ($p === null) {
            return null;
        }
        $r = $this->risorse->perId((int) $p['risorsa_id']);

        return $r !== null && ((string) ($r['modalita'] ?? 'orario') === 'periodo' || (int) ($r['diario_attivo'] ?? 0) === 1) ? $p + ['risorsa_riga' => $r] : null;
    }

    /** La prenotazione è di un mezzo prenotato «dal… al…» (ha ritiro e riconsegna)? @param array<string, mixed> $p con risorsa_riga */
    public function eAPeriodo(array $p): bool
    {
        return (string) ($p['risorsa_riga']['modalita'] ?? 'orario') === 'periodo';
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
        if (!$this->eAPeriodo($p)) {
            return 'Per questa risorsa non c\'è il ritiro: si prende e si riporta nell\'orario prenotato.';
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
     *
     * @param array<string, mixed>|null $utente
     * @return array{0: ?string, 1: ?string}
     */
    public function riconsegna(?array $utente, string $codice, string $km): array
    {
        $p = $this->perCodice($codice);
        if ($p === null || !$this->puoOperare($utente, $p)) {
            return ['Questa prenotazione non è tua.', null];
        }
        if (!$this->eAPeriodo($p)) {
            return ['Per questa risorsa non c\'è la riconsegna: si prende e si riporta nell\'orario prenotato.', null];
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
        $avvisi = [];
        $ultimi = $this->ultimiKm($p);
        if ($ultimi !== null && $kmInt < $ultimi) {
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
        if (!$this->risorse->segnaRiconsegna((int) $p['id'], date('Y-m-d H:i:s', $adesso), $kmInt, $nuovaFine)) {
            return ['La riconsegna è già stata segnata.', null];
        }

        return [null, $avvisi ? implode(' ', $avvisi) : null];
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
