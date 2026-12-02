<?php

declare(strict_types=1);

namespace App\Tutorato;

use App\Core\Orologio;
use App\Core\Sito;
use App\Sistema\FileEnv;

/**
 * Tutorato dopo la firma della lettera di incarico: registro delle attività (il tutor segna giorno, ore e attività, il docente
 * responsabile approva o respinge), fine attività (il tutor dichiara concluse le attività, il docente conferma e il portale
 * prepara la «dichiarazione di fine attività» con le ore approvate; il docente la firma in PAdES e l'operatore la protocolla),
 * promemoria del cron (registro, ore da approvare, solleciti delle firme ferme) e conservazione dei dati.
 */
final class ServizioRegistroTutorato
{
    /** Giorni senza attività nel registro (o dalla firma del Direttore) dopo i quali il tutor riceve il promemoria automatico. */
    public const GIORNI_REGISTRO_FERMO = 7;

    private const CHIUSO = 'Il docente di questo insegnamento ha già confermato la fine delle attività: il suo registro è chiuso.';

    public function __construct(
        private IncaricoRepository $incarichi,
        private PartiIncaricoRepository $parti,
        private RegistroRepository $registro,
        private ServizioIncarichi $lettere,
        private DocumentiIncarico $documenti,
        private ArchivioIncarichi $archivio,
        private NotificheIncarichi $notifiche,
        private VerificaPdfFirmato $verifica,
        private Sito $sito,
        private Orologio $orologio,
        private FileEnv $env,
        private ?\App\Protocollo\FileProtocollato $protocollati = null
    ) {
    }

    /**
     * Righe del registro della lettera, in ordine di data.
     *
     * @return list<array<string, mixed>>
     */
    public function righe(int $id): array
    {
        return $this->registro->righe($id);
    }

    /**
     * Ore per stato: ['inviata' => …, 'approvata' => …, 'respinta' => …, 'totale' => inviate + approvate].
     *
     * @param list<array<string, mixed>> $righe
     * @return array<string, float>
     */
    public static function ore(array $righe): array
    {
        $o = ['inviata' => 0.0, 'approvata' => 0.0, 'respinta' => 0.0];
        foreach ($righe as $r) {
            $o[$r['stato']] = ($o[$r['stato']] ?? 0) + (float) $r['ore'];
        }

        return $o + ['totale' => $o['inviata'] + $o['approvata']];
    }

    /**
     * Il registro si compila dopo la firma del direttore e finché il docente non conferma la fine delle attività. Con più docenti resta aperto finché almeno
     * uno non ha confermato (per quali insegnamenti: apertoPerDocente()).
     *
     * @param array<string, mixed> $i
     */
    public static function aperto(array $i): bool
    {
        if (!in_array($i['stato'], ['firmata', 'protocollata'], true)) {
            return false;
        }
        if (in_array((string) $i['fine_stato'], ['', 'richiesta'], true)) {
            return true;
        }
        $docenti = (array) ($i['docenti'] ?? []);

        return (string) $i['fine_stato'] === 'da_firmare' && count($docenti) > 1
            && array_filter($docenti, static fn (array $dc): bool => in_array((string) ($dc['fine_stato'] ?? ''), ['', 'richiesta'], true)) !== [];
    }

    /**
     * Il registro degli insegnamenti di un docente è aperto: con un docente solo vale la lettera, con più docenti anche la sua conferma.
     *
     * @param array<string, mixed> $i
     * @param array<string, mixed> $docente una voce di ServizioIncarichi::docentiDellaLettera()
     */
    public static function apertoPerDocente(array $i, array $docente): bool
    {
        return self::aperto($i) && (count(ServizioIncarichi::docentiDellaLettera($i)) < 2 || in_array((string) ($docente['fine_stato'] ?? ''), ['', 'richiesta'], true));
    }

    /**
     * Il docente di cui si parla nella fine attività: quello con quell'id (tutorato_docenti; 0 = docente delle colonne); senza id il docente, solo se è uno.
     *
     * @param array<string, mixed> $i
     * @return array<string, mixed>|null
     */
    public static function docenteDellaFine(array $i, ?int $docenteId): ?array
    {
        $docenti = ServizioIncarichi::docentiDellaLettera($i);
        if ($docenteId === null) {
            return count($docenti) === 1 ? $docenti[0] : null;
        }
        foreach ($docenti as $dc) {
            if ((int) $dc['id'] === $docenteId) {
                return $dc;
            }
        }

        return null;
    }

    /**
     * I docenti a cui il tutor può ancora dire che le attività sono concluse (non avvisati e senza una dichiarazione avviata).
     *
     * @param array<string, mixed> $i
     * @return list<array<string, mixed>>
     */
    public static function daAvvisareDellaFine(array $i): array
    {
        $docenti = ServizioIncarichi::docentiDellaLettera($i);
        if (count($docenti) < 2) {
            return (string) $i['fine_stato'] === '' ? $docenti : [];
        }

        return array_values(array_filter($docenti, static fn (array $dc): bool => (string) ($dc['fine_stato'] ?? '') === ''));
    }

    /**
     * L'insegnamento (riga della lettera) è chiuso perché il suo docente ha già la dichiarazione di fine attività.
     *
     * @param array<string, mixed> $i
     */
    public static function insegnamentoChiuso(array $i, int $insegnamentoRigaId): bool
    {
        foreach (self::insegnamentiDellaLettera($i) as $x) {
            if ((int) $x['id'] === $insegnamentoRigaId) {
                $dc = self::docenteDellaFine($i, (int) ($x['docente_id'] ?? 0));

                return $dc !== null && !self::apertoPerDocente($i, $dc);
            }
        }

        return false;
    }

    /**
     * Le righe del registro e le ore previste che riguardano un docente: con un docente solo tutto il registro e le ore della lettera.
     *
     * @param array<string, mixed> $i
     * @param list<array<string, mixed>> $registro
     * @param array<string, mixed> $docente
     * @return array{0: list<array<string, mixed>>, 1: mixed}
     */
    public static function parteDelDocente(array $i, array $registro, array $docente): array
    {
        if (count(ServizioIncarichi::docentiDellaLettera($i)) < 2) {
            return [$registro, $i['ore']];
        }

        return [self::righeDelDocente($i, $registro, (int) $docente['id']), self::previste($i, (int) $docente['id'])];
    }

    /**
     * Le righe della tabella della lettera (una per insegnamento). Una lettera senza righe in tutorato_insegnamenti (dati non ancora copiati, o inserita a mano
     * nelle prove) ha una riga fatta dalle sue colonne, con id 0 e docente 0 (il docente delle colonne, come in ServizioIncarichi::docentiDellaLettera()).
     *
     * @param array<string, mixed> $i lettera di IncaricoRepository::perId (o firmateDi)
     * @return list<array<string, mixed>>
     */
    public static function insegnamentiDellaLettera(array $i): array
    {
        $righe = array_values((array) ($i['insegnamenti'] ?? []));
        if ($righe) {
            return $righe;
        }

        return [['id' => '0', 'incarico_id' => (string) ($i['id'] ?? '0'), 'ordine' => '1', 'docente_id' => '0', 'insegnamento' => (string) ($i['insegnamento_docente'] ?? ''),
            'corso_laurea' => (string) ($i['corso_laurea'] ?? ''), 'attivita' => $i['attivita'] ?? null, 'ore' => $i['ore'] ?? null, 'periodo' => (string) ($i['periodo'] ?? '')]];
    }

    /**
     * Id della riga della lettera a cui appartiene una riga del registro: quella segnata dal tutor o, se non c'è (righe di prima, lettere con un insegnamento
     * solo), la prima.
     *
     * @param array<string, mixed> $i
     * @param array<string, mixed> $r riga del registro
     */
    public static function rigaDelRegistro(array $i, array $r): int
    {
        $righe = self::insegnamentiDellaLettera($i);
        $id = (int) ($r['insegnamento_riga_id'] ?? 0);
        foreach ($righe as $x) {
            if ($id > 0 && (int) $x['id'] === $id) {
                return $id;
            }
        }

        return (int) $righe[0]['id'];
    }

    /**
     * Le righe del registro che riguardano gli insegnamenti di un docente (id di tutorato_docenti; 0 = il docente delle colonne).
     *
     * @param array<string, mixed> $i
     * @param list<array<string, mixed>> $registro
     * @return list<array<string, mixed>>
     */
    public static function righeDelDocente(array $i, array $registro, int $docenteId): array
    {
        $suoi = [];
        foreach (self::insegnamentiDellaLettera($i) as $x) {
            if ((int) ($x['docente_id'] ?? 0) === $docenteId) {
                $suoi[(int) $x['id']] = true;
            }
        }

        return array_values(array_filter($registro, static fn (array $r): bool => isset($suoi[self::rigaDelRegistro($i, $r)])));
    }

    /**
     * Ore segnate e previste per insegnamento: una voce per riga della lettera, con 'riga', 'ore' (come ore()) e 'previste' (null = nessun limite). Con
     * $docenteId solo gli insegnamenti di quel docente.
     *
     * @param array<string, mixed> $i
     * @param list<array<string, mixed>> $registro tutte le righe del registro della lettera
     * @return list<array{riga: array<string, mixed>, ore: array<string, float>, previste: float|null}>
     */
    public static function orePerInsegnamento(array $i, array $registro, ?int $docenteId = null): array
    {
        $out = [];
        foreach (self::insegnamentiDellaLettera($i) as $x) {
            if ($docenteId !== null && (int) ($x['docente_id'] ?? 0) !== $docenteId) {
                continue;
            }
            $sue = array_filter($registro, static fn (array $r): bool => self::rigaDelRegistro($i, $r) === (int) $x['id']);
            $out[] = ['riga' => $x, 'ore' => self::ore($sue), 'previste' => $x['ore'] === null || $x['ore'] === '' ? null : (float) $x['ore']];
        }

        return $out;
    }

    /**
     * Ore previste dagli insegnamenti di un docente (somma delle sue righe; null se nessuna ha le ore).
     *
     * @param array<string, mixed> $i
     */
    public static function previste(array $i, int $docenteId): ?float
    {
        $somma = null;
        foreach (self::insegnamentiDellaLettera($i) as $x) {
            if ((int) ($x['docente_id'] ?? 0) === $docenteId && $x['ore'] !== null && $x['ore'] !== '') {
                $somma = ($somma ?? 0.0) + (float) $x['ore'];
            }
        }

        return $somma;
    }

    /**
     * Le righe del registro che questa persona vede: il tutor tutte, il docente solo quelle dei suoi insegnamenti.
     *
     * @param array<string, mixed> $i lettera di incarichiRegistro() (con '_ruolo' e, per il docente, '_docente_id')
     * @return list<array<string, mixed>>
     */
    public function righePer(array $i): array
    {
        $righe = $this->registro->righe((int) $i['id']);
        if (($i['_ruolo'] ?? '') === 'docente' && isset($i['_docente_id'])) {
            return self::righeDelDocente($i, $righe, (int) $i['_docente_id']);
        }

        return $righe;
    }

    /**
     * Incarichi visibili nel registro: come tutor (codice fiscale dell'accesso) o come docente di uno degli insegnamenti (ognuno dei docenti della lettera;
     * '_docente_id' dice quale).
     *
     * @param array<string, mixed>|null $u
     * @return list<array<string, mixed>>
     */
    public function incarichiRegistro(?array $u): array
    {
        if (!$u || empty($u['id'])) {
            return [];
        }
        $out = [];
        $cf = strtoupper(trim((string)($u['codice_fiscale'] ?? '')));
        $candidate = $this->incarichi->firmateDi($cf, (string) \App\Auth\UtenteRepository::emailVerificata($u), (string) ($u['persona_id'] ?? ''));
        foreach ($candidate as $i) {
            if ($cf !== '' && $cf === strtoupper((string) $i['codice_fiscale'])) {
                $out[] = $i + ['_ruolo' => 'tutor'];
            } else {
                foreach (ServizioIncarichi::docentiDellaLettera($i) as $dc) {
                    if ($this->lettere->firmatario($i, 'docente', $u, $dc)) {
                        $out[] = $i + ['_ruolo' => 'docente', '_docente_id' => (int) $dc['id']];
                        break;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Il docente ha qualcosa da controllare su una lettera di incarichiRegistro(): attività da approvare nei SUOI insegnamenti, oppure la SUA fine attività da
     * confermare. Per il tutor è sempre false.
     *
     * @param array<string, mixed> $i
     */
    public function daControllare(array $i): bool
    {
        if (($i['_ruolo'] ?? '') !== 'docente') {
            return false;
        }
        $dc = self::docenteDellaFine($i, (int) $i['_docente_id']);

        return ($dc !== null && (string) $dc['fine_stato'] === 'richiesta')
            || array_filter($this->righePer($i), static fn (array $r): bool => $r['stato'] === 'inviata') !== [];
    }

    /**
     * Il tutor segna un giorno di attività. $insegnamentoRigaId = l'insegnamento (riga della lettera): obbligatorio se la lettera ne ha più d'uno, altrimenti
     * è la prima riga. Ritorna un errore o null.
     */
    public function aggiungi(int $id, string $data, mixed $ore, string $attivita, ?int $insegnamentoRigaId = null): ?string
    {
        return $this->aggiungiDate($id, [$data], $ore, $attivita, $insegnamentoRigaId);
    }

    /**
     * Il tutor segna la stessa attività (ore e testo) in più giorni: o si segnano tutti o nessuno (un solo controllo sul totale delle ore).
     *
     * @param list<string> $date
     */
    public function aggiungiDate(int $id, array $date, mixed $ore, string $attivita, ?int $insegnamentoRigaId = null): ?string
    {
        $date = array_values(array_unique(array_filter(array_map('trim', $date), static fn ($d) => $d !== '')));
        if (!$date) {
            return "Indica la data (non nel futuro).";
        }
        [$errore, $ore, $attivita, $riga] = $this->controllaRiga($this->incarichi->perId($id), $date, $ore, $attivita, null, $insegnamentoRigaId);
        if ($errore !== null) {
            return $errore;
        }
        foreach ($date as $d) {
            $this->registro->aggiungi($id, $d, $ore, $attivita, $riga);
        }

        return null;
    }

    /** «Ripeti l'ultima»: stessa attività e stesse ore dell'ultima riga segnata, con la data di oggi. */
    public function ripetiUltima(int $id): ?string
    {
        $righe = $this->registro->righe($id);
        if (!$righe) {
            return "Non c'è ancora nessuna riga da ripetere.";
        }
        $u = $righe[count($righe) - 1];

        return $this->aggiungi($id, $this->orologio->adesso()->format('Y-m-d'), (string) $u['ore'], (string) $u['attivita'], (int) ($u['insegnamento_riga_id'] ?? 0) ?: null);
    }

    /** Il tutor corregge una riga non ancora approvata (con gli stessi controlli di aggiungi()): torna da approvare. Senza $insegnamentoRigaId resta il suo insegnamento. */
    public function modifica(int $id, int $riga, string $data, mixed $ore, string $attivita, ?int $insegnamentoRigaId = null): ?string
    {
        $attuale = null;
        foreach ($this->registro->righe($id) as $r) {
            if ((int) $r['id'] === $riga) {
                $attuale = $r;
            }
        }
        if ($attuale === null || $attuale['stato'] === 'approvata') {
            return "Si possono correggere solo le righe non ancora approvate.";
        }
        $i = $this->incarichi->perId($id);
        if ($i && self::aperto($i) && self::insegnamentoChiuso($i, self::rigaDelRegistro($i, $attuale))) {
            return self::CHIUSO;
        }
        if ($insegnamentoRigaId === null && $i && count(self::insegnamentiDellaLettera($i)) > 1) {
            $insegnamentoRigaId = self::rigaDelRegistro($i, $attuale);
        }
        [$errore, $ore, $attivita, $rigaDellaLettera] = $this->controllaRiga($i, [$data], $ore, $attivita, $riga, $insegnamentoRigaId);
        if ($errore !== null) {
            return $errore;
        }

        return $this->registro->correggiSeNonApprovata($id, $riga, $data, $ore, $attivita, $rigaDellaLettera) ? null : "Non è stato possibile correggere la riga.";
    }

    /**
     * Controlli comuni a aggiungi e modifica.
     *
     * @param array<string, mixed>|null $i
     * @param list<string> $date
     * @param int|null $esclusa id della riga del registro che si sta correggendo (le sue ore non contano nel totale)
     * @param int|null $insegnamentoRigaId la riga della lettera scelta dal tutor (obbligatoria se sono più di una)
     * @return array{0: ?string, 1: float, 2: string, 3: ?int} errore, ore, attività, riga da salvare (null = lettera con un insegnamento solo)
     */
    private function controllaRiga(?array $i, array $date, mixed $ore, string $attivita, ?int $esclusa, ?int $insegnamentoRigaId): array
    {
        $no = static fn (string $m): array => [$m, 0.0, '', null];
        if (!$i || !self::aperto($i)) {
            return $no("Il registro non è aperto per questo incarico.");
        }
        $righeLettera = self::insegnamentiDellaLettera($i);
        $molte = count($righeLettera) > 1;
        $scelta = $righeLettera[0];
        if ($molte) {
            if (!$insegnamentoRigaId) {
                return $no("Scegli l'insegnamento.");
            }
            $scelta = null;
            foreach ($righeLettera as $x) {
                if ((int) $x['id'] === $insegnamentoRigaId) {
                    $scelta = $x;
                }
            }
            if ($scelta === null) {
                return $no("L'insegnamento scelto non è di questo incarico.");
            }
        }
        if (self::insegnamentoChiuso($i, (int) $scelta['id'])) {
            return $no(self::CHIUSO);
        }
        foreach ($date as $data) {
            if (!\App\Core\DataIso::valida($data) || $data > $this->orologio->adesso()->format('Y-m-d')) {
                return $no("Indica la data (non nel futuro).");
            }
            if ($i['data_inizio'] && $data < $i['data_inizio']) {
                return $no("La data è prima dell'inizio dell'incarico (" . date('d/m/Y', (int) strtotime($i['data_inizio'])) . ").");
            }
        }
        $ore = DatiLettera::numeroItaliano($ore);
        if ($ore === null || $ore <= 0 || $ore > 12 || fmod($ore * 2, 1) != 0) {
            return $no("Indica le ore (da 0,5 a 12, a mezz'ore).");
        }
        $attivita = mb_substr(trim($attivita), 0, 1000);
        if ($attivita === '') {
            return $no("Scrivi l'attività svolta.");
        }
        // Il limite è quello dell'insegnamento (con un insegnamento solo coincide con le ore dell'incarico)
        $sue = array_filter($this->registro->righe((int) $i['id']), static fn (array $r): bool => self::rigaDelRegistro($i, $r) === (int) $scelta['id'] && (int) $r['id'] !== (int) $esclusa);
        $tot = self::ore($sue)['totale'];
        if ($scelta['ore'] !== null && $scelta['ore'] !== '' && $tot + $ore * count($date) > (float) $scelta['ore'] + 0.001) {
            return $no("Con queste ore superi le " . DatiLettera::oreTesto($scelta['ore']) . ' ore ' . ($molte ? "dell'insegnamento «" . trim((string) $scelta['insegnamento']) . '»' : "dell'incarico") . " (già segnate: " . DatiLettera::oreTesto($tot) . ").");
        }

        return [null, $ore, $attivita, $molte ? (int) $scelta['id'] : null];
    }

    public function togli(int $id, int $riga): ?string
    {
        $i = $this->incarichi->perId($id);
        if (!$i || !self::aperto($i)) {
            return "Il registro non è aperto.";
        }
        foreach ($this->registro->righe($id) as $r) {
            if ((int) $r['id'] === $riga && self::insegnamentoChiuso($i, self::rigaDelRegistro($i, $r))) {
                return self::CHIUSO;
            }
        }
        return $this->registro->togliSeDaApprovare($id, $riga) ? null : "Si possono togliere solo le righe non ancora approvate.";
    }

    /**
     * Il docente approva o respinge righe del registro ($righe = id; vuoto = tutte quelle da approvare). Con $docenteId (id di tutorato_docenti) si toccano
     * solo le righe dei suoi insegnamenti: quelle degli altri docenti della lettera restano come sono.
     *
     * @param list<int> $righe
     */
    public function decidi(int $id, string $esito, array $righe = [], string $nota = '', ?int $docenteId = null): int
    {
        $esito = $esito === 'respinta' ? 'respinta' : 'approvata';
        $n = 0;
        $registro = $this->registro->righe($id);
        if ($docenteId !== null) {
            $i = $this->incarichi->perId($id);
            $registro = $i ? self::righeDelDocente($i, $registro, $docenteId) : [];
        }
        foreach ($registro as $r) {
            if ($r['stato'] !== 'inviata' || ($righe && !in_array((int)$r['id'], array_map('intval', $righe), true))) {
                continue;
            }
            $n += ($this->registro->decidi((int)$r['id'], $esito, mb_substr(trim($nota), 0, 500)));
        }
        return $n;
    }

    /** Il tutor dichiara concluse le attività: ogni docente riceve l'email (con le ore dei suoi insegnamenti) per approvare le ore e confermare. */
    public function richiediFine(int $id): ?string
    {
        $i = $this->incarichi->perId($id);
        $docenti = $i && self::aperto($i) ? self::daAvvisareDellaFine($i) : [];
        if (!$docenti) {
            return "Le attività non si possono dichiarare concluse ora.";
        }
        $registro = $this->registro->righe($id);
        if (!$registro) {
            return "Prima segna nel registro le attività svolte.";
        }
        $this->incarichi->segnaFineRichiesta($id);
        $this->lettere->evento($id, 'fine_richiesta', 'Il tutor ha dichiarato concluse le attività', trim($i['nome'] . ' ' . $i['cognome']));
        foreach ($docenti as $dc) {
            [$sue, $previste] = self::parteDelDocente($i, $registro, $dc);
            $o = self::ore($sue);
            $this->notifiche->inviaModello(
                (string) $dc['email'],
                'tutorato_fine_dichiarata',
                ServizioIncarichi::datiEmail($i, $dc) + ['ore' => DatiLettera::oreTesto($o['totale']), 'ore_previste' => DatiLettera::oreTesto($previste), 'da_approvare' => $o['inviata'] > 0 ? ' (' . DatiLettera::oreTesto($o['inviata']) . ' da approvare)' : ''],
                $this->sito->urlBase() . '/registro_tutorato.php?id=' . $id
            );
        }

        return null;
    }

    /** Il tutor ha il registro indietro: lettera aperta, fine attività non ancora dichiarata, meno ore segnate di quelle previste. @param array<string, mixed> $i */
    public function registroIndietro(array $i): bool
    {
        return self::aperto($i) && (string) $i['fine_stato'] === '' && self::ore($this->registro->righe((int) $i['id']))['totale'] < (float) $i['ore'];
    }

    /**
     * Le lettere di un bando i cui tutor hanno il registro indietro (per l'invito in blocco).
     *
     * @return list<int>
     */
    public function idRegistroIndietro(int $bandoId): array
    {
        $r = [];
        foreach ($this->incarichi->delBando($bandoId) as $x) {
            if (($i = $this->incarichi->perId((int) $x['id'])) && $this->registroIndietro($i) && trim((string) $i['email']) !== '') {
                $r[] = (int) $i['id'];
            }
        }

        return $r;
    }

    /** Pulsante manuale: invita il tutor a compilare il registro. Ritorna un errore o null. */
    public function invitaARegistro(int $id, string $autore = ''): ?string
    {
        $i = $this->incarichi->perId($id);
        if (!$i) {
            return 'Lettera non trovata.';
        }
        if (!self::aperto($i) || (string) $i['fine_stato'] !== '') {
            return 'Il registro si compila dopo la firma del Direttore e fino a quando il tutor non dichiara concluse le attività.';
        }
        if (trim((string) $i['email']) === '') {
            return 'La lettera non ha l\'indirizzo email del tutor.';
        }
        $this->notifiche->inviaModello(
            $i['email'],
            'tutorato_invito_registro',
            ServizioIncarichi::datiEmail($i) + ['ore_segnate' => DatiLettera::oreTesto(self::ore($this->registro->righe($id))['totale']), 'ore_previste' => DatiLettera::oreTesto($i['ore'])],
            $this->sito->urlBase() . '/registro_tutorato.php?id=' . $id
        );
        $this->lettere->evento($id, 'invito_registro', 'Invito a compilare il registro inviato a ' . $i['email'], $autore);

        return null;
    }

    /**
     * Invito in blocco: a tutti i tutor del bando che hanno il registro indietro.
     *
     * @return int quanti inviti sono partiti
     */
    public function invitaARegistroIlBando(int $bandoId, string $autore = ''): int
    {
        $n = 0;
        foreach ($this->idRegistroIndietro($bandoId) as $id) {
            if ($this->invitaARegistro($id, $autore) === null) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Pulsante manuale: il portale prepara la dichiarazione di fine attività di un docente (le sue ore devono essere tutte approvate) e il docente riceve
     * l'email per firmarla. Se la dichiarazione è già pronta e aspetta la firma, l'email si rimanda con lo stesso link. $docenteId serve con più docenti.
     */
    public function inviaFineAlDocente(int $id, string $autore = '', ?int $docenteId = null): ?string
    {
        $i = $this->incarichi->perId($id);
        if (!$i) {
            return 'Lettera non trovata.';
        }
        $dc = self::docenteDellaFine($i, $docenteId);
        if ($dc === null) {
            return 'Scegli a quale docente della lettera mandare la dichiarazione.';
        }
        if (trim((string) $dc['email']) === '') {
            return 'La lettera non ha l\'indirizzo email del docente responsabile.';
        }
        $rimandata = (string) $dc['fine_stato'] === 'da_firmare';
        if ($rimandata) {
            $tok = (string) $dc['token_fine'];
        } else {
            [$tok, $err] = $this->confermaFine($id, $autore, (int) $dc['id']);
            if ($err !== null) {
                return $err;
            }
            $i = $this->incarichi->perId($id) ?? $i;
            $dc = self::docenteDellaFine($i, (int) $dc['id']) ?? $dc;
        }
        [, $previste] = self::parteDelDocente($i, [], $dc);
        $this->notifiche->inviaModello(
            (string) $dc['email'],
            'tutorato_docente_fine_da_firmare',
            ServizioIncarichi::datiEmail($i, $dc) + ['ore' => DatiLettera::oreTesto($dc['ore_approvate']), 'ore_previste' => DatiLettera::oreTesto($previste)],
            $this->sito->urlBase() . '/firma_incarico.php?t=' . $tok
        );
        $this->lettere->evento($id, 'fine_al_docente', ($rimandata ? 'Email di nuovo al docente' : 'Dichiarazione di fine attività inviata al docente') . ' per la firma: ' . $dc['email'], $autore);

        return null;
    }

    /**
     * Un docente conferma la fine: si guardano SOLO le ore dei suoi insegnamenti, e si prepara la SUA dichiarazione in PDF da firmare
     * (link firma_incarico.php?t=token_fine). $docenteId = id di tutorato_docenti (serve con più docenti).
     *
     * @return array{0: string|null, 1: string|null} [token, errore]
     */
    public function confermaFine(int $id, string $autore = '', ?int $docenteId = null): array
    {
        $no = [null, "La fine delle attività non si può confermare ora."];
        $i = $this->incarichi->perId($id);
        if (!$i || !self::aperto($i)) {
            return $no;
        }
        $dc = self::docenteDellaFine($i, $docenteId);
        if ($dc === null) {
            return [null, 'Scegli di quale docente della lettera preparare la dichiarazione.'];
        }
        if (!self::apertoPerDocente($i, $dc)) {
            return $no;
        }
        $registro = $this->registro->righe($id);
        [$sue] = self::parteDelDocente($i, $registro, $dc);
        $o = self::ore($sue);
        if ($o['inviata'] > 0) {
            return [null, "Ci sono ancora " . DatiLettera::oreTesto($o['inviata']) . " ore da approvare o respingere."];
        }
        if ($o['approvata'] <= 0) {
            return [null, "Nel registro non ci sono ore approvate."];
        }
        [$pdf] = $this->documenti->pdfFine($i, $registro, $o['approvata'], $dc);
        $n = count(ServizioIncarichi::docentiDellaLettera($i));
        $rel = $this->archivio->scrivi((string)$i['codice'], $n > 1 ? 'fine_' . (int) $dc['ordine'] : 'fine', $pdf);
        if ($rel === null) {
            return [null, "Non è stato possibile salvare la dichiarazione."];
        }
        $tok = bin2hex(random_bytes(20));
        $this->incarichi->segnaFineDaFirmare($id, $dc, $rel, $tok, (float)$o['approvata']);
        $this->lettere->evento($id, 'fine_confermata', 'Fine attività confermata dal docente' . self::qualeDocente($i, $dc) . ': ' . DatiLettera::oreTesto($o['approvata']) . ' ore approvate; dichiarazione da firmare', $autore);
        return [$tok, null];
    }

    /**
     * « 2 di 3 (Prof. Nome Cognome)» per lo storico, vuoto con un docente solo.
     *
     * @param array<string, mixed> $i
     * @param array<string, mixed> $dc
     */
    private static function qualeDocente(array $i, array $dc): string
    {
        $n = count(ServizioIncarichi::docentiDellaLettera($i));

        return $n > 1 ? ' ' . (int) $dc['ordine'] . ' di ' . $n . ' (' . trim($dc['titolo'] . ' ' . $dc['nome'] . ' ' . $dc['cognome']) . ')' : '';
    }

    /**
     * Firma PAdES di un docente sulla sua dichiarazione di fine attività. Quando le hanno firmate tutti i docenti: avviso «attività completate»
     * all'operatore (con tutti i PDF) e al tutor. Senza $docenteId vale l'unica dichiarazione che aspetta la firma.
     */
    public function registraFirmaFine(int $id, string $pdf, string $come = 'caricamento', ?int $docenteId = null): ?string
    {
        $i = $this->incarichi->perId($id);
        $dc = null;
        if ($i && $docenteId !== null) {
            $dc = self::docenteDellaFine($i, $docenteId);
        } elseif ($i) {
            $inAttesa = array_values(array_filter(ServizioIncarichi::docentiDellaLettera($i), static fn (array $x): bool => (string) $x['fine_stato'] === 'da_firmare'));
            if (count($inAttesa) > 1) {
                return 'Più dichiarazioni aspettano la firma: scegli di quale docente è questa.';
            }
            $dc = $inAttesa[0] ?? null;
        }
        if (!$i || !$dc || (string) $dc['fine_stato'] !== 'da_firmare' || !($cor = $this->archivio->fineCorrente($i, $dc))) {
            return "La dichiarazione non è in attesa di firma.";
        }
        [$err, $info] = $this->verifica->verifica((string)file_get_contents($cor), $pdf, (string)$dc['cf']);
        if ($err) {
            return $err;
        }
        $piu = count(ServizioIncarichi::docentiDellaLettera($i)) > 1;
        $rel = $this->archivio->scrivi((string)$i['codice'], $piu ? 'fine_firmata_' . (int) $dc['ordine'] : 'fine_firmata', $pdf);
        if ($rel === null) {
            return "Non è stato possibile salvare il PDF firmato.";
        }
        $tutte = $this->incarichi->segnaFineFirmata($id, $dc, $rel);
        $this->lettere->evento($id, 'fine_firmata', "Dichiarazione di fine attività firmata in PAdES" . ($piu ? ' dal docente' . self::qualeDocente($i, $dc) : '') . " ($come" . ($info['nome'] !== '' ? ', certificato di ' . $info['nome'] : '') . ')', $dc['titolo'] . ' ' . trim($dc['nome'] . ' ' . $dc['cognome']));
        if ($tutte) {
            $this->avvisaAttivitaCompletate($this->incarichi->perId($id) ?? $i);
        }

        return null;
    }

    /** Tutte le dichiarazioni sono firmate: email agli operatori (riepilogo e PDF di ogni docente) e al tutor. @param array<string, mixed> $i */
    private function avvisaAttivitaCompletate(array $i): void
    {
        $reg = $this->registro->righe((int) $i['id']);
        $h = fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $tab = "<table style='border-collapse:collapse;font-size:13px;'><tr><th style='text-align:left;padding:3px 8px;border-bottom:1px solid #cbd5e1;'>Data</th><th style='padding:3px 8px;border-bottom:1px solid #cbd5e1;'>Ore</th><th style='text-align:left;padding:3px 8px;border-bottom:1px solid #cbd5e1;'>Attività</th></tr>";
        foreach ($reg as $r) {
            if ($r['stato'] === 'approvata') {
                $tab .= "<tr><td style='padding:3px 8px;'>" . date('d/m/Y', strtotime($r['data'])) . "</td><td style='padding:3px 8px;text-align:center;'>" . DatiLettera::oreTesto($r['ore']) . "</td><td style='padding:3px 8px;'>" . $h($r['attivita']) . "</td></tr>";
            }
        }
        $tab .= "</table>";
        $docenti = ServizioIncarichi::docentiDellaLettera($i);
        $allegati = [];
        foreach ($docenti as $dc) {
            if (($file = $this->archivio->fineCorrente($i, $dc)) !== null) {
                $suffisso = count($docenti) > 1 ? 'docente_' . (int) $dc['ordine'] : '';
                $allegati[] = ['path' => $file, 'nome' => 'FINE_ATTIVITA_' . str_replace('LETTERA_INCARICO_', '', DatiLettera::nomeFile($i, $suffisso))];
            }
        }
        $dati = ServizioIncarichi::datiEmail($i) + ['ore' => DatiLettera::oreTesto($i['ore_approvate']), 'ore_previste' => DatiLettera::oreTesto($i['ore'])];
        foreach ($this->notifiche->emailOperatori($i) as $e) {
            $this->notifiche->inviaModello(
                $e,
                'tutorato_fine_firmata_operatore',
                $dati + ['tabella' => $tab],
                $this->sito->urlBase() . '/admin/tutorato.php?vista=validare',
                $allegati
            );
        }
        $this->notifiche->inviaModello($i['email'], 'tutorato_attivita_completate', $dati);
    }

    public function protocollaFine(int $id, string $prot, string $autore = ''): ?string
    {
        $i = $this->incarichi->perId($id);
        $prot = mb_substr(trim($prot), 0, 100);
        if (!$i || !in_array($i['fine_stato'], ['firmata', 'protocollata'], true)) {
            return "La dichiarazione non è ancora firmata.";
        }
        if ($prot === '') {
            return "Scrivi il numero di protocollo.";
        }
        $this->incarichi->segnaFineProtocollata($id, $prot);
        $this->lettere->evento($id, 'fine_protocollo', 'Dichiarazione di fine attività protocollata: ' . $prot, $autore);
        return null;
    }

    /**
     * Dati che servono dopo l'invio della lettera: insegnamento e corso del docente, titolo, periodo (per i promemoria).
     *
     * @param array<string, mixed> $d
     */
    public function salvaDatiFine(int $id, array $d): ?string
    {
        $i = $this->incarichi->perId($id);
        if (!$i || in_array($i['fine_stato'], ['da_firmare', 'firmata', 'protocollata'], true)) {
            return "La dichiarazione di fine attività è già stata preparata.";
        }
        // con più insegnamenti o più docenti i dati stanno nelle righe della lettera: scrivere solo le colonne le farebbe andare fuori passo
        if (DatiLettera::piuRighe($i) || count(ServizioIncarichi::docentiDellaLettera($i)) > 1) {
            return 'Con più insegnamenti la dichiarazione usa i dati delle righe della lettera: qui non si cambiano.';
        }
        $dt = fn ($k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($d[$k] ?? '')) ? $d[$k] : null;
        $tit = in_array($d['docente_titolo'] ?? '', Costanti::TITOLI_DOCENTE, true) ? $d['docente_titolo'] : 'Prof.';
        if ($dt('data_inizio') && $dt('data_fine') && $dt('data_fine') < $dt('data_inizio')) {
            return "La fine del periodo è prima dell'inizio.";
        }
        $this->incarichi->salvaDatiFine($id, mb_substr(trim((string)($d['insegnamento_docente'] ?? '')), 0, 255), mb_substr(trim((string)($d['corso_laurea'] ?? '')), 0, 255), $tit, $dt('data_inizio'), $dt('data_fine'));
        return null;
    }

    /**
     * Le firme che aspettano adesso: il docente di turno o il Direttore sulla lettera (una), le dichiarazioni di fine attività (una per docente). I docenti
     * firmano la lettera uno dopo l'altro: il sollecito va solo a quello di turno, da quando gli è toccato. Le dichiarazioni si firmano ognuna per conto suo,
     * e ognuna ha il suo conteggio dei solleciti.
     *
     * @param array<string, mixed> $i
     * @return list<array{ruolo: string, dal: mixed, email: string, link: string, documento: string, docente: array<string, mixed>|null, solleciti: int, sollecito_il: mixed}>
     */
    private function firmeFerme(array $i): array
    {
        $voce = fn (string $ruolo, mixed $dal, mixed $email, mixed $token, string $documento, ?array $docente, mixed $solleciti, mixed $sollecitoIl): array => [
            'ruolo' => $ruolo, 'dal' => $dal, 'email' => (string) $email, 'link' => $this->sito->urlBase() . '/firma_incarico.php?t=' . $token, 'documento' => $documento,
            'docente' => $docente, 'solleciti' => (int) $solleciti, 'sollecito_il' => $sollecitoIl];
        $turno = $i['stato'] === 'confermata' ? ServizioIncarichi::docenteDiTurno($i) : null;
        if ($turno !== null) {
            return [$voce('docente', $turno['attesa_dal'] ?: $i['confermata_il'], $turno['email'], $turno['token_firma'], 'la lettera di incarico', $turno, $i['solleciti'], $i['sollecito_il'])];
        }
        if ($i['stato'] === 'firmata_docente' && (string) $i['token_direttore'] !== '') {
            return [$voce('direttore', $i['firmata_docente_il'], $i['direttore_email'], $i['token_direttore'], 'la lettera di incarico', null, $i['solleciti'], $i['sollecito_il'])];
        }
        if ((string) $i['fine_stato'] !== 'da_firmare') {
            return [];
        }
        $ferme = [];
        foreach (ServizioIncarichi::docentiDellaLettera($i) as $dc) {
            if ((string) $dc['fine_stato'] === 'da_firmare') {
                // aspetta da quando è pronta la SUA dichiarazione (aggiornata_il si sposta quando un altro docente conferma o firma)
                $dal = (int) $dc['id'] > 0 && !empty($dc['fine_richiesta_il']) ? $dc['fine_richiesta_il'] : $i['aggiornata_il'];
                $ferme[] = $voce('fine', $dal, $dc['email'], $dc['token_fine'], 'la dichiarazione di fine attività', $dc, $dc['solleciti'] ?? 0, $dc['sollecito_il'] ?? null);
            }
        }

        return $ferme;
    }

    /** Il sollecito è partito: si conta sulla lettera (firme della lettera) o sul docente (dichiarazione di fine attività). @param array<string, mixed> $ferma */
    private function segnaSollecitata(int $id, array $ferma, bool $automatico): void
    {
        if ($ferma['ruolo'] === 'fine') {
            $this->incarichi->segnaSollecitoFine($id, $ferma['docente'], $automatico);
        } elseif ($automatico) {
            $this->incarichi->segnaSollecito($id);
        } else {
            $this->incarichi->segnaSollecitoManuale($id);
        }
    }

    /**
     * Il pulsante «Sollecita»: l'operatore rimanda subito l'email di firma a chi tarda (al massimo una volta al giorno).
     * Non conta tra i tre solleciti automatici. Ritorna un errore o null.
     */
    public function sollecitaFirma(int $id, string $autore = ''): ?string
    {
        $i = $this->incarichi->perId($id);
        if (!$i) {
            return 'Lettera non trovata.';
        }
        $ferme = array_values(array_filter($this->firmeFerme($i), static fn (array $f): bool => $f['email'] !== ''));
        if (!$ferme) {
            return 'Non c\'è nessuna firma in attesa di docente o Direttore.';
        }
        $ieri = $this->orologio->adesso()->getTimestamp() - 86400;
        $daSollecitare = array_filter($ferme, static fn (array $f): bool => !$f['sollecito_il'] || strtotime((string) $f['sollecito_il']) <= $ieri);
        if (!$daSollecitare) {
            return 'Hai già sollecitato nelle ultime 24 ore (' . date('d/m/Y H:i', (int) strtotime((string) max(array_column($ferme, 'sollecito_il')))) . ').';
        }
        foreach ($daSollecitare as $f) {
            $this->notifiche->inviaModello($f['email'], 'tutorato_sollecito_firma', ServizioIncarichi::datiEmail($i, $f['docente']) + ['documento' => $f['documento'], 'data' => date('d/m/Y', (int) strtotime((string) $f['dal']))], $f['link']);
            $this->segnaSollecitata($id, $f, false);
            $this->lettere->evento($id, 'sollecito', 'Sollecito della firma inviato a ' . $f['email'] . ' (su richiesta dell\'operatore)', $autore);
        }

        return null;
    }

    /** Promemoria del registro e solleciti delle firme ferme (cron giornaliero). Ritorna le email inviate. */
    public function promemoria(): int
    {
        $n = 0;
        $ora = $this->orologio->adesso()->getTimestamp();
        $oggi = $this->orologio->adesso()->format('Y-m-d');
        $h = fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $gg = max(1, (int)($this->env->valore('FIRME_GIORNI_SOLLECITO') ?? 5));
        foreach ($this->incarichi->idDaSeguire() as $idLettera) {
            $i = $this->incarichi->perId($idLettera);
            if (!$i) {
                continue;
            }
            $id = (int)$i['id'];
            $link_reg = $this->sito->urlBase() . '/registro_tutorato.php?id=' . $id;
            // 1. Tutor: registro da aggiornare, chiusura verso la fine del periodo (al massimo un promemoria ogni 7 giorni). Vale per gli insegnamenti dei docenti
            //    a cui la fine non è ancora stata dichiarata né confermata: se un docente ha già confermato e un altro no, continua sugli insegnamenti aperti
            $aperti = self::aperto($i) ? self::daAvvisareDellaFine($i) : [];
            if ($aperti && (!$i['promemoria_tutor_il'] || strtotime($i['promemoria_tutor_il']) < $ora - 7 * 86400)) {
                $reg = $this->registro->righe($id);
                $previste = $i['ore'];
                if (count($aperti) < count(ServizioIncarichi::docentiDellaLettera($i))) {
                    $tutte = $reg;
                    $reg = [];
                    $previste = null;
                    foreach ($aperti as $dc) {
                        $reg = array_merge($reg, self::righeDelDocente($i, $tutte, (int) $dc['id']));
                        if (($sue = self::previste($i, (int) $dc['id'])) !== null) {
                            $previste = (float) $previste + $sue;
                        }
                    }
                }
                $ultima = $reg ? max(array_column($reg, 'data') ?: [null]) : null;
                $modello = null;
                $dati = ServizioIncarichi::datiEmail($i) + ['ore_segnate' => DatiLettera::oreTesto(self::ore($reg)['totale']), 'ore_previste' => DatiLettera::oreTesto($previste)];
                if ($i['data_fine'] && $oggi >= date('Y-m-d', (int) strtotime($i['data_fine'] . ' -7 days'))) {
                    $modello = 'tutorato_promemoria_registro_scadenza';
                    $dati['periodo'] = ($oggi > $i['data_fine'] ? 'è terminato il ' : 'termina il ') . date('d/m/Y', (int) strtotime($i['data_fine']));
                } elseif ((!$i['data_inizio'] || $oggi >= $i['data_inizio']) && (!$ultima || $ultima < $this->orologio->adesso()->modify('-' . self::GIORNI_REGISTRO_FERMO . ' days')->format('Y-m-d')) && ($i['firmata_direttore_il'] !== null && strtotime($i['firmata_direttore_il']) < $ora - self::GIORNI_REGISTRO_FERMO * 86400)) {
                    $modello = 'tutorato_promemoria_registro_fermo';
                }
                if ($modello) {
                    $this->notifiche->inviaModello($i['email'], $modello, $dati, $link_reg);
                    $this->incarichi->segnaPromemoriaTutor($id);
                    $n++;
                }
            }
            // 2. Docenti: ognuno per le ore da approvare dei suoi insegnamenti (da più di 7 giorni) e per la sua conferma, se il tutor ha dichiarato concluse
            //    le attività da più di 3 giorni
            if (self::aperto($i)) {
                $reg = $this->registro->righe($id);
                foreach (ServizioIncarichi::docentiDellaLettera($i) as $dc) {
                    $idDocente = (int) ($dc['id'] ?? 0);
                    $ultimo = $idDocente > 0 ? ($dc['promemoria_il'] ?? null) : $i['promemoria_docente_il'];
                    if ($ultimo && strtotime((string) $ultimo) >= $ora - 7 * 86400) {
                        continue;
                    }
                    $vecchie = array_filter(self::righeDelDocente($i, $reg, $idDocente), static fn (array $r): bool => $r['stato'] === 'inviata' && strtotime((string) $r['creata_il']) < $ora - 7 * 86400);
                    $fine = (string) $dc['fine_stato'] === 'richiesta' && strtotime((string) $dc['fine_richiesta_il']) < $ora - 3 * 86400;
                    if ($vecchie || $fine) {
                        $this->notifiche->inviaModello((string) $dc['email'], $fine ? 'tutorato_promemoria_docente_fine' : 'tutorato_promemoria_docente_ore', ServizioIncarichi::datiEmail($i, $dc), $link_reg);
                        if ($idDocente > 0) {
                            $this->parti->segnaPromemoria($idDocente);
                        } else {
                            $this->incarichi->segnaPromemoriaDocente($id);
                        }
                        $n++;
                    }
                }
            }
            // 3. Solleciti delle firme ferme: docente e direttore sulla lettera, ogni docente sulla sua dichiarazione di fine attività
            foreach ($this->firmeFerme($i) as $f) {
                if (!$f['dal']) {
                    continue;
                }
                $dal = strtotime((string) ($f['sollecito_il'] ?: $f['dal']));
                if ($dal < $ora - $gg * 86400 && $f['solleciti'] < 3) {
                    $this->notifiche->inviaModello($f['email'], 'tutorato_sollecito_firma', ServizioIncarichi::datiEmail($i, $f['docente']) + ['documento' => $f['documento'], 'data' => date('d/m/Y', (int) strtotime((string) $f['dal']))], $f['link']);
                    $this->segnaSollecitata($id, $f, true);
                    $n++;
                    $this->lettere->evento($id, 'sollecito', 'Sollecito della firma inviato a ' . $f['email']);
                    // Al terzo sollecito lo sa anche l'operatore
                    if ($f['solleciti'] + 1 >= 3) {
                        foreach ($this->notifiche->emailOperatori($i) as $e) {
                            $this->notifiche->inviaModello($e, 'tutorato_firma_ferma', ServizioIncarichi::datiEmail($i) + ['documento' => $f['documento'], 'firmatario' => $f['email']], $this->sito->urlBase() . '/admin/tutorato.php?incarico=' . $id);
                        }
                    }
                }
            }
        }

        return $n;
    }

    /**
     * Conservazione (CONSERVAZIONE_INCARICHI_MESI nel .env, 0 = mai; durata da concordare con il DPO): le lettere protocollate (con la
     * fine attività protocollata, se c'è) o annullate da più di $mesi mesi perdono i dati personali (nascita, residenza, contatti,
     * metadati dell'accesso SPID/CIE), i PDF (UNILAV compreso), il registro e la dichiarazione individuale con i dati bancari. Restano codice, nome e cognome, bando, ore, compenso, protocolli e storico:
     * gli originali firmati sono nel protocollo di Ateneo.
     */
    public function conserva(int $mesi): int
    {
        if ($mesi <= 0) {
            return 0;
        }
        $n = 0;
        foreach ($this->incarichi->idDaConservare($mesi) as $idLettera) {
            $i = $this->incarichi->perId($idLettera);
            if (!$i) {
                continue;
            }
            $this->archivio->eliminaDellaLettera($i);
            $this->protocollati?->elimina(\App\Protocollo\FileProtocollato::RIF_LETTERA, (int)$i['id']);   // anche il file ripreso da Titulus
            $this->registro->eliminaDellaLettera((int)$i['id']);
            $this->incarichi->eliminaDichiarazione((int)$i['id']);
            $this->incarichi->anonimizza((int)$i['id']);
            $this->incarichi->cancellaIpEventi((int)$i['id']);
            $this->lettere->evento((int)$i['id'], 'conservazione', "Dati personali, PDF e registro cancellati dopo $mesi mesi (conservazione)");
            $n++;
        }
        return $n;
    }
}
