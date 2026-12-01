<?php

declare(strict_types=1);

namespace App\Tutorato;

use App\Anagrafi\ServizioPersone;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Sito;
use App\Sistema\FileEnv;
use Closure;

/**
 * Lettere di incarico dei vincitori dei bandi di tutorato. Iter (le email partono solo quando la lettera passa alla persona successiva):
 *   1. l'operatore invia la lettera allo studente → email con il link (incarico.php);
 *   2. lo studente entra con SPID o CIE, controlla i dati e conferma: nel PDF finiscono i dati dell'autenticazione
 *      (metodo, livello, IdP, spidCode, codice fiscale, data e ora, impronta dei dati) → email al docente;
 *   3. il docente firma digitalmente in PAdES (U-Sign, oppure scarica, firma e ricarica) → email al direttore;
 *   4. il direttore firma in PAdES allo stesso modo → email all'operatore, che scarica il PDF con tutte le firme e lo protocolla.
 * Con la regola «tutorato_lettera» in azione «iter» i passi 3-4 cambiano: dopo il docente la lettera va a Titulus (stato «in_titulus», vedi AvvioIterLettera),
 * il Direttore firma lì e la lettera torna già protocollata e repertoriata (SeguitoLettera); il Direttore nel portale resta solo come riserva.
 */
final class ServizioIncarichi
{
    /** @var (Closure(): bool)|null la regola delle lettere è in azione «iter»? */
    private ?Closure $iterAttivo = null;
    /** @var (Closure(int): (string|null))|null manda a Titulus la lettera appena firmata dal docente */
    private ?Closure $avviaIter = null;

    public function __construct(
        private IncaricoRepository $incarichi,
        private BandoRepository $bandi,
        private DatiLettera $dati,
        private DocumentiIncarico $documenti,
        private ArchivioIncarichi $archivio,
        private NotificheIncarichi $notifiche,
        private ServizioDichiarazione $dichiarazione,
        private VerificaPdfFirmato $verifica,
        private ServizioPersone $persone,
        private Sito $sito,
        private Orologio $orologio,
        private IndirizzoClient $client,
        private FileEnv $env
    ) {
    }

    /**
     * @param Closure(): bool $attivo
     * @param Closure(int): (string|null) $avvia
     */
    public function conIter(Closure $attivo, Closure $avvia): self
    {
        $this->iterAttivo = $attivo;
        $this->avviaIter = $avvia;

        return $this;
    }

    /** La scheda della lettera nel pannello. */
    public function urlScheda(int $id): string
    {
        return $this->sito->urlBase() . '/admin/tutorato.php?incarico=' . $id;
    }

    // ==============================================================================
    // BANDI E LETTERE
    // ==============================================================================

    /** @return array<string, mixed>|null */
    public function bando(int $id): ?array
    {
        return $this->bandi->perId($id);
    }

    /** @return list<array<string, string|null>> */
    public function bandiElenco(): array
    {
        return $this->bandi->elenco();
    }

    /**
     * Lettera con i dati del bando (decreti, direttore, operatore).
     *
     * @return array<string, string|null>|null
     */
    public function incarico(int $id): ?array
    {
        return $this->incarichi->perId($id);
    }

    /**
     * Lettera dal link personale (studente, docente, direttore o fine attività).
     *
     * @return array<string, string|null>|null
     */
    public function incaricoPerToken(string $ruolo, string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{40}$/', $token) || !in_array($ruolo, Costanti::RUOLI_TOKEN, true)) {
            return null;
        }
        $id = $this->incarichi->idPerToken($ruolo, $token);

        return $id ? $this->incarichi->perId($id) : null;
    }

    /**
     * Storico della lettera, dal più vecchio.
     *
     * @return list<array<string, mixed>>
     */
    public function eventi(int $id): array
    {
        return $this->incarichi->eventi($id);
    }

    /**
     * Le lettere di un bando (annullate in fondo).
     *
     * @return list<array<string, mixed>>
     */
    public function delBando(int $bandoId): array
    {
        return $this->incarichi->delBando($bandoId);
    }

    /** Storico della lettera (chi, cosa, quando, da quale indirizzo). */
    public function evento(int $id, string $tipo, string $testo, string $autore = ''): void
    {
        $this->incarichi->aggiungiEvento($id, $tipo, $testo, $autore, mb_substr((string) ($this->client->ip() ?? ''), 0, 45));
    }

    /**
     * Bando: titolo, a.a., decreti, direttore (dall'anagrafe o a mano), operatore che riceve le lettere firmate. Ritorna [id, errore].
     *
     * @param array<string, mixed> $d
     * @return array{0: int, 1: string|null}
     */
    public function salvaBando(array $d, int $uid): array
    {
        $id = (int) ($d['id'] ?? 0);
        $f = [];
        foreach (['titolo' => 255, 'anno_accademico' => 20, 'decreto_bando' => 100, 'decreto_commissione' => 100, 'direttore_nome' => 200, 'direttore_email' => 150, 'direttore_cf' => 16, 'luogo' => 100] as $k => $max) {
            $f[$k] = mb_substr(trim((string) ($d[$k] ?? '')), 0, $max);
        }
        $f['direttore_cf'] = strtoupper($f['direttore_cf']);
        // Una data scritta ma che non esiste (30 febbraio, mese 13) non si butta via in silenzio: il database la rifiuterebbe e il bando non nascerebbe
        $dataB = trim((string) ($d['decreto_bando_data'] ?? ''));
        $dataC = trim((string) ($d['decreto_commissione_data'] ?? ''));
        if ($dataB !== '' && !\App\Core\DataIso::valida($dataB)) {
            return [0, 'La data del decreto del bando non esiste: controllala.'];
        }
        if ($dataC !== '' && !\App\Core\DataIso::valida($dataC)) {
            return [0, 'La data del decreto della commissione non esiste: controllala.'];
        }
        $dataB = $dataB !== '' ? $dataB : null;
        $dataC = $dataC !== '' ? $dataC : null;
        $dirPid = trim((string) ($d['direttore_persona_id'] ?? '')) ?: null;
        if ($dirPid && ($p = $this->persone->persona($dirPid))) {
            $f['direttore_nome'] = trim($p['nome'] . ' ' . $p['cognome']);
            if (filter_var($p['email'], FILTER_VALIDATE_EMAIL)) {
                $f['direttore_email'] = strtolower($p['email']);
            }
        } elseif ($dirPid) {
            $dirPid = null;
        }
        if ($f['titolo'] === '') {
            return [0, 'Scrivi il titolo del bando.'];
        }
        if ($f['decreto_bando'] === '') {
            return [0, 'Indica il decreto del bando (D.D. n.).'];
        }
        if ($f['direttore_nome'] === '' || !filter_var($f['direttore_email'], FILTER_VALIDATE_EMAIL)) {
            return [0, "Scegli il direttore dall'anagrafe o scrivi nome ed email."];
        }
        if ($f['direttore_cf'] !== '' && !preg_match('/^[A-Z0-9]{16}$/', $f['direttore_cf'])) {
            return [0, 'Codice fiscale del direttore non valido.'];
        }
        $op = (int) ($d['operatore_id'] ?? 0) ?: null;
        if ($f['luogo'] === '') {
            $f['luogo'] = 'Rende';
        }
        $v = [$f['titolo'], $f['anno_accademico'], $f['decreto_bando'], $dataB, $f['decreto_commissione'], $dataC, $dirPid, $f['direttore_nome'], $f['direttore_email'], $f['direttore_cf'], $op, $f['luogo']];
        if ($id) {
            $this->bandi->aggiorna($id, $v);
        } else {
            $id = $this->bandi->inserisci([...$v, $uid]);
        }
        if (isset($d['iter'])) {
            $this->bandi->impostaIter($id, Costanti::iterValido((string) $d['iter']));
        }

        return [$id, null];
    }

    /**
     * Lettera di un vincitore (solo in bozza: dopo l'invio i dati non cambiano). Docente dall'anagrafe ($d['docente_persona_id'])
     * o scritto a mano (nome, cognome, email, codice fiscale). Ritorna [id, errore].
     *
     * @param array<string, mixed> $d
     * @return array{0: int, 1: string|null}
     */
    public function salva(array $d): array
    {
        $id = (int) ($d['id'] ?? 0);
        $vecchio = $id ? $this->incarichi->perId($id) : null;
        if ($id && (!$vecchio || $vecchio['stato'] !== 'bozza')) {
            return [$id, 'La lettera è già stata inviata: per cambiarla annullala e preparane una nuova.'];
        }
        $bando = (int) ($d['bando_id'] ?? ($vecchio['bando_id'] ?? 0));
        if (!$this->bandi->perId($bando)) {
            return [0, 'Bando non trovato.'];
        }
        $f = [];
        foreach (['cognome' => 100, 'nome' => 100, 'luogo_nascita' => 150, 'comune_residenza' => 150, 'indirizzo' => 255, 'civico' => 20, 'codice_fiscale' => 16, 'email' => 255, 'telefono' => 40,
                  'attivita' => 3000, 'periodo' => 255, 'docente_nome' => 100, 'docente_cognome' => 100, 'docente_email' => 150, 'docente_cf' => 16] as $k => $max) {
            $f[$k] = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($d[$k] ?? ''))), 0, $max);
        }
        $f['attivita'] = mb_substr(trim((string) ($d['attivita'] ?? '')), 0, 3000);
        $f['codice_fiscale'] = strtoupper(str_replace(' ', '', $f['codice_fiscale']));
        $f['docente_cf'] = strtoupper(str_replace(' ', '', $f['docente_cf']));
        $f['email'] = strtolower($f['email']);
        $f['docente_email'] = strtolower($f['docente_email']);
        $genere = ($d['genere'] ?? 'M') === 'F' ? 'F' : 'M';
        $nascita = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($d['data_nascita'] ?? '')) ? $d['data_nascita'] : null;
        $dataL = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($d['data_lettera'] ?? '')) ? $d['data_lettera'] : null;
        $ore = DatiLettera::numeroItaliano($d['ore'] ?? '');
        $compenso = DatiLettera::numeroItaliano($d['compenso'] ?? '');
        // Compenso lasciato vuoto: si calcola dalle ore (25 € lordi all'ora; in lettera il lordo diviso per 1,24)
        if ($compenso === null && $ore !== null && $ore > 0) {
            $compenso = Compenso::lettera($ore);
        }
        $docPid = trim((string) ($d['docente_persona_id'] ?? '')) ?: null;
        if ($docPid && ($p = $this->persone->persona($docPid))) {
            $f['docente_nome'] = $p['nome'];
            $f['docente_cognome'] = $p['cognome'];
            if (filter_var($p['email'], FILTER_VALIDATE_EMAIL)) {
                $f['docente_email'] = strtolower($p['email']);
            }
        } elseif ($docPid) {
            $docPid = null;
        }
        $err = [];
        if ($f['cognome'] === '' || $f['nome'] === '') {
            $err[] = 'cognome e nome del vincitore';
        }
        if (!preg_match('/^[A-Z]{6}\d{2}[A-Z]\d{2}[A-Z]\d{3}[A-Z]$/', $f['codice_fiscale'])) {
            $err[] = 'codice fiscale del vincitore (16 caratteri)';
        }
        if (!filter_var($f['email'], FILTER_VALIDATE_EMAIL)) {
            $err[] = 'email del vincitore';
        }
        if ($f['attivita'] === '') {
            $err[] = 'attività da svolgere';
        }
        if ($ore === null || $ore <= 0) {
            $err[] = 'numero di ore';
        }
        if ($f['periodo'] === '') {
            $err[] = 'periodo';
        }
        if ($compenso === null || $compenso < 0) {
            $err[] = 'compenso';
        }
        if ($f['docente_cognome'] === '' || !filter_var($f['docente_email'], FILTER_VALIDATE_EMAIL)) {
            $err[] = "docente responsabile (dall'anagrafe o con nome, cognome ed email)";
        }
        if (!$docPid && $f['docente_cf'] !== '' && !preg_match('/^[A-Z0-9]{16}$/', $f['docente_cf'])) {
            $err[] = 'codice fiscale del docente';
        }
        if ($err) {
            return [$id, 'Controlla: ' . implode(', ', $err) . '.'];
        }
        $v = [$genere, $f['cognome'], $f['nome'], $f['luogo_nascita'], $nascita, $f['comune_residenza'], $f['indirizzo'], $f['civico'], $f['codice_fiscale'], $f['email'], $f['telefono'], $f['attivita'], $ore, $f['periodo'], $compenso,
            $docPid, $f['docente_nome'], $f['docente_cognome'], $f['docente_email'], $f['docente_cf'], $dataL];
        if ($id) {
            $this->incarichi->aggiornaBozza($id, $v);
        } else {
            $codice = 'TU-' . strtoupper(bin2hex(random_bytes(4)));
            $id = $this->incarichi->inserisci([$bando, $codice, ...$v]);
            $this->evento($id, 'creata', 'Lettera preparata');
        }

        return [$id, null];
    }

    /** Copia di una lettera (es. dopo un errore segnalato): nuova bozza con gli stessi dati. */
    public function duplica(int $id): int
    {
        $i = $this->incarichi->perId($id);
        if (!$i) {
            return 0;
        }
        [$nuovo] = $this->salva(array_merge($i, ['id' => 0]));
        if ($nuovo) {
            $this->incarichi->impostaIter((int) $nuovo, (string) ($i['iter'] ?? Costanti::ITER_PORTALE));
        }

        return (int) $nuovo;
    }

    // ==============================================================================
    // ITER: STUDENTE (SPID/CIE) → DOCENTE (PAdES) → DIRETTORE (PAdES) → OPERATORE (protocollo)
    // ==============================================================================

    /**
     * Dati che servono alla lettera e mancano o non sono validi (vuoto = pronta da inviare).
     *
     * @param array<string, mixed> $i
     * @return list<string>
     */
    public static function datiMancanti(array $i): array
    {
        $m = [];
        if (trim((string) $i['cognome']) === '' || trim((string) $i['nome']) === '') {
            $m[] = 'cognome e nome del vincitore';
        }
        if (!preg_match('/^[A-Z]{6}\d{2}[A-Z]\d{2}[A-Z]\d{3}[A-Z]$/', strtoupper((string) $i['codice_fiscale']))) {
            $m[] = 'codice fiscale del vincitore';
        }
        if (!filter_var((string) $i['email'], FILTER_VALIDATE_EMAIL)) {
            $m[] = 'email del vincitore';
        }
        if (trim((string) $i['attivita']) === '' || (float) $i['ore'] <= 0 || trim((string) $i['periodo']) === '') {
            $m[] = 'attività, ore e periodo';
        }
        if (trim((string) $i['docente_cognome']) === '' || !filter_var((string) $i['docente_email'], FILTER_VALIDATE_EMAIL)) {
            $m[] = 'docente responsabile (nome ed email)';
        }

        return $m;
    }

    /** Cambia l'iter di una lettera ancora in bozza (di solito eredita quello del bando). Ritorna un errore o null. */
    public function cambiaIter(int $id, string $iter, string $autore = ''): ?string
    {
        $i = $this->incarichi->perId($id);
        if (!$i) {
            return 'Lettera non trovata.';
        }
        if ($i['stato'] !== 'bozza') {
            return 'L\'iter si cambia solo finché la lettera è in bozza.';
        }
        $iter = Costanti::iterValido($iter);
        if ((string) $i['iter'] !== $iter) {
            $this->incarichi->impostaIter($id, $iter);
            $this->evento($id, 'iter', 'Iter cambiato in «' . Costanti::ITER[$iter][0] . '»', $autore);
        }

        return null;
    }

    /**
     * Iter per Uniticket: l'ufficio ha verificato su Uniticket che il vincitore ha preso servizio. Solo dopo si può inviargli la lettera. Ritorna un errore o null.
     */
    public function presaServizio(int $id, string $autore = ''): ?string
    {
        $i = $this->incarichi->perId($id);
        if (!$i) {
            return 'Lettera non trovata.';
        }
        if ((string) $i['iter'] !== Costanti::ITER_UNITICKET) {
            return 'La presa di servizio su Uniticket serve solo nell\'iter per Uniticket.';
        }
        if (!in_array($i['stato'], ['bozza', 'inviata'], true)) {
            return 'La lettera è già stata confermata dallo studente.';
        }
        if (!empty($i['presa_servizio_il'])) {
            return null;
        }
        $this->incarichi->segnaPresaServizio($id, $autore);
        $this->evento($id, 'presa_servizio', 'Presa di servizio su Uniticket verificata', $autore);

        return null;
    }

    /**
     * Dati della lettera per i segnaposto delle email (i valori si «ripuliscono» da soli quando entrano nel testo).
     *
     * @param array<string, mixed> $i
     * @return array<string, string>
     */
    public static function datiEmail(array $i): array
    {
        $docente = trim((string) ($i['docente_nome'] ?? '') . ' ' . (string) ($i['docente_cognome'] ?? ''));

        return [
            'tutor' => trim($i['nome'] . ' ' . $i['cognome']),
            'tutor_cn' => trim($i['cognome'] . ' ' . $i['nome']),
            'bando' => (string) ($i['bando_titolo'] ?? ''),
            'docente' => $docente,
            'docente_con_titolo' => trim((string) ($i['docente_titolo'] ?? '') . ' ' . $docente),
            'codice' => (string) ($i['codice'] ?? ''),
        ];
    }

    /** Passo 1: la lettera va allo studente (email con il link personale). Ritorna un errore o null. */
    public function invia(int $id, string $autore = ''): ?string
    {
        $i = $this->incarichi->perId($id);
        if (!$i) {
            return 'Lettera non trovata.';
        }
        if (!in_array($i['stato'], ['bozza', 'inviata'], true)) {
            return 'La lettera è già stata confermata dallo studente.';
        }
        // Le lettere create dall'import della graduatoria possono avere dati ancora da completare (codice fiscale, email, docente…)
        if ($i['stato'] === 'bozza' && ($m = self::datiMancanti($i))) {
            return 'Prima di inviare completa: ' . implode(', ', $m) . '.';
        }
        $uniticket = (string) $i['iter'] === Costanti::ITER_UNITICKET;
        if ($uniticket && empty($i['presa_servizio_il'])) {
            return 'Prima verifica su Uniticket che il vincitore abbia preso servizio e segnalo («Presa di servizio verificata»).';
        }
        $tok = $i['token_studente'] ?: bin2hex(random_bytes(20));
        $dataL = $i['data_lettera'] ?: $this->orologio->adesso()->format('Y-m-d');
        $this->incarichi->segnaInviata($id, $tok, $dataL);
        $this->notifiche->inviaModello(
            $i['email'],
            $uniticket ? 'tutorato_invito_studente_uniticket' : 'tutorato_invito_studente',
            $this->datiEmail($i),
            $this->sito->urlBase() . '/incarico.php?t=' . $tok
        );
        $this->evento($id, 'inviata', ($i['stato'] === 'inviata' ? 'Email di nuovo allo studente: ' : 'Inviata allo studente: ') . $i['email'], $autore);

        return null;
    }

    /**
     * Lo studente può confermare solo se è proprio lui (codice fiscale dell'accesso = codice fiscale della lettera) e, se richiesto, con SPID o CIE.
     * Ritorna un errore o null.
     *
     * @param array<string, mixed> $i
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $meta metodo e dati dell'autenticazione (sessione)
     */
    public function accessoValido(array $i, ?array $utente, array $meta): ?string
    {
        $cfUtente = strtoupper(trim((string) ($utente['codice_fiscale'] ?? '')));
        if ($cfUtente === '' || $cfUtente !== strtoupper($i['codice_fiscale'])) {
            return "La lettera è intestata a un'altra persona: accedi con l'identità digitale di " . $i['nome'] . ' ' . $i['cognome'] . '.';
        }
        if ($this->soloSpidCie() && !in_array($meta['metodo'] ?? '', ['spid', 'cie'], true)) {
            return "Per confermare serve l'accesso con SPID o CIE: esci e rientra scegliendo SPID o CIE.";
        }

        return null;
    }

    /** Per confermare servono SPID o CIE (INCARICHI_SOLO_SPID_CIE=0 nel .env per le prove). */
    public function soloSpidCie(): bool
    {
        $v = $this->env->valore('INCARICHI_SOLO_SPID_CIE');

        return $v === null || !in_array(strtolower($v), ['0', 'no', 'false'], true);
    }

    /**
     * Passo 2: lo studente conferma. Si genera il PDF definitivo con i dati dell'autenticazione e la lettera va al docente.
     *
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $meta
     */
    public function conferma(int $id, array $utente, array $meta): ?string
    {
        $i = $this->incarichi->perId($id);
        if (!$i || $i['stato'] !== 'inviata') {
            return 'La lettera non è in attesa della tua conferma.';
        }
        if ($err = $this->accessoValido($i, $utente, $meta)) {
            return $err;
        }
        // La dichiarazione individuale (modello N. 6) si compila prima di accettare: passi 2 e 3 (si richiede solo se la cifratura è configurata)
        if (!$this->dichiarazione->soddisfatta($id)) {
            return 'Prima di accettare compila la dichiarazione individuale: dati personali e pagamento, posizione contributiva.';
        }
        $ora = $this->orologio->adesso();
        $firma = ['metodo' => $meta['metodo'] ?? 'ateneo', 'livello' => $meta['livello'] ?? null, 'idp' => (string) ($meta['idp'] ?? ''), 'contesto' => (string) ($meta['contesto'] ?? ''),
                  'spid_code' => (string) ($meta['spid_code'] ?? ''), 'cf' => strtoupper((string) ($utente['codice_fiscale'] ?? '')), 'istante' => (string) ($meta['istante'] ?? $ora->format('c')),
                  'sessione' => (string) ($meta['sessione'] ?? ''), 'ip' => (string) ($this->client->ip() ?? ($meta['ip'] ?? '')), 'confermata_il' => $ora->format('Y-m-d H:i:s'),
                  'impronta' => $this->dati->impronta($i), 'utente_id' => (int) ($utente['id'] ?? 0)];
        [$pdf] = $this->documenti->pdfLettera($i, $firma);
        $firma['sha256_pdf'] = hash('sha256', $pdf);
        if (!$this->archivio->salvaLettera($i, $pdf, 'confermata')) {
            return 'Non è stato possibile salvare la lettera: riprova.';
        }
        $tok = bin2hex(random_bytes(20));
        $this->incarichi->segnaConfermata($id, (string) json_encode($firma, JSON_UNESCAPED_UNICODE), $tok);
        $this->creaScafis($i, $firma, $utente);
        $this->evento($id, 'confermata', 'Confermata dallo studente con ' . (Costanti::METODI_ACCESSO[$firma['metodo']] ?? $firma['metodo']) . ($firma['livello'] ? ' livello ' . $firma['livello'] : '') . ($firma['spid_code'] ? ' (spidCode ' . $firma['spid_code'] . ')' : ''), trim($i['nome'] . ' ' . $i['cognome']));
        $this->notifiche->inviaModello($i['docente_email'], 'tutorato_docente_da_firmare', $this->datiEmail($i), $this->sito->urlBase() . '/firma_incarico.php?t=' . $tok);

        return null;
    }

    /**
     * Il file della dichiarazione individuale firmata (SCAFIS) di una lettera che va a Titulus: quello che c'è oppure, per le lettere confermate quando non
     * si creava per tutte, uno fatto adesso con i dati dell'identità digitale salvati alla conferma. Null se non si può fare (dichiarazione non compilata,
     * cifratura non configurata, lettera non confermata).
     *
     * @param array<string, mixed> $i
     */
    public function dichiarazioneFirmata(array $i, ?int $utenteId = null): ?string
    {
        $file = $this->archivio->scafisCorrente($i);
        if ($file !== null) {
            return $file;
        }
        $firma = json_decode((string) ($i['studente_firma_json'] ?? ''), true);
        if (!is_array($firma) || $firma === []) {
            return null;
        }
        $pdf = $this->dichiarazione->pdfFirmato($i, $firma, ['id' => (int) $utenteId]);
        if ($pdf === null) {
            return null;
        }
        $rel = $this->salvaScafis($i, $pdf, 'Dichiarazione individuale (SCAFIS) creata all\'invio, con i dati dell\'identità digitale della conferma');

        return $rel !== null ? $this->archivio->scafisCorrente(['scafis_pdf' => $rel]) : null;
    }

    /**
     * La dichiarazione individuale (modello SCAFIS) compilata dal tutor si salva in PDF con i dati dell'identità digitale con cui ha accettato: per ogni
     * lettera, qualunque sia l'iter. Se la dichiarazione non c'è (cifratura non configurata) resta solo la lettera.
     *
     * @param array<string, mixed> $i
     * @param array<string, mixed> $firma
     * @param array<string, mixed> $utente
     */
    private function creaScafis(array $i, array $firma, array $utente): void
    {
        $pdf = $this->dichiarazione->pdfFirmato($i, $firma, $utente);
        if ($pdf === null) {
            $this->evento((int) $i['id'], 'scafis', 'Dichiarazione individuale non disponibile: nessun file SCAFIS da allegare');

            return;
        }
        $this->salvaScafis($i, $pdf, 'Dichiarazione individuale (SCAFIS) salvata con i dati dell\'identità digitale');
    }

    /** Salva il file e lo scrive nella storia della lettera. Percorso relativo o null. @param array<string, mixed> $i */
    private function salvaScafis(array $i, string $pdf, string $evento): ?string
    {
        $rel = $this->archivio->salvaScafis($i, $pdf);
        $this->evento((int) $i['id'], 'scafis', $rel !== null ? $evento : 'Il file della dichiarazione individuale (SCAFIS) non è stato salvato');

        return $rel;
    }

    /** Lo studente segnala un errore nei dati: l'operatore riceve un'email (la lettera resta da confermare). */
    public function segnala(int $id, string $testo): ?string
    {
        $i = $this->incarichi->perId($id);
        $testo = mb_substr(trim($testo), 0, 2000);
        if (!$i || $i['stato'] !== 'inviata') {
            return 'La lettera non è in attesa della tua conferma.';
        }
        if ($testo === '') {
            return 'Scrivi cosa non va.';
        }
        $this->incarichi->impostaNotaStudente($id, $testo);
        $this->evento($id, 'errore', 'Segnalazione dello studente: ' . $testo, trim($i['nome'] . ' ' . $i['cognome']));
        foreach ($this->notifiche->emailOperatori($i) as $e) {
            $this->notifiche->inviaModello($e, 'tutorato_segnalazione_errore', $this->datiEmail($i) + ['nota' => $testo], $this->sito->urlBase() . '/admin/tutorato.php?incarico=' . (int) $i['id']);
        }

        return null;
    }

    /**
     * Passo 3 o 4: firma PAdES del docente (stato «confermata») o del direttore (stato «firmata_docente»). $pdf = file firmato.
     */
    public function registraFirma(int $id, string $ruolo, string $pdf, string $come = 'caricamento'): ?string
    {
        $i = $this->incarichi->perId($id);
        $atteso = ['docente' => 'confermata', 'direttore' => 'firmata_docente'][$ruolo] ?? null;
        // senza il link del Direttore la lettera aspetta l'iter in Titulus: nel portale il Direttore non la firma
        if (!$i || !$atteso || $i['stato'] !== $atteso || ($ruolo === 'direttore' && (string) $i['token_direttore'] === '')) {
            return 'La lettera non è in attesa di questa firma.';
        }
        $cor = $this->archivio->pdfCorrente($i);
        if (!$cor) {
            return 'Manca il PDF della lettera.';
        }
        [$err, $info] = $this->verifica->verifica((string) file_get_contents($cor), $pdf, $ruolo === 'docente' ? (string) $i['docente_cf'] : (string) $i['direttore_cf']);
        if ($err) {
            return $err;
        }
        $come .= ($info['nome'] !== '' ? ', certificato di ' . $info['nome'] . ($info['cf'] !== '' ? ' (' . $info['cf'] . ')' : '') . ($info['emittente'] !== '' ? ' rilasciato da ' . $info['emittente'] : '') : '')
               . ($info['integra'] === true ? ', firma integra' : '');
        if (!$this->archivio->salvaLettera($i, $pdf, 'firmata_' . $ruolo)) {
            return 'Non è stato possibile salvare il PDF firmato.';
        }
        $chi = $ruolo === 'docente' ? 'Prof. ' . trim($i['docente_nome'] . ' ' . $i['docente_cognome']) : 'Prof. ' . $i['direttore_nome'];
        if ($ruolo === 'docente') {
            $conIter = $this->iterAttivo !== null && ($this->iterAttivo)();
            $tok = $conIter ? null : bin2hex(random_bytes(20));
            $this->incarichi->segnaFirmataDocente($id, $tok);
            $this->evento($id, 'firma_docente', "Firmata in PAdES dal docente ($come)", $chi);
            if ($tok !== null) {
                $this->avvisaDirettore($i, $tok, $chi);
            } elseif ($this->avviaIter !== null) {
                ($this->avviaIter)($id);
            }
        } else {
            $this->incarichi->segnaFirmataDirettore($id);
            $this->evento($id, 'firma_direttore', "Firmata in PAdES dal direttore ($come)", $chi);
            // L'incarico è perfezionato: il tutor può segnare le ore nel registro delle attività
            $this->notifiche->inviaModello($i['email'], 'tutorato_tutor_registro_aperto', $this->datiEmail($i), $this->sito->urlBase() . '/registro_tutorato.php?id=' . $id);
            // All'operatore non scrive qui: se il protocollo in Titulus parte da solo lo avvisa il protocollo («lettera protocollata»),
            // altrimenti chi ha chiamato la firma lo avvisa con avvisaDaProtocollare().
        }

        return null;
    }

    /**
     * La lettera firmata dal docente va al Direttore nel portale: la riserva quando Titulus rifiuta l'iter ($riserva = il suo messaggio), oppure la scelta
     * dell'ufficio quando la regola non è più in azione «iter». Ritorna un errore o null.
     */
    public function passaAlDirettore(int $id, string $riserva = '', string $autore = ''): ?string
    {
        $i = $this->incarichi->perId($id);
        $tok = bin2hex(random_bytes(20));
        if (!$i || !$this->incarichi->segnaAlDirettore($id, $tok, $riserva)) {
            return 'La lettera non è in attesa del Direttore: ricarica la pagina.';
        }
        $this->evento($id, 'iter', $riserva !== '' ? 'Titulus non ha avviato l\'iter (' . $riserva . '): la lettera passa alla firma del Direttore nel portale' : 'Mandata alla firma del Direttore nel portale', $autore);
        $this->avvisaDirettore($i, $tok, 'Prof. ' . trim($i['docente_nome'] . ' ' . $i['docente_cognome']));

        return null;
    }

    /** Respinta in Titulus: torna all'ufficio con il motivo; studente e docente non sono avvisati. */
    public function respintaInTitulus(int $id, string $motivo): ?string
    {
        // se non è (più) in firma in Titulus nella lettera non c'è niente da cambiare
        if ($this->incarichi->tornaDaInviare($id, $motivo !== '' ? $motivo : 'Respinta in Titulus')) {
            $this->evento($id, 'respinta', 'Respinta in Titulus: ' . $motivo, '');
        }

        return null;
    }

    /** In Titulus la lettera non c'è (esito incerto verificato dall'ufficio): torna da inviare. */
    public function nonInTitulus(int $id, string $autore = ''): void
    {
        if ($this->incarichi->tornaDaInviare($id)) {
            $this->evento($id, 'iter', 'In Titulus non c\'è: da inviare di nuovo al protocollo', $autore);
        }
    }

    /**
     * Il Direttore ha firmato in Titulus: la lettera diventa quel file, si apre il registro al tutor e si registra il protocollo come sempre (copia allo studente,
     * avviso all'ufficio). Si può richiamare: una lettera già registrata con lo stesso numero non si tocca e nessuna email riparte.
     */
    public function concludiInTitulus(int $id, string $pdf, string $numero, ?string $data, string $repertorio, bool $inviaCopia, string $autore): ?string
    {
        $i = $this->incarichi->perId($id);
        $numero = mb_substr(trim($numero), 0, 100);
        if (!$i) {
            return 'Lettera non trovata.';
        }
        if ($i['stato'] === 'protocollata' && !empty($i['iter_il']) && (string) $i['protocollo'] === $numero) {
            return null;
        }
        // «ripresa»: la registrazione si era fermata a metà (firmata in Titulus ma non protocollata nel portale)
        $ripresa = $i['stato'] === 'firmata' && !empty($i['iter_il']) && (string) $i['iter_riserva'] === '';
        if ($i['stato'] !== 'in_titulus' && !$ripresa) {
            return 'La lettera non risulta in firma in Titulus: controllala dal pannello del tutorato.';
        }
        if ($numero === '') {
            return 'Scrivi il numero di protocollo.';
        }
        if (!$ripresa) {
            if (!$this->archivio->salvaLettera($i, $pdf, 'titulus')) {
                return 'Non è stato possibile salvare il PDF firmato in Titulus: riprova tra poco.';
            }
            if (!$this->incarichi->segnaFirmataInTitulus($id, $repertorio)) {
                return 'La lettera è cambiata nel frattempo: ricarica la pagina.';
            }
            $this->evento($id, 'firma_direttore', 'Firmata dal Direttore in Titulus' . ($repertorio !== '' ? ', repertorio ' . $repertorio : ''), 'Prof. ' . $i['direttore_nome']);
            // L'incarico è perfezionato: il tutor può segnare le ore nel registro delle attività
            $this->notifiche->inviaModello($i['email'], 'tutorato_tutor_registro_aperto', $this->datiEmail($i), $this->sito->urlBase() . '/registro_tutorato.php?id=' . $id);
        }

        return $this->protocolla($id, $numero, $data, $inviaCopia, $autore);
    }

    /** La lettera ha tutte le firme ma il protocollo non è partito da solo: l'operatore la protocolla dal pannello. */
    public function avvisaDaProtocollare(int $id): void
    {
        $i = $this->incarichi->perId($id);
        if (!$i || (string) $i['stato'] !== 'firmata') {
            return;
        }
        foreach ($this->notifiche->emailOperatori($i) as $e) {
            $this->notifiche->inviaModello($e, 'tutorato_operatore_da_protocollare', $this->datiEmail($i), $this->sito->urlBase() . '/admin/tutorato.php?incarico=' . $id);
        }
    }

    /** Ultimo passo: l'operatore registra il protocollo. $inviaCopia = la lettera protocollata va anche allo studente. */
    public function protocolla(int $id, string $prot, ?string $data, bool $inviaCopia, string $autore = ''): ?string
    {
        $i = $this->incarichi->perId($id);
        $prot = mb_substr(trim($prot), 0, 100);
        if (!$i || !in_array($i['stato'], ['firmata', 'protocollata'], true)) {
            return 'La lettera non ha ancora tutte le firme.';
        }
        if ($prot === '') {
            return 'Scrivi il numero di protocollo.';
        }
        $data = $data && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) ? $data : $this->orologio->adesso()->format('Y-m-d');
        $this->incarichi->segnaProtocollata($id, $prot, $data);
        $this->evento($id, 'protocollata', 'Protocollo ' . $prot . ' del ' . date('d/m/Y', (int) strtotime($data)), $autore);
        // La copia con la segnatura: l'originale firmato resta quello di Titulus, questa è per il tutor e per chi la allega al ticket
        $segnata = $this->archivio->salvaCopiaSegnata($i, $prot, $data);
        $this->evento($id, 'segnatura', $segnata !== null ? 'Creata la copia della lettera con la segnatura di protocollo' : 'Copia con la segnatura non creata (il PDF non lo permette): vale la lettera firmata', $autore);
        $f = $segnata !== null ? $this->archivio->segnatoCorrente(['file_segnato' => $segnata] + $i) : $this->archivio->pdfCorrente($i);
        if ($inviaCopia && $f) {
            $this->notifiche->inviaModello(
                $i['email'],
                'tutorato_copia_protocollata',
                $this->datiEmail($i) + ['protocollo' => $prot, 'data' => date('d/m/Y', (int) strtotime($data))],
                '',
                [['path' => $f, 'nome' => DatiLettera::nomeFile($i, $segnata !== null ? 'protocollata' : 'firmata')]]
            );
            $this->evento($id, 'copia', 'Copia della lettera firmata inviata allo studente', $autore);
        }
        // Iter per Uniticket, protocollo preso dal portale: l'operatore sa che può scaricare lettera e dichiarazione per il ticket
        if ((string) $i['iter'] === Costanti::ITER_UNITICKET && $autore === ProtocolloAutomaticoLettera::AUTORE) {
            foreach ($this->notifiche->emailOperatori($i) as $e) {
                $this->notifiche->inviaModello(
                    $e,
                    'tutorato_gestore_protocollata',
                    $this->datiEmail($i) + ['protocollo' => $prot, 'data' => date('d/m/Y', (int) strtotime($data))],
                    $this->sito->urlBase() . '/admin/tutorato.php?incarico=' . $id
                );
            }
        }

        return null;
    }

    public function annulla(int $id, string $motivo, string $autore = ''): ?string
    {
        $i = $this->incarichi->perId($id);
        if (!$i || in_array($i['stato'], ['protocollata', 'annullata'], true)) {
            return 'La lettera non si può annullare.';
        }
        if ($i['stato'] === 'in_titulus') {
            return 'La lettera è in firma in Titulus: aspetta l\'esito, oppure falla respingere lì e premi «Respinto».';
        }
        $this->incarichi->annulla($id);
        $this->evento($id, 'annullata', 'Annullata' . (trim($motivo) !== '' ? ': ' . mb_substr(trim($motivo), 0, 500) : ''), $autore);

        return null;
    }

    /** @param array<string, mixed> $i */
    private function avvisaDirettore(array $i, string $token, string $docente): void
    {
        $this->notifiche->inviaModello($i['direttore_email'], 'tutorato_direttore_da_firmare', $this->datiEmail($i) + ['docente_chi' => $docente], $this->sito->urlBase() . '/firma_incarico.php?t=' . $token);
    }

    /**
     * Chi deve firmare con il link: il docente o il direttore riconosciuti dall'accesso (email, codice fiscale o scheda dell'anagrafe).
     *
     * @param array<string, mixed> $i
     * @param array<string, mixed>|null $u
     */
    public function firmatario(array $i, string $ruolo, ?array $u): bool
    {
        if (!$u || empty($u['id'])) {
            return false;
        }
        $email = (string) \App\Auth\UtenteRepository::emailVerificata($u);   // un'email scelta a mano e non confermata non vale (il codice fiscale e la scheda sì)
        $cf = strtoupper(trim((string) ($u['codice_fiscale'] ?? '')));
        $pid = (string) ($u['persona_id'] ?? '');
        [$e, $c, $p] = $ruolo === 'docente' ? [$i['docente_email'], $i['docente_cf'], $i['docente_persona_id']] : [$i['direttore_email'], $i['direttore_cf'], $i['direttore_persona_id']];

        return ($email !== '' && $email === strtolower((string) $e)) || ($cf !== '' && $cf === strtoupper((string) $c)) || ($pid !== '' && $pid === (string) $p);
    }
}
