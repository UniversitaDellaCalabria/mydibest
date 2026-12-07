<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Orologio;
use App\Didattica\CampiModulo;
use App\Didattica\LetturaRisposte;
use App\Infrastructure\Documenti\TabellaEsportabile;

/**
 * Il diario di bordo di auto e mezzi, A TRATTE (v165). Ogni viaggio (prenotazione) ha una TESTATA (risorse_diario: i campi personalizzati che l'admin decide per la
 * risorsa, per esempio «segnalazioni e osservazioni», la verifica, e km e litri come somme) e una o più TRATTE (risorse_diario_tratte: data, conducente, partenza e
 * arrivo con le ore, km iniziali e finali, litri, note). Le tratte si scrivono nella scheda del viaggio (prenotazione_mezzo.php, PaginaMezzo); tutta la logica sta qui.
 *
 *  - Chi scrive: chi ha prenotato, un altro conducente indicato (email verificata) e chi gestisce la risorsa (PermessiRisorsa: referente, gestore dell'area, admin).
 *    Una tratta si modifica o si toglie finché il diario non è verificato dall'autore (inserita_da_id), e sempre da chi gestisce la risorsa; dopo la verifica anche
 *    aggiungere una tratta o cambiare i campi è di chi gestisce. Ogni modifica azzera la verifica. Verifica: solo chi gestisce la risorsa.
 *  - Controlli: km finali non inferiori agli iniziali e data dentro il viaggio (dall'inizio alla fine, o alla riconsegna se più tardi) BLOCCANO; km iniziali inferiori
 *    agli ultimi km noti del mezzo AVVISANO (la tratta si salva). Gli ultimi km noti sono i più recenti tra le tratte e le riconsegne (DiarioBordoRepository::ultimiKm).
 *  - Si propongono: data = oggi (se dentro il viaggio), conducente = chi scrive, km iniziali = i km finali dell'ultima tratta di QUESTO viaggio (se c'è), altrimenti gli ultimi km noti del mezzo.
 *  - Un viaggio conta come «compilato» con almeno una tratta (promemoria, blocco «compila prima il diario», viaggi senza diario).
 *  - Promemoria (D3, PromemoriaPrenotazioni): il primo 2 ore dopo la fine del viaggio, poi uno al giorno finché non c'è una tratta, al massimo
 *    DiarioBordoRepository::PROMEMORIA_MASSIMI; dal PROMEMORIA_COPIA_DAL-esimo anche a chi gestisce il mezzo. Il viaggio è anche in «Cose da fare» (DaFarePersona).
 *  - Registro del mezzo: tutte le tratte con totali e la stessa tabella da scaricare (tabellaRegistro: Excel, PDF, CSV).
 *  - Registro di tutti i mezzi dell'area con il diario acceso (D4, tabellaParcoAuto): le stesse righe con la colonna «Mezzo» e i totali per mezzo e generali.
 * I campi della testata sono quelli configurati dall'admin senza quelli che oggi sono tratte (i campi con un ruolo: data, conducente, ore, km, litri; e «Luogo di
 * partenza/arrivo»).
 */
final class ServizioDiarioBordo
{
    /** Da quale promemoria del diario (contando il primo come 1) la copia va anche a chi gestisce il mezzo (D3). */
    public const PROMEMORIA_COPIA_DAL = 3;

    /** Ruoli dei campi: chiave => nome mostrato nel pannello (restano per la migrazione dei diari di prima e per i campi rinominati). */
    public const RUOLI = ['data' => 'Data del viaggio', 'conducente' => 'Conducente', 'ora_partenza' => 'Ora di partenza', 'ora_arrivo' => 'Ora di arrivo',
        'km_iniziali' => 'Km iniziali', 'km_finali' => 'Km finali', 'litri' => 'Carburante (litri)'];

    /** Le colonne fisse del registro (una riga per tratta), le stesse per il registro del mezzo e per quello di tutto il parco. */
    private const COLONNE_REGISTRO = ['Data', 'Conducente', 'Partenza', 'Arrivo', 'Km iniziali', 'Km finali', 'Km percorsi', 'Litri', 'Note', 'Viaggio', 'Verificato'];

    /** Le etichette dei campi di partenza che ora sono colonne della tratta: nella testata non si chiedono due volte. */
    private const ETICHETTE_DELLA_TRATTA = ['luogo di partenza', 'luogo di arrivo'];

    /**
     * I campi di partenza della TESTATA del diario: data, conducente, luoghi, ore, km e litri sono ora le colonne di ogni tratta (risorse_diario_tratte), qui resta quello
     * che riguarda tutto il viaggio. I diari già configurati dall'admin non si toccano. I vecchi campi del modulo cartaceo (per leggere i diari scritti prima delle tratte)
     * sono in MigrazioneDiariInTratte::CAMPI_DI_PRIMA.
     */
    public const PREDEFINITO = [
        'campi' => [
            ['etichetta' => 'Segnalazioni e osservazioni', 'tipo' => 'textarea', 'obbligatorio' => false],
        ],
        'ruoli' => [],
    ];

    public function __construct(
        private DiarioBordoRepository $diario,
        private RisorsaRepository $risorse,
        private LetturaRisposte $lettura,
        private PermessiRisorsa $permessi,
        private Orologio $orologio
    ) {
    }

    /**
     * I campi e i ruoli del diario della risorsa (quelli di partenza se l'admin non li ha cambiati).
     *
     * @param array<string, mixed> $risorsa
     * @return array{campi: list<array<string, mixed>>, ruoli: array<string, string>}
     */
    public function configurazione(array $risorsa): array
    {
        $j = json_decode((string) ($risorsa['diario_json'] ?? ''), true);

        return is_array($j) && !empty($j['campi']) ? ['campi' => $j['campi'], 'ruoli' => (array) ($j['ruoli'] ?? [])] : self::PREDEFINITO;
    }

    /**
     * I campi normalizzati (nome «cN», opzioni…) con il ruolo di ognuno (nome del campo => ruolo).
     *
     * @param array<string, mixed> $risorsa
     * @return array{0: list<array<string, mixed>>, 1: array<string, string>}
     */
    public function campi(array $risorsa): array
    {
        $conf = $this->configurazione($risorsa);
        $campi = CampiModulo::da((string) json_encode($conf['campi'], JSON_UNESCAPED_UNICODE));
        $perEtichetta = [];
        foreach ($campi as $c) {
            $perEtichetta[mb_strtolower($c['etichetta'])] = $c['nome'];
        }
        $ruoli = [];
        foreach ($conf['ruoli'] as $ruolo => $etichetta) {
            if (isset(self::RUOLI[$ruolo]) && isset($perEtichetta[mb_strtolower((string) $etichetta)])) {
                $ruoli[$perEtichetta[mb_strtolower((string) $etichetta)]] = (string) $ruolo;
            }
        }

        return [$campi, $ruoli];
    }

    /**
     * Salva la configurazione dal modulo del pannello («Diario di bordo e ritiro»): i due interruttori del mezzo (diario_attivo = diario obbligatorio, ritiro_riconsegna;
     * v170: il vecchio «blocca le nuove prenotazioni» non c'è più, il blocco vale sempre con il diario acceso) e i campi (righe c_etichetta[], c_tipo[], c_opzioni[],
     * c_obbl[], c_aiuto[]) con i ruoli (ruolo_<chiave> = etichetta del campo). Senza campi valgono quelli di partenza.
     *
     * @param array<string, mixed> $post
     */
    public function salvaConfigurazione(int $risorsaId, array $post, ServizioCampiRisorsa $campiSvc): void
    {
        $campi = json_decode((string) $campiSvc->jsonDaForm($post), true) ?: [];
        $json = null;
        if ($campi) {
            $etichette = array_column($campi, 'etichetta');
            $ruoli = [];
            foreach (array_keys(self::RUOLI) as $ruolo) {
                $e = (string) ($post['ruolo_' . $ruolo] ?? '');
                if ($e !== '' && in_array($e, $etichette, true)) {
                    $ruoli[$ruolo] = $e;
                }
            }
            $json = (string) json_encode(['campi' => $campi, 'ruoli' => $ruoli], JSON_UNESCAPED_UNICODE);
        }
        $this->risorse->impostaDiario($risorsaId, !empty($post['diario_attivo']), $json);
        $this->risorse->impostaInterruttoriMezzo($risorsaId, !empty($post['diario_attivo']), !empty($post['ritiro_riconsegna']));
    }

    /**
     * Gli altri conducenti indicati da chi prenota (campo «conducenti[]»): ogni nome si riconosce nell'anagrafe se è uno solo, altrimenti resta scritto.
     * Ritorna il JSON [{nome, persona_id, email}] o null.
     *
     * @param array<string, mixed> $post
     */
    public function coConducentiDaForm(array $post): ?string
    {
        $out = [];
        foreach ((array) ($post['conducenti'] ?? []) as $nome) {
            $nome = mb_substr(trim((string) $nome), 0, 150);
            if ($nome === '' || count($out) >= 5) {
                continue;
            }
            $p = $this->diario->personaPerNome($nome);
            $email = $p && filter_var($p['email'] ?? '', FILTER_VALIDATE_EMAIL) ? strtolower((string) $p['email']) : '';
            $out[] = ['nome' => $p ? trim($p['cognome'] . ' ' . $p['nome']) : $nome, 'persona_id' => $p['id'] ?? null, 'email' => $email];
        }

        return $out ? (string) json_encode($out, JSON_UNESCAPED_UNICODE) : null;
    }

    public function impostaCoConducenti(int $prenotazioneId, ?string $json): void
    {
        $this->diario->impostaCoConducenti($prenotazioneId, $json);
    }

    /** @return list<string> nominativi del personale, per il suggerimento dei co-conducenti */
    public function nominativi(): array
    {
        return $this->diario->nominativiPersonale();
    }

    /** @return list<array{nome: string, persona_id: ?string, email: string}> */
    public static function coConducenti(array $prenotazione): array
    {
        return array_values(array_filter((array) json_decode((string) ($prenotazione['co_conducenti_json'] ?? ''), true), 'is_array'));
    }

    /**
     * L'utente può scrivere nel diario del viaggio: chi ha prenotato, un altro conducente indicato (per email verificata) o chi gestisce la risorsa (referente,
     * gestore dell'area, amministratore).
     *
     * @param array<string, mixed> $prenotazione
     * @param array<string, mixed>|null $utente
     */
    public function puoCompilare(array $prenotazione, ?array $utente): bool
    {
        if (!$utente || empty($utente['id'])) {
            return false;
        }
        if ((int) ($prenotazione['utente_id'] ?? 0) === (int) $utente['id']) {
            return true;
        }
        $email = (string) \App\Auth\UtenteRepository::emailVerificata($utente);   // un'email scelta a mano e non confermata non vale
        if ($email !== '') {
            foreach (self::coConducenti($prenotazione) as $c) {
                if (($c['email'] ?? '') === $email) {
                    return true;
                }
            }
        }

        return $this->eResponsabile($prenotazione, $utente);
    }

    /**
     * L'utente gestisce la risorsa del viaggio (PermessiRisorsa): può verificare il diario e cambiare le tratte di tutti.
     *
     * @param array<string, mixed> $prenotazione
     * @param array<string, mixed>|null $utente
     */
    public function eResponsabile(array $prenotazione, ?array $utente): bool
    {
        if (!$utente || empty($utente['id']) || (int) ($prenotazione['risorsa_id'] ?? 0) <= 0) {
            return false;
        }
        $paginaId = (int) ($prenotazione['pagina_id'] ?? 0);
        if ($paginaId <= 0) {
            $paginaId = (int) ($this->risorse->perId((int) $prenotazione['risorsa_id'])['pagina_id'] ?? 0);
        }

        return $this->permessi->puoGestire($utente, ['id' => (int) $prenotazione['risorsa_id'], 'pagina_id' => $paginaId]);
    }

    /** @return array<string, mixed>|null la testata del viaggio */
    public function diarioDi(int $prenotazioneId): ?array
    {
        return $this->diario->perPrenotazione($prenotazioneId);
    }

    /** @return list<array<string, mixed>> le tratte del viaggio, nell'ordine in cui si fanno */
    public function tratte(int $prenotazioneId): array
    {
        return $this->diario->tratte($prenotazioneId);
    }

    /**
     * I campi della testata: quelli configurati per la risorsa tranne quelli che oggi sono le colonne della tratta (con un ruolo, o «Luogo di partenza/arrivo»).
     *
     * @param array<string, mixed> $risorsa
     * @return list<array<string, mixed>>
     */
    public function campiTestata(array $risorsa): array
    {
        [$campi, $ruoli] = $this->campi($risorsa);

        return array_values(array_filter($campi, static fn (array $c): bool => !isset($ruoli[$c['nome']]) && !in_array(mb_strtolower(trim((string) $c['etichetta'])), self::ETICHETTE_DELLA_TRATTA, true)));
    }

    /**
     * Le risposte salvate nella testata (nome del campo => valore), per rimostrarle nel modulo.
     *
     * @param array<string, mixed> $risorsa
     * @return array<string, string>
     */
    public function valoriTestata(array $risorsa, int $prenotazioneId): array
    {
        $v = [];
        $d = $this->diario->perPrenotazione($prenotazioneId);
        if ($d === null) {
            return $v;
        }
        [$campi] = $this->campi($risorsa);
        foreach (json_decode((string) ($d['valori_json'] ?? ''), true) ?: [] as $r) {
            foreach ($campi as $c) {
                if (is_array($r) && mb_strtolower($c['etichetta']) === mb_strtolower((string) ($r['etichetta'] ?? ''))) {
                    $v[$c['nome']] = is_array($r['valore'] ?? '') ? implode(', ', $r['valore']) : (string) ($r['valore'] ?? '');
                }
            }
        }

        return $v;
    }

    /**
     * Gli ultimi km noti del mezzo (i più recenti tra le tratte e le riconsegne), null se non se ne sa nessuno. Con $prenotazione si lascia fuori quel viaggio.
     */
    public function ultimiKm(int $risorsaId, ?int $escludiPrenotazione = null, ?int $escludiTratta = null): ?int
    {
        return $this->diario->ultimiKm($risorsaId, $escludiPrenotazione, $escludiTratta);
    }

    /**
     * Da quale a quale giorno si può scrivere una tratta del viaggio: dal giorno d'inizio al giorno di fine, o a quello della riconsegna se è più tardi.
     *
     * @param array<string, mixed> $prenotazione
     * @return array{0: string, 1: string} «Y-m-d» e «Y-m-d»
     */
    public static function giorniDelViaggio(array $prenotazione): array
    {
        $dal = date('Y-m-d', (int) strtotime((string) $prenotazione['inizio']));
        $al = date('Y-m-d', (int) strtotime((string) $prenotazione['fine']));
        if (!empty($prenotazione['riconsegnata_il'])) {
            $al = max($al, date('Y-m-d', (int) strtotime((string) $prenotazione['riconsegnata_il'])));
        }

        return [$dal, max($dal, $al)];
    }

    /**
     * I valori di partenza del modulo «Aggiungi una tratta»: data = oggi se è dentro il viaggio (altrimenti il giorno più vicino), conducente = chi scrive, km
     * iniziali = i km finali dell'ultima tratta di questo viaggio se ce n'è una (con i km), altrimenti gli ultimi km noti del mezzo (di altri viaggi e riconsegne).
     *
     * @param array<string, mixed> $prenotazione
     * @param array<string, mixed>|null $utente
     * @return array{data: string, conducente: string, km_iniziali: string}
     */
    public function proposta(array $prenotazione, ?array $utente): array
    {
        [$dal, $al] = self::giorniDelViaggio($prenotazione);
        $oggi = $this->orologio->adesso()->format('Y-m-d');
        $propria = isset($prenotazione['id']) ? $this->diario->ultimaTratta((int) $prenotazione['id']) : null;
        $km = $propria !== null && ($propria['km_finali'] ?? '') !== '' ? (int) $propria['km_finali'] : $this->diario->ultimiKm((int) $prenotazione['risorsa_id']);

        return [
            'data' => $oggi < $dal ? $dal : ($oggi > $al ? $al : $oggi),
            'conducente' => trim((string) ($utente['nome'] ?? '') . ' ' . (string) ($utente['cognome'] ?? '')),
            'km_iniziali' => $km !== null ? (string) $km : '',
        ];
    }

    /**
     * Legge e controlla una tratta dal modulo (campi t_data, t_conducente, t_partenza_luogo, t_partenza_ora, t_arrivo_luogo, t_arrivo_ora, t_km_iniziali, t_km_finali,
     * t_litri, t_note). Ritorna [dati, errore, avviso]: con un errore i dati sono null (niente si salva); l'avviso accompagna una tratta valida.
     *
     * @param array<string, mixed> $prenotazione
     * @param array<string, mixed> $post
     * @return array{0: ?array<string, mixed>, 1: ?string, 2: ?string}
     */
    public function leggiTratta(array $prenotazione, array $post, ?int $escludiTratta = null): array
    {
        $t = static fn (string $k): string => trim((string) ($post['t_' . $k] ?? ''));
        $data = $t('data');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) !== 1 || date('Y-m-d', (int) strtotime($data)) !== $data) {
            return [null, 'Scrivi la data della tratta.', null];
        }
        [$dal, $al] = self::giorniDelViaggio($prenotazione);
        if ($data < $dal || $data > $al) {
            return [null, 'La data della tratta (' . date('d/m/Y', (int) strtotime($data)) . ') è fuori dal viaggio: il viaggio va dal ' . date('d/m/Y', (int) strtotime($dal)) . ' al ' . date('d/m/Y', (int) strtotime($al)) . '.', null];
        }
        $conducente = mb_substr($t('conducente'), 0, 200);
        if ($conducente === '') {
            return [null, 'Scrivi chi guida.', null];
        }
        $partenza = mb_substr($t('partenza_luogo'), 0, 200);
        $arrivo = mb_substr($t('arrivo_luogo'), 0, 200);
        if ($partenza === '' || $arrivo === '') {
            return [null, 'Scrivi il luogo di partenza e quello di arrivo.', null];
        }
        $ora = static fn (string $v): string|false|null => $v === '' ? null : (preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $v) === 1 ? substr($v . ':00', 0, 8) : false);
        $oraP = $ora($t('partenza_ora'));
        $oraA = $ora($t('arrivo_ora'));
        if ($oraP === false || $oraA === false) {
            return [null, 'Le ore si scrivono come 08:30.', null];
        }
        $km = static fn (string $v): int|false|null => $v === '' ? null : (preg_match('/^\d{1,7}$/', $v) === 1 ? (int) $v : false);
        $kmi = $km($t('km_iniziali'));
        $kmf = $km($t('km_finali'));
        if ($kmi === false || $kmf === false) {
            return [null, 'I km si scrivono come numero intero, come li leggi sul contachilometri.', null];
        }
        if ($kmi === null || $kmf === null) {
            return [null, 'Scrivi i km iniziali e i km finali del contachilometri.', null];
        }
        if ($kmf < $kmi) {
            return [null, 'I km finali (' . number_format($kmf, 0, ',', '.') . ') non possono essere inferiori ai km iniziali (' . number_format($kmi, 0, ',', '.') . ').', null];
        }
        $litriTesto = str_replace(',', '.', $t('litri'));
        if ($litriTesto !== '' && (!is_numeric($litriTesto) || (float) $litriTesto < 0 || (float) $litriTesto > 9999)) {
            return [null, 'I litri si scrivono come numero (per esempio 12,5).', null];
        }
        $avviso = null;
        $ultimi = $this->diario->ultimiKm((int) $prenotazione['risorsa_id'], null, $escludiTratta);
        if ($ultimi !== null && $kmi < $ultimi) {
            $avviso = 'I km iniziali (' . number_format($kmi, 0, ',', '.') . ') sono inferiori agli ultimi km noti del mezzo (' . number_format($ultimi, 0, ',', '.') . '): la tratta è salvata, ma controlla il contachilometri.';
        }

        return [[
            'data' => $data, 'conducente' => $conducente, 'partenza_luogo' => $partenza, 'partenza_ora' => $oraP, 'arrivo_luogo' => $arrivo, 'arrivo_ora' => $oraA,
            'km_iniziali' => $kmi, 'km_finali' => $kmf, 'litri' => $litriTesto === '' ? null : round((float) $litriTesto, 2), 'note' => mb_substr($t('note'), 0, 500),
        ], null, $avviso];
    }

    /**
     * Aggiunge una tratta al viaggio. Ritorna [errore, avviso]: con un errore non si è salvato niente; l'avviso (km sotto agli ultimi noti) accompagna una tratta
     * salvata. Il diario di un viaggio già verificato lo cambia solo chi gestisce la risorsa.
     *
     * @param array<string, mixed> $prenotazione
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $post
     * @return array{0: ?string, 1: ?string}
     */
    public function aggiungiTratta(array $prenotazione, ?array $utente, array $post): array
    {
        $errore = $this->puoScrivere($prenotazione, $utente);
        if ($errore !== null) {
            return [$errore, null];
        }
        [$dati, $errore, $avviso] = $this->leggiTratta($prenotazione, $post);
        if ($dati === null) {
            return [$errore, null];
        }
        $chi = trim((string) ($utente['nome'] ?? '') . ' ' . (string) ($utente['cognome'] ?? ''));
        $testata = $this->diario->assicuraTestata((int) $prenotazione['risorsa_id'], (int) $prenotazione['id'], $chi);
        $this->diario->inserisciTratta($dati + [
            'diario_id' => (int) $testata['id'], 'prenotazione_id' => (int) $prenotazione['id'], 'risorsa_id' => (int) $prenotazione['risorsa_id'],
            'inserita_da' => mb_substr($chi, 0, 200), 'inserita_da_id' => (int) $utente['id'],
        ]);
        $this->diario->ricalcola((int) $testata['id']);

        return [null, $avviso];
    }

    /**
     * Cambia una tratta del viaggio (chi l'ha scritta finché il diario non è verificato; chi gestisce la risorsa sempre). Ritorna [errore, avviso].
     *
     * @param array<string, mixed> $prenotazione
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $post
     * @return array{0: ?string, 1: ?string}
     */
    public function modificaTratta(array $prenotazione, ?array $utente, int $trattaId, array $post): array
    {
        $tratta = $this->trattaDelViaggio($prenotazione, $trattaId);
        if ($tratta === null) {
            return ['Questa tratta non c\'è più.', null];
        }
        $errore = $this->puoCambiare($prenotazione, $utente, $tratta);
        if ($errore !== null) {
            return [$errore, null];
        }
        [$dati, $errore, $avviso] = $this->leggiTratta($prenotazione, $post, $trattaId);
        if ($dati === null) {
            return [$errore, null];
        }
        $this->diario->aggiornaTratta($trattaId, $dati);
        $this->diario->ricalcola((int) $tratta['diario_id']);

        return [null, $avviso];
    }

    /**
     * Toglie una tratta dal viaggio (stesse regole di modificaTratta). Ritorna l'errore, null se tolta.
     *
     * @param array<string, mixed> $prenotazione
     * @param array<string, mixed>|null $utente
     */
    public function eliminaTratta(array $prenotazione, ?array $utente, int $trattaId): ?string
    {
        $tratta = $this->trattaDelViaggio($prenotazione, $trattaId);
        if ($tratta === null) {
            return 'Questa tratta non c\'è più.';
        }
        $errore = $this->puoCambiare($prenotazione, $utente, $tratta);
        if ($errore !== null) {
            return $errore;
        }
        $this->diario->eliminaTratta($trattaId);
        $this->diario->ricalcola((int) $tratta['diario_id']);

        return null;
    }

    /** L'utente può cambiare questa tratta? (la sua, finché non è verificato; di chi gestisce la risorsa, sempre). Il motivo del no, null se sì. */
    public function puoCambiare(array $prenotazione, ?array $utente, array $tratta): ?string
    {
        if (!$this->puoCompilare($prenotazione, $utente)) {
            return 'Non puoi cambiare il diario di questo viaggio.';
        }
        if ($this->eResponsabile($prenotazione, $utente)) {
            return null;
        }
        if ($this->verificato((int) $prenotazione['id'])) {
            return 'Il diario è già stato verificato: per cambiarlo scrivi a chi gestisce il mezzo.';
        }

        return (int) ($tratta['inserita_da_id'] ?? 0) === (int) $utente['id'] && (int) $utente['id'] > 0
            ? null
            : 'Puoi cambiare solo le tratte che hai scritto tu.';
    }

    /** @return array<string, mixed>|null la tratta, solo se è di questo viaggio */
    private function trattaDelViaggio(array $prenotazione, int $trattaId): ?array
    {
        $t = $trattaId > 0 ? $this->diario->tratta($trattaId) : null;

        return $t !== null && (int) $t['prenotazione_id'] === (int) $prenotazione['id'] ? $t : null;
    }

    /** Il diario del viaggio è già verificato da chi gestisce la risorsa? */
    public function verificato(int $prenotazioneId): bool
    {
        $d = $this->diario->perPrenotazione($prenotazioneId);

        return $d !== null && !empty($d['verificato_il']);
    }

    /** Il motivo per cui l'utente non può scrivere nel diario del viaggio (non è suo, la risorsa non ha il diario, è già verificato), null se può. */
    private function puoScrivere(array $prenotazione, ?array $utente): ?string
    {
        $r = $this->risorse->perId((int) $prenotazione['risorsa_id']);
        if (!$r || !(int) $r['diario_attivo']) {
            return 'Questa risorsa non ha il diario di bordo.';
        }
        if (!$this->puoCompilare($prenotazione, $utente)) {
            return 'Non puoi scrivere nel diario di questo viaggio.';
        }
        if (!$this->eResponsabile($prenotazione, $utente) && $this->verificato((int) $prenotazione['id'])) {
            return 'Il diario è già stato verificato: per cambiarlo scrivi a chi gestisce il mezzo.';
        }

        return null;
    }

    /**
     * Salva le risposte ai campi personalizzati della testata (POST campo_cN), quelli di campiTestata(). Ritorna l'errore, null se salvato.
     *
     * @param array<string, mixed> $prenotazione
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $post
     */
    public function salva(array $prenotazione, ?array $utente, array $post): ?string
    {
        $errore = $this->puoScrivere($prenotazione, $utente);
        if ($errore !== null) {
            return $errore;
        }
        $r = $this->risorse->perId((int) $prenotazione['risorsa_id']);
        $campi = $this->campiTestata((array) $r);
        if ($campi === []) {
            return 'Questo diario non ha altri campi da compilare.';
        }
        [$risposte, $errori] = $this->lettura->leggi($campi, $post, [], false);
        if ($errori) {
            return implode(' ', $errori);
        }
        $this->diario->salvaValori((int) $r['id'], (int) $prenotazione['id'], (string) json_encode($risposte, JSON_UNESCAPED_UNICODE), trim((string) ($utente['nome'] ?? '') . ' ' . (string) ($utente['cognome'] ?? '')));

        return null;
    }

    /**
     * Verifica il diario del viaggio: solo chi gestisce la risorsa (anche il gestore dell'area), e solo se c'è almeno una tratta.
     *
     * @param array<string, mixed> $prenotazione
     * @param array<string, mixed>|null $utente
     */
    public function verifica(array $prenotazione, ?array $utente): ?string
    {
        if (!$this->eResponsabile($prenotazione, $utente)) {
            return 'Solo chi gestisce la risorsa può verificare un diario compilato.';
        }
        $d = $this->diario->perPrenotazione((int) $prenotazione['id']);
        if ($d === null || $this->diario->tratte((int) $prenotazione['id']) === []) {
            return 'Non c\'è ancora nessuna tratta da verificare.';
        }
        $this->diario->verifica((int) $d['id'], trim(($utente['nome'] ?? '') . ' ' . ($utente['cognome'] ?? '')));

        return null;
    }

    /**
     * Prenotazioni concluse senza nessuna tratta di cui l'utente è responsabile come prenotatore o co-conducente.
     *
     * @param array<string, mixed>|null $utente
     * @return list<array<string, string|null>>
     */
    public function daCompilare(?array $utente): array
    {
        return $utente && !empty($utente['id']) ? $this->diario->senzaDiario((int) $utente['id'], \App\Auth\UtenteRepository::emailVerificata($utente)) : [];
    }

    /** @return list<array<string, string|null>> prenotazioni concluse della risorsa senza nessuna tratta (per chi gestisce la risorsa) */
    public function mancanti(int $risorsaId): array
    {
        return $this->diario->senzaDiario(null, null, $risorsaId);
    }

    // ───────────────────────────── Registro del mezzo ─────────────────────────────

    /**
     * Il periodo di partenza del registro: il mese in corso (dal primo all'ultimo giorno).
     *
     * @return array{0: string, 1: string}
     */
    public function meseCorrente(): array
    {
        $oggi = $this->orologio->adesso();

        return [$oggi->format('Y-m-01'), $oggi->format('Y-m-t')];
    }

    /**
     * Il registro del mezzo: le tratte del periodo (per data della tratta) con i totali.
     *
     * @return array{righe: list<array<string, string|null>>, totali: array{viaggi: int, tratte: int, km: int, litri: float}}
     */
    public function registro(int $risorsaId, ?string $dal = null, ?string $al = null): array
    {
        return ['righe' => $this->diario->registro($risorsaId, $dal, $al), 'totali' => $this->diario->totali($risorsaId, $dal, $al)];
    }

    /**
     * La tabella del registro, UNA sola per «Gestisci la risorsa», il pannello e «Le mie risorse» (Excel, PDF, CSV): una riga per tratta (data, conducente, partenza e
     * arrivo con le ore, km iniziali, finali e percorsi, litri, note, codice del viaggio, verificato da), una colonna per ogni campo della testata (per esempio le
     * segnalazioni) e in fondo la riga dei totali.
     *
     * @param array<string, mixed> $risorsa
     */
    public function tabellaRegistro(array $risorsa, ?string $dal = null, ?string $al = null): TabellaEsportabile
    {
        $reg = $this->registro((int) $risorsa['id'], $dal, $al);
        $campi = $this->campiTestata($risorsa);
        $righe = $this->righeRegistro($reg['righe'], $campi);
        $righe[] = $this->rigaTotale(['Totale'], $reg['totali'], count($campi));

        return new TabellaEsportabile(
            'Registro del mezzo: ' . (string) $risorsa['nome'],
            array_merge(self::COLONNE_REGISTRO, array_map(static fn (array $c): string => (string) $c['etichetta'], $campi)),
            $righe,
            $this->sottotitoloRegistro($dal, $al, $reg['totali']),
            [], 'A3'
        );
    }

    /**
     * Il registro di TUTTO il parco auto dell'area (D4): le tratte di tutti i mezzi dell'area con il diario acceso, anche quelli non più prenotabili, nel periodo.
     * Le colonne sono quelle di tabellaRegistro con «Mezzo» per prima; i campi della testata sono quelli di tutti i mezzi messi insieme (stessa etichetta =
     * stessa colonna; un mezzo che non ha quel campo lascia la cella vuota). Le righe sono in ordine di mezzo (come nel pannello) e poi di data; in fondo una
     * riga «Totale» per ogni mezzo (anche senza tratte nel periodo: 0 viaggi) e la riga del totale generale.
     */
    public function tabellaParcoAuto(int $paginaId, string $nomeArea, ?string $dal = null, ?string $al = null): TabellaEsportabile
    {
        $mezzi = array_values(array_filter($this->risorse->dellArea($paginaId), static fn (array $r): bool => (int) ($r['diario_attivo'] ?? 0) === 1));
        $campi = [];
        foreach ($mezzi as $m) {
            foreach ($this->campiTestata($m) as $c) {
                $campi[mb_strtolower((string) $c['etichetta'])] ??= $c;
            }
        }
        $campi = array_values($campi);
        $righe = [];
        $totaliMezzi = [];
        $gen = ['viaggi' => 0, 'tratte' => 0, 'km' => 0, 'litri' => 0.0];
        foreach ($mezzi as $m) {
            $reg = $this->registro((int) $m['id'], $dal, $al);
            foreach ($this->righeRegistro($reg['righe'], $campi) as $r) {
                $righe[] = array_merge([(string) $m['nome']], $r);
            }
            $totaliMezzi[] = $this->rigaTotale([(string) $m['nome'], 'Totale'], $reg['totali'], count($campi));
            foreach ($gen as $k => $v) {
                $gen[$k] = $v + $reg['totali'][$k];
            }
        }
        $gen['litri'] = round($gen['litri'], 2);
        $righe = array_merge($righe, $totaliMezzi, [$this->rigaTotale(['Tutti i mezzi', 'Totale'], $gen, count($campi))]);

        return new TabellaEsportabile(
            'Registro di tutti i mezzi: ' . $nomeArea,
            array_merge(['Mezzo'], self::COLONNE_REGISTRO, array_map(static fn (array $c): string => (string) $c['etichetta'], $campi)),
            $righe,
            count($mezzi) . (count($mezzi) === 1 ? ' mezzo' : ' mezzi') . ' con il diario · ' . $this->sottotitoloRegistro($dal, $al, $gen),
            [], 'A3'
        );
    }

    /**
     * Le righe del registro, una per tratta, nell'ordine di COLONNE_REGISTRO più una cella per ogni campo della testata (cercato per etichetta, senza badare alle maiuscole).
     *
     * @param list<array<string, string|null>> $tratte
     * @param list<array<string, mixed>>       $campi
     * @return list<list<string|int|float|null>>
     */
    private function righeRegistro(array $tratte, array $campi): array
    {
        $ora = static fn (?string $o): string => $o !== null && $o !== '' ? substr($o, 0, 5) : '';
        $righe = [];
        foreach ($tratte as $t) {
            $val = [];
            foreach (json_decode((string) ($t['valori_json'] ?? ''), true) ?: [] as $r) {
                if (is_array($r)) {
                    $val[mb_strtolower((string) ($r['etichetta'] ?? ''))] = is_array($r['valore'] ?? '') ? implode(', ', $r['valore']) : (string) ($r['valore'] ?? '');
                }
            }
            $perc = $t['km_iniziali'] !== null && $t['km_finali'] !== null ? (int) $t['km_finali'] - (int) $t['km_iniziali'] : '';
            $riga = [
                date('d/m/Y', (int) strtotime((string) $t['data'])), $t['conducente'], trim($t['partenza_luogo'] . ' ' . $ora($t['partenza_ora'])), trim($t['arrivo_luogo'] . ' ' . $ora($t['arrivo_ora'])),
                $t['km_iniziali'] !== null ? (int) $t['km_iniziali'] : '', $t['km_finali'] !== null ? (int) $t['km_finali'] : '', $perc, $t['litri'] !== null ? (float) $t['litri'] : '',
                $t['note'], $t['codice'], !empty($t['verificato_il']) ? 'Sì, ' . $t['verificato_da'] : 'No',
            ];
            foreach ($campi as $c) {
                $riga[] = $val[mb_strtolower((string) $c['etichetta'])] ?? '';
            }
            $righe[] = $riga;
        }

        return $righe;
    }

    /**
     * Una riga dei totali: $prima sono le celle iniziali (per il mezzo: «Totale»; per il parco: il nome del mezzo e «Totale»), poi viaggi e tratte nella colonna
     * del conducente, km sotto «Km percorsi» e litri sotto «Litri».
     *
     * @param list<string>                                           $prima
     * @param array{viaggi: int, tratte: int, km: int, litri: float} $tot
     * @return list<string|int|float>
     */
    private function rigaTotale(array $prima, array $tot, int $campi): array
    {
        return array_merge($prima, [self::viaggiETratte($tot), '', '', '', '', $tot['km'], $tot['litri'], '', '', ''], array_fill(0, $campi, ''));
    }

    /** @param array{viaggi: int, tratte: int, km: int, litri: float} $tot «1 viaggio · 3 tratte», al singolare quando è uno */
    private static function viaggiETratte(array $tot): string
    {
        return $tot['viaggi'] . ($tot['viaggi'] === 1 ? ' viaggio' : ' viaggi') . ' · ' . $tot['tratte'] . ($tot['tratte'] === 1 ? ' tratta' : ' tratte');
    }

    /** @param array{viaggi: int, tratte: int, km: int, litri: float} $tot */
    private function sottotitoloRegistro(?string $dal, ?string $al, array $tot): string
    {
        $periodo = $dal || $al ? ($dal ? 'dal ' . date('d/m/Y', (int) strtotime($dal)) : '') . ($dal && $al ? ' ' : '') . ($al ? 'al ' . date('d/m/Y', (int) strtotime($al)) : '') : 'tutto il periodo';

        return $periodo . ' · ' . self::viaggiETratte($tot) . ' · ' . $tot['km'] . ' km · ' . number_format($tot['litri'], 1, ',', '.') . ' litri · stampato il ' . $this->orologio->adesso()->format('d/m/Y');
    }
}
