<?php

declare(strict_types=1);

namespace App\Firme;

use App\Auth\UtenteRepository;
use App\Core\Ambiente;
use App\Core\File;
use App\Core\IndirizzoClient;
use App\Core\Sito;
use App\Infrastructure\Audit\AuditLog;
use App\Infrastructure\Storage\Upload;
use App\Sistema\FileEnv;
use RuntimeException;
use Throwable;
use Unical\USign\ClienteUSign;
use Unical\USign\ConfigUSign;
use Unical\USign\ErroreUSign;
use Unical\USign\FileCaricato;
use Unical\USign\FileDaFirmare;
use Unical\USign\RichiestaProcesso;
use Unical\USign\ServizioFirmaAsincrona;
use Unical\USign\StatoProcesso;

/**
 * La firma remota U-Sign dalla scrivania delle firme: avvia() crea su U-Sign un processo con i documenti scelti e dà il link dove firmare;
 * aggiorna() chiede a U-Sign come è andata e registra i PDF firmati con la stessa funzione di un PDF caricato a mano (DocumentoDaFirmare::$registra),
 * che controlla che sia lo stesso PDF con una firma in più. Il server del portale non vede mai PIN né OTP.
 *
 * «Firma qui» (USIGN_FIRMA_QUI=1): avvia(..., qui: true) crea un processo sincrono, non assegnato, e il token va alla pagina di chi firma,
 * che lo passa all'SDK JavaScript di Cineca; PIN e OTP si scrivono nel riquadro di Cineca. La registrazione è la stessa.
 *
 * Si accende con USIGN_URL, USIGN_UTENTE e USIGN_PASSWORD nel file .env; senza, è spenta e non dà errori.
 * Il token di processo è un segreto (con il token si scaricano i file senza password): non va in log, registro, messaggi, indirizzi o moduli.
 * Esce da qui e dal repository solo verso la schermata «Firma qui» della persona a cui appartiene (avvia con qui, perFirmareQui).
 */
final class FirmaRemota
{
    public const DIR = 'uploads/firma_remota/';
    public const MAX_DOCUMENTI = 20;
    /** Peso complessivo dei PDF di una richiesta (stanno tutti insieme in memoria mentre si caricano). */
    public const MAX_TOTALE = 60 * 1024 * 1024;
    /** Giri del cron falliti di fila dopo i quali la persona viene avvisata (circa un giorno, uno ogni 15 minuti); si continua a controllare. */
    public const TENTATIVI_AVVISO = 96;
    public const ORE_CACHE = 24;
    public const MINUTI_BLOCCO = 15;
    /** Una firma «qui» lasciata a metà: dopo questi minuti il processo si elimina su U-Sign e i documenti tornano da firmare. */
    public const MINUTI_QUI = 30;
    /** Oltre questa età il riquadro non si riapre (si rifà la richiesta): lascia almeno 10 minuti per PIN e codice prima che la pulizia lo cancelli. */
    public const MINUTI_RIPRESA = 20;
    private const NOME_MITTENTE = 'MyDiBEST';
    /** Il modo in cui U-Sign dice che il processo non c'è più. */
    private const PROCESSO_SPARITO = '/process not found|any process was found|process.{0,100}(doesn\'t|does not)\s+exists?/is';

    public function __construct(
        private FirmaRemotaRepository $repo,
        private FabbricaClienteUSign $fabbrica,
        private FileEnv $env,
        private Ambiente $ambiente,
        private ScrivaniaFirme $scrivania,
        private UtenteRepository $utenti,
        private AuditLog $audit,
        private IndirizzoClient $richiedente,
        private Upload $upload,
        private Sito $sito,
        private string $cartella = self::DIR,
    ) {
    }

    /** Il .env ha i tre valori e, nell'ambiente di prova, l'indirizzo è di pre-produzione. */
    public function configurata(): bool
    {
        return $this->configurazione() !== null;
    }

    /**
     * Questa persona può firmare con U-Sign? Lo dice U-Sign (certificato valido) per l'email verificata dell'account; la risposta vale 24 ore.
     * Se U-Sign non risponde: no, e si richiede la volta dopo.
     *
     * @param array<string, mixed> $utente riga di utenti
     */
    public function disponibile(array $utente): bool
    {
        $uid = (int) ($utente['id'] ?? 0);
        // Solo un'email verificata: con una scritta a mano il processo finirebbe a chiunque ne sia il titolare
        $email = UtenteRepository::emailVerificata($utente);
        if ($uid <= 0 || $email === null || !$this->configurata()) {
            return false;
        }
        try {
            $puo = $this->repo->puoFirmareInCache($uid, self::ORE_CACHE);
            if ($puo === null) {
                $u = $this->cliente()->utente($email);
                $puo = $u !== null && $u->puoFirmare();
                $this->repo->ricordaPuoFirmare($uid, $puo);
            }

            return $puo;
        } catch (Throwable $e) {
            error_log('[FirmaRemota] controllo dell\'utente ' . $uid . ': ' . ErroreUSign::maschera($e->getMessage()));

            return false;
        }
    }

    /** «Firma qui» è accesa (USIGN_FIRMA_QUI=1) e la firma con U-Sign è configurata. */
    public function quiAccesa(): bool
    {
        return $this->configurata() && $this->valore('USIGN_FIRMA_QUI') === '1';
    }

    /** @param array<string, mixed> $utente riga di utenti */
    public function quiDisponibile(array $utente): bool
    {
        return $this->quiAccesa() && $this->disponibile($utente);
    }

    /**
     * Dove sta l'SDK di Cineca per «Firma qui»: base = USIGN_URL senza la barra finale, origine = solo schema e server (per la Content-Security-Policy).
     *
     * @return array{base: string, origine: string}|null null = firma remota spenta
     */
    public function indirizzoSdk(): ?array
    {
        $config = $this->configurazione()[0] ?? null;
        if ($config === null) {
            return null;
        }
        $porta = parse_url($config->urlBase, PHP_URL_PORT);

        return [
            'base' => rtrim($config->urlBase, '/'),
            'origine' => 'https://' . strtolower((string) parse_url($config->urlBase, PHP_URL_HOST)) . (is_int($porta) ? ':' . $porta : ''),
        ];
    }

    /**
     * Il token di una firma «qui» ancora aperta della persona, per riaprire il riquadro senza creare un altro processo.
     *
     * @param array<string, mixed> $utente riga di utenti
     */
    public function perFirmareQui(int $processoId, array $utente): ?string
    {
        if (!$this->quiDisponibile($utente)) {
            return null;
        }
        $p = $this->repo->perId($processoId);
        $sua = $p !== null && (int) $p['utente_id'] === (int) $utente['id'];

        return $sua && $p['modo'] === 'qui' && $p['stato'] === 'aperto' ? (string) $p['token'] : null;
    }

    /**
     * Com'è messa una richiesta della persona. Senza il token.
     *
     * @return array{stato: string, modo: string, creato_il: string, titoli: list<string>, chiavi: list<string>, registrati: int}|null null = non è sua
     */
    public function richiesta(int $processoId, int $utenteId): ?array
    {
        $p = $this->repo->perId($processoId);
        if ($p === null || $utenteId <= 0 || (int) $p['utente_id'] !== $utenteId) {
            return null;
        }
        $file = $this->repo->file($processoId);

        return [
            'stato' => (string) $p['stato'],
            'modo' => (string) $p['modo'],
            'creato_il' => (string) $p['creato_il'],
            'titoli' => array_map(static fn (array $f): string => (string) ($f['titolo'] !== '' ? $f['titolo'] : $f['nome_file']), $file),
            'chiavi' => array_map(static fn (array $f): string => $f['tipo'] . ':' . (int) $f['documento_id'], $file),
            'registrati' => count(array_filter($file, static fn (array $f): bool => $f['esito'] === 'registrato')),
        ];
    }

    /**
     * Crea il processo di firma con i documenti scelti e restituisce il link dove firmare. U-Sign manda da sé l'email alla persona.
     *
     * Con $qui il processo è sincrono e non si assegna a nessuno (niente email né link): tornano anche processoId e token, che il chiamante
     * deve dare solo alla schermata di firma.
     *
     * @param array<string, mixed> $utente riga di utenti
     * @param list<DocumentoDaFirmare> $documenti presi dalla scrivania della persona
     * @return array{link: ?string, errore: ?string, processoId?: int, token?: string}
     */
    public function avvia(array $utente, array $documenti, bool $qui = false): array
    {
        $no = static fn (string $errore): array => ['link' => null, 'errore' => $errore];
        if (!($qui ? $this->quiDisponibile($utente) : $this->disponibile($utente))) {
            return $no(($qui ? 'La firma qui' : 'La firma con U-Sign') . ' non è disponibile per il tuo account.');
        }
        $unici = [];
        foreach ($documenti as $d) {
            $unici[$d->nomeFile] = $d;
        }
        $documenti = array_values($unici);
        if ($documenti === []) {
            return $no('Seleziona almeno un documento da firmare.');
        }
        if (count($documenti) > self::MAX_DOCUMENTI) {
            return $no('Con U-Sign si firmano al massimo ' . self::MAX_DOCUMENTI . ' documenti per volta.');
        }
        $totale = 0;
        foreach ($documenti as $d) {
            $dimensione = $d->percorso !== null && is_file($d->percorso) && is_readable($d->percorso) ? (int) filesize($d->percorso) : 0;
            if ($d->registra === null || $dimensione === 0) {
                return $no('Il PDF di «' . $d->titolo . '» non è disponibile: apri la sua pagina di firma.');
            }
            if ($dimensione > RicaricaFirmati::MAX_FILE) {
                return $no('Il PDF di «' . $d->titolo . '» è troppo grande (massimo 30 MB).');
            }
            if ($this->repo->inProcessoAperto($d->tipo, $d->id)) {
                return $no('«' . $d->titolo . '» è già in firma su U-Sign: firmalo da lì oppure annulla quella richiesta.');
            }
            $totale += $dimensione;
        }
        if ($totale > self::MAX_TOTALE) {
            return $no('I documenti scelti superano insieme i 60 MB: mandali a U-Sign in più richieste, meno per volta.');
        }

        $uid = (int) $utente['id'];
        $titoli = array_map(static fn (DocumentoDaFirmare $d): string => $d->titolo, $documenti);
        try {
            $cliente = $this->cliente();
            $richiesta = new RichiestaProcesso(
                nome: 'MyDiBEST — ' . (count($documenti) === 1 ? '1 documento da firmare' : count($documenti) . ' documenti da firmare'),
                email: (string) UtenteRepository::emailVerificata($utente),
                descrizione: mb_substr(implode('; ', $titoli), 0, 1000),
                mittente: self::NOME_MITTENTE,
                asincrono: !$qui,
            );
            $file = array_map(static fn (DocumentoDaFirmare $d): FileDaFirmare => new FileDaFirmare($d->nomeFile, (string) file_get_contents((string) $d->percorso)), $documenti);
            $servizio = new ServizioFirmaAsincrona($cliente);
            $processo = $qui ? $servizio->prepara($richiesta, $file) : $servizio->avvia($richiesta, $file);
        } catch (Throwable $e) {
            error_log('[FirmaRemota] avvio: ' . ErroreUSign::maschera($e->getMessage()));

            return $no($e instanceof ErroreUSign ? $e->getMessage() : 'Non è stato possibile avviare la firma con U-Sign: riprova.');
        }

        // fileIds ha lo stesso ordine dei file consegnati: il numero i è il documento i
        $nonFirmabili = [];
        $righe = [];
        foreach ($processo->fileIds as $i => $fileId) {
            $avviso = $processo->avvisi[$fileId] ?? '';
            if (str_contains($avviso, FileCaricato::PDF_BLOCCATO) || str_contains($avviso, FileCaricato::PDF_CIFRATO)) {
                $nonFirmabili[] = '«' . $documenti[$i]->titolo . '»';
            }
            $righe[] = ['file_id' => $fileId, 'tipo' => $documenti[$i]->tipo, 'documento_id' => $documenti[$i]->id, 'nome_file' => $documenti[$i]->nomeFile, 'titolo' => $documenti[$i]->titolo];
        }
        if ($nonFirmabili !== []) {
            $this->eliminaOrfano($cliente, $processo->token);

            return $no('U-Sign non può firmare ' . implode(', ', $nonFirmabili) . ': il PDF è protetto o bloccato da una firma precedente. Firma questi documenti dalla loro pagina e riprova con gli altri.');
        }

        // Il link finisce nella pagina: solo https, e mai se contenesse il token (U-Sign oggi non ce lo mette). Senza link si firma da quello dell'email
        $link = str_starts_with($processo->link, 'https://') && !str_contains($processo->link, $processo->token) ? $processo->link : '';
        try {
            $id = $this->repo->crea($processo->token, $uid, $link, $righe, $qui ? 'qui' : 'pagina');
        } catch (Throwable $e) {
            error_log('[FirmaRemota] salvataggio del processo: ' . ErroreUSign::maschera($e->getMessage(), [$processo->token]));
            $this->eliminaOrfano($cliente, $processo->token);

            return $no('Non è stato possibile registrare la richiesta di firma: riprova.');
        }
        $this->annota($uid, 'Firma con U-Sign avviata', ['Processo' => $id, 'Documenti' => implode('; ', $titoli)] + ($qui ? ['Dove' => 'nel portale'] : []));

        return ['link' => $link, 'errore' => null] + ($qui ? ['processoId' => $id, 'token' => $processo->token] : []);
    }

    /**
     * Chiede a U-Sign lo stato dei processi aperti (di una persona, o di tutti) e registra i documenti firmati. Non lancia eccezioni.
     *
     * Senza persona è il giro del cron: solo i suoi controlli falliti si contano nei tentativi.
     *
     * @return int processi chiusi in questo giro (firmati, rifiutati, scaduti o cancellati)
     */
    public function aggiorna(?int $utenteId = null, int $massimo = 50): int
    {
        return $this->controlla(fn (): array => $this->repo->daControllare($utenteId, $massimo, self::MINUTI_QUI), $utenteId === null);
    }

    /**
     * Come aggiorna(), per una sola richiesta della persona (se non è più aperta, non fa niente). Non lancia eccezioni.
     *
     * @return bool false se la richiesta non è di questa persona (o non si riesce a leggerla)
     */
    public function aggiornaUno(int $processoId, int $utenteId): bool
    {
        try {
            $p = $this->repo->perId($processoId);
        } catch (Throwable $e) {
            error_log('[FirmaRemota] processo ' . $processoId . ': ' . ErroreUSign::maschera($e->getMessage()));

            return false;
        }
        if ($p === null || $utenteId <= 0 || (int) $p['utente_id'] !== $utenteId) {
            return false;
        }
        $this->controlla(static fn (): array => [$p], false);

        return true;
    }

    /**
     * Prenota e raccoglie uno per uno i processi indicati; quelli non aperti si saltano.
     *
     * @param \Closure(): list<array<string, mixed>> $quali righe con id, token e utente_id (e qui_scaduto), chieste dopo aver liberato i processi interrotti
     * @return int processi chiusi
     */
    private function controlla(\Closure $quali, bool $delCron): int
    {
        try {
            if (!$this->configurata()) {
                return 0;
            }
            $cliente = $this->cliente();
            $this->repo->liberaInterrotti(self::MINUTI_BLOCCO);
            $processi = $quali();
        } catch (Throwable $e) {
            error_log('[FirmaRemota] aggiornamento: ' . ErroreUSign::maschera($e->getMessage()));

            return 0;
        }
        $chiusi = 0;
        foreach ($processi as $p) {
            $id = (int) $p['id'];
            try {
                if ($this->repo->prenota($id) && $this->raccogli($cliente, $p)) {
                    $chiusi++;
                }
            } catch (Throwable $e) {
                if ($this->nonRiuscito($id, $e, (string) $p['token'], $delCron)) {
                    $chiusi++;
                }
            }
        }

        return $chiusi;
    }

    /**
     * Annulla una richiesta di firma propria, aperta o rifiutata: si cancella anche su U-Sign. Prima si chiede lo stato: se la persona nel
     * frattempo ha firmato non si cancella niente e i documenti si registrano come in aggiorna().
     *
     * @param array<string, mixed> $utente riga di utenti
     * @return array{errore: ?string, messaggio: ?string} uno dei due: l'errore, oppure com'è andata
     */
    public function annulla(int $processoId, array $utente): array
    {
        $no = static fn (string $errore): array => ['errore' => $errore, 'messaggio' => null];
        $uid = (int) ($utente['id'] ?? 0);
        $p = $this->repo->perId($processoId);
        if ($p === null || $uid <= 0 || (int) $p['utente_id'] !== $uid) {
            return $no('Richiesta di firma non trovata.');
        }
        $prima = (string) $p['stato'];
        if (!in_array($prima, ['aperto', 'rifiutato'], true)) {
            return $no('Questa richiesta di firma non si può più annullare.');
        }
        if (!$this->configurata()) {
            return $no('La firma con U-Sign non è disponibile in questo momento.');
        }
        if (!$this->repo->prenota($processoId, $prima)) {
            return $no('Il portale sta controllando proprio ora questa richiesta: riprova tra poco.');
        }
        $token = (string) $p['token'];
        try {
            $cliente = $this->cliente();
            if ($cliente->stato($token)->valore === StatoProcesso::FIRMATO) {
                return $this->giaFirmata($cliente, $p);
            }
            $cliente->elimina($token);
        } catch (Throwable $e) {
            // Se su U-Sign non c'è più, l'annullamento è già fatto
            if (!$this->sparito($e)) {
                $this->repo->rilascia($processoId, $prima);
                error_log('[FirmaRemota] annullamento del processo ' . $processoId . ': ' . ErroreUSign::maschera($e->getMessage(), [$token]));

                return $no('U-Sign non ha annullato la richiesta: riprova tra poco.');
            }
        }
        $this->repo->chiudi($processoId, 'annullato');
        $this->annota($uid, 'Firma con U-Sign annullata', ['Processo' => $processoId]);

        return ['errore' => null, 'messaggio' => 'Richiesta di firma annullata.'];
    }

    /**
     * Annullamento di una richiesta che su U-Sign è già firmata: si raccoglie e si registra. Non lancia eccezioni.
     *
     * @param array<string, mixed> $p processo prenotato
     * @return array{errore: ?string, messaggio: ?string}
     */
    private function giaFirmata(ClienteUSign $cliente, array $p): array
    {
        $id = (int) $p['id'];
        try {
            $this->raccogli($cliente, $p);
        } catch (Throwable $e) {
            $this->nonRiuscito($id, $e, (string) $p['token'], false);

            return ['errore' => 'Su U-Sign risulta già firmata, quindi non si annulla; il portale però non è riuscito a registrare tutti i documenti: riprova tra poco.', 'messaggio' => null];
        }
        $altri = array_filter($this->repo->file($id), static fn (array $f): bool => $f['esito'] !== 'registrato');

        return ['errore' => null, 'messaggio' => $altri === []
            ? 'Avevi già firmato su U-Sign: la richiesta non si annulla e i documenti sono stati firmati e registrati.'
            : 'Avevi già firmato su U-Sign: la richiesta non si annulla. Non è stato possibile registrare tutti i documenti: controlla il riquadro delle richieste.'];
    }

    /** Quanti documenti di questa persona sono stati registrati da U-Sign, in tutto. */
    public function registrati(int $utenteId): int
    {
        return $this->repo->registrati($utenteId);
    }

    /**
     * Le richieste di firma che la persona deve ancora seguire (aperte, rifiutate, con un file non registrato). Senza il token.
     *
     * @return list<array<string, mixed>>
     */
    public function inAttesa(int $utenteId): array
    {
        return $this->repo->inAttesa($utenteId);
    }

    /**
     * Un processo prenotato: chiede lo stato e agisce di conseguenza.
     *
     * @param array<string, mixed> $p
     * @return bool il processo è chiuso
     */
    private function raccogli(ClienteUSign $cliente, array $p): bool
    {
        $id = (int) $p['id'];
        $raccolta = (new ServizioFirmaAsincrona($cliente))->raccogli((string) $p['token']);
        $stato = $raccolta->stato;
        switch ($stato->valore) {
            case StatoProcesso::FIRMATO:
                $firmati = [];
                foreach ($raccolta->firmati as $f) {
                    $firmati[$f->fileId] = $f->dati;
                }
                $this->registraFirmati($id, (int) $p['utente_id'], $firmati);
                $this->repo->chiudi($id, 'firmato', $stato->grezzo);

                return true;
            case StatoProcesso::RIFIUTATO:
                $ultimo = $stato->rifiuti === [] ? '' : $stato->rifiuti[array_key_last($stato->rifiuti)]['motivo'];
                $this->repo->chiudi($id, 'rifiutato', $stato->grezzo, $ultimo);

                return true;
            case StatoProcesso::SCADUTO:
            case StatoProcesso::ELIMINATO:
                $this->repo->chiudi($id, 'chiuso', $stato->grezzo);

                return true;
            default:
                // Una firma «qui» lasciata a metà: nessuno la riprenderà, i documenti tornano da firmare
                if (!empty($p['qui_scaduto'])) {
                    $this->eliminaScaduto($cliente, $p);

                    return true;
                }
                $this->repo->ancoraAperto($id, $stato->grezzo);

                return false;
        }
    }

    /**
     * Elimina su U-Sign un processo prenotato e lo chiude come annullato. Se U-Sign non risponde l'eccezione esce e si riprova al giro dopo.
     *
     * @param array<string, mixed> $p
     */
    private function eliminaScaduto(ClienteUSign $cliente, array $p): void
    {
        try {
            $cliente->elimina((string) $p['token']);
        } catch (Throwable $e) {
            if (!$this->sparito($e)) {
                throw $e;
            }
        }
        $this->repo->chiudi((int) $p['id'], 'annullato');
        $this->annota((int) $p['utente_id'], 'Firma con U-Sign annullata', ['Processo' => (int) $p['id'], 'Motivo' => 'non completata nel portale entro ' . self::MINUTI_QUI . ' minuti']);
    }

    /**
     * Registra i PDF firmati sui documenti, abbinati per identificativo del file. Quelli già trattati (giro interrotto a metà) si saltano;
     * di quelli che non si registrano si conserva una copia per il controllo a mano. Un guasto (documenti non leggibili, copia non scritta) lascia
     * il file «in attesa»: gli altri si trattano lo stesso, poi l'eccezione esce e il processo si riprova al giro dopo.
     *
     * @param array<int|string, string> $firmati identificativo del file => PDF firmato
     */
    private function registraFirmati(int $processoId, int $utenteId, array $firmati): void
    {
        $guasto = null;
        foreach ($this->repo->file($processoId) as $riga) {
            if ($riga['esito'] !== 'attesa') {
                continue;
            }
            $dati = $firmati[(string) $riga['file_id']] ?? null;
            if ($dati === null) {
                $this->repo->esitoFile((int) $riga['id'], 'errore', 'U-Sign non ha restituito il file firmato.');
                continue;
            }
            try {
                [$esito, $messaggio, $d] = $this->registraUno($utenteId, $riga, $dati);
                $copia = $esito === 'registrato' ? null : $this->salvaCopia($processoId, (string) $riga['nome_file'], $dati);
            } catch (Throwable $e) {
                $guasto ??= $e;
                continue;
            }
            $this->repo->esitoFile((int) $riga['id'], $esito, $messaggio, $copia);
            if ($esito === 'registrato' && $d !== null) {
                $this->annota($utenteId, 'Firma registrata da U-Sign', ['Processo' => $processoId, 'Tipo' => $d->tipo, 'Documento' => $d->id, 'Titolo' => $d->titolo]);
            }
        }
        if ($guasto !== null) {
            throw $guasto;
        }
    }

    /**
     * Ritrova il documento nella scrivania di oggi della persona e lo registra.
     *
     * @param array<string, mixed> $riga riga di firma_remota_file
     * @return array{0: string, 1: string, 2: ?DocumentoDaFirmare} esito (registrato|scartato|errore), messaggio, documento
     * @throws Throwable i documenti della persona non si possono leggere: non si può dire se il documento aspetta ancora
     */
    private function registraUno(int $utenteId, array $riga, string $pdf): array
    {
        $utente = $this->utenti->perId($utenteId) ?? throw new RuntimeException('Non è stato possibile leggere l\'account di chi firma.');
        $documenti = $this->scrivania->documentiDi($utente, (string) $riga['tipo']);
        // Tipo e numero non bastano: di una lettera di tutorato ci sono più documenti (lettera, Direttore, fine attività). Conta l'inizio del nome del file
        $chiave = DocumentoDaFirmare::chiaveDaNome((string) $riga['nome_file']);
        $documenti = array_values(array_filter($documenti, static fn (DocumentoDaFirmare $d): bool => $d->chiave() === $chiave));
        $d = ScrivaniaFirme::trova($documenti, (string) $riga['tipo'], (int) $riga['documento_id']);
        if ($d === null || $d->registra === null) {
            return ['scartato', 'Non è più tra i documenti che aspettano la tua firma (forse è già stato firmato).', null];
        }
        try {
            $errore = ($d->registra)($pdf);
        } catch (Throwable $e) {
            error_log('[FirmaRemota] registrazione (' . $d->tipo . ' ' . $d->id . '): ' . $e->getMessage());
            $errore = 'Errore imprevisto durante la registrazione: controlla la pagina di firma del documento.';
        }

        return $errore === null ? ['registrato', 'Firma verificata e registrata.', $d] : ['errore', $errore, $d];
    }

    /** Il PDF firmato che non si è registrato, in una cartella chiusa al web. Torna il percorso relativo al sito. */
    private function salvaCopia(int $processoId, string $nomeFile, string $pdf): string
    {
        $radice = $this->sito->radice() . '/';
        $this->upload->cartellaProtetta($radice . $this->cartella, 'PDF firmati con U-Sign da controllare a mano: non si scaricano dal web');
        $relativo = $this->cartella . $processoId . '/';
        File::creaCartella($radice . $relativo);
        $relativo .= basename($nomeFile);
        if (!File::scrivi($radice . $relativo, $pdf)) {
            throw new RuntimeException('Non è stato possibile salvare la copia del PDF firmato.');
        }

        return $relativo;
    }

    /**
     * Il controllo di un processo prenotato non è riuscito: se U-Sign non lo conosce più si chiude, altrimenti resta aperto e si riprova.
     *
     * @param bool $conta il fallimento è di un giro del cron: si somma ai tentativi
     * @return bool il processo è chiuso perché non c'è più
     */
    private function nonRiuscito(int $id, Throwable $e, #[\SensitiveParameter] string $token, bool $conta): bool
    {
        $errore = ErroreUSign::maschera($e->getMessage(), [$token]);
        error_log('[FirmaRemota] processo ' . $id . ': ' . $errore);
        try {
            if ($this->sparito($e)) {
                $this->repo->chiudi($id, 'chiuso', errore: $errore);

                return true;
            }
            $this->repo->fallito($id, $errore, $conta);
        } catch (Throwable $e2) {
            // Resta «in raccolta»: torna aperto da solo dopo MINUTI_BLOCCO
            error_log('[FirmaRemota] processo ' . $id . ': ' . ErroreUSign::maschera($e2->getMessage(), [$token]));
        }

        return false;
    }

    /** U-Sign dice che il processo non c'è (più). */
    private function sparito(Throwable $e): bool
    {
        return $e instanceof ErroreUSign && preg_match(self::PROCESSO_SPARITO, $e->messaggio . ' ' . $e->descrizione) === 1;
    }

    /** Cancella su U-Sign un processo che il portale non seguirà. */
    private function eliminaOrfano(ClienteUSign $cliente, #[\SensitiveParameter] string $token): void
    {
        try {
            $cliente->elimina($token);
        } catch (Throwable $e) {
            error_log('[FirmaRemota] processo non cancellato su U-Sign: ' . ErroreUSign::maschera($e->getMessage(), [$token]));
        }
    }

    /** @param array<string, mixed> $dettagli */
    private function annota(int $utenteId, string $azione, array $dettagli): void
    {
        try {
            $this->audit->registra($utenteId, $azione, $dettagli, $this->richiedente->ip() ?? 'Sconosciuto');
        } catch (Throwable $e) {
            error_log('[FirmaRemota] registro delle azioni: ' . $e->getMessage());
        }
    }

    private function cliente(): ClienteUSign
    {
        [$config, $password] = $this->configurazione() ?? throw new RuntimeException('La firma con U-Sign non è configurata.');

        return $this->fabbrica->crea($config, $password);
    }

    /** Dal .env; se manca, dalle variabili d'ambiente del processo (così la password non va scritta in un file, es. per una prova in locale). */
    private function valore(string $chiave): string
    {
        return (string) ($this->env->valore($chiave) ?: getenv($chiave) ?: '');
    }

    /** @return array{0: ConfigUSign, 1: string}|null null = firma remota spenta */
    private function configurazione(): ?array
    {
        $config = new ConfigUSign($this->valore('USIGN_URL'), $this->valore('USIGN_UTENTE'));
        $password = $this->valore('USIGN_PASSWORD');
        if ($config->incompleta() !== null || $password === '' || $this->ambiente->usignVietato($config->urlBase) !== null) {
            return null;
        }

        return [$config, $password];
    }
}
