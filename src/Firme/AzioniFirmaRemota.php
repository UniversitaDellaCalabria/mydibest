<?php

declare(strict_types=1);

namespace App\Firme;

/**
 * La firma con U-Sign vista dalla scrivania delle firme (firme.php): le azioni dei pulsanti e il riquadro delle richieste, in parole per la persona.
 * La pagina disegna e basta; le regole stanno in FirmaRemota. Il CSRF lo controlla la pagina prima di chiamare esegui().
 * Il token passa di qui solo in «schermata» (i dati della schermata «Firma qui»): la pagina non lo mette in messaggi, sessione o indirizzi.
 */
final class AzioniFirmaRemota
{
    public const AVVIA = 'usign_avvia';
    public const AGGIORNA = 'usign_aggiorna';
    public const ANNULLA = 'usign_annulla';
    /** «Firma qui»: avvio (o ripresa) nel portale, ripresa di una richiesta, firma eseguita nel riquadro. */
    public const QUI = 'usign_qui';
    public const QUI_RIPRENDI = 'usign_qui_riprendi';
    public const QUI_FATTO = 'usign_qui_fatto';
    /** Quante richieste si controllano mentre la persona aspetta la pagina (le altre le prende il cron). */
    public const PER_VOLTA = 5;
    private const NON_RISPONDE = 'Da tempo il portale non riesce a controllare questa richiesta. Se hai già firmato, la firma verrà registrata appena il controllo riesce; altrimenti puoi annullare la richiesta (se non riesce, scrivi all\'assistenza).';

    private const QUI_NO = 'La firma qui non è disponibile in questo momento.';
    private const QUI_NON_CONTINUA = 'Questa firma non si può più continuare: se i documenti sono ancora da firmare, premi di nuovo «Firma qui».';
    private const NON_RISULTA = 'La firma non risulta ancora: riprova tra qualche secondo.';
    private const RIFATTA = 'La richiesta di prima era scaduta: ne ho preparata una nuova.';

    public function __construct(private FirmaRemota $firma)
    {
    }

    /** @param array<string, mixed> $utente riga di utenti */
    public function puoAvviare(array $utente): bool
    {
        return $this->firma->disponibile($utente);
    }

    /** @param array<string, mixed> $utente riga di utenti */
    public function puoFirmareQui(array $utente): bool
    {
        return $this->firma->quiDisponibile($utente);
    }

    /**
     * Com'è messa la firma remota per il documento di una pagina del link email (firma_incarico.php, firma_verbale.php, firma_pratica.php).
     *
     * @param array<string, mixed> $utente riga di utenti
     * @param list<DocumentoDaFirmare> $documenti la scrivania della persona
     * @param string $linkFirma la pagina del documento, come in DocumentoDaFirmare::$linkFirma
     * @return array{chiave: string, sito: bool, qui: bool, inFirma: bool, quiAperta: int, quiPuo: bool} chiave «tipo:numero» ('' = il documento
     *   non è sulla scrivania); sito: si può firmare con U-Sign; qui: si può avviare «Firma qui»; inFirma: è in una richiesta aperta; quiAperta:
     *   numero della richiesta se quella aperta è una firma qui, altrimenti 0; quiPuo: «Firma qui» è disponibile (anche a richiesta aperta)
     */
    public function perPagina(array $utente, array $documenti, string $linkFirma): array
    {
        $out = ['chiave' => '', 'sito' => false, 'qui' => false, 'inFirma' => false, 'quiAperta' => 0, 'quiPuo' => false];
        foreach ($documenti as $d) {
            if ($d->linkFirma !== $linkFirma) {
                continue;
            }
            $out['chiave'] = $d->tipo . ':' . $d->id;
            $uid = (int) ($utente['id'] ?? 0);
            foreach ($uid > 0 ? $this->firma->inAttesa($uid) : [] as $p) {
                foreach (self::aperta($p) ? $p['file'] : [] as $f) {
                    if ($f['tipo'] . ':' . (int) $f['documento_id'] === $out['chiave']) {
                        $out['inFirma'] = true;
                        $out['quiAperta'] = $p['modo'] === 'qui' ? (int) $p['id'] : 0;
                    }
                }
            }
            $out['sito'] = !$out['inFirma'] && $this->puoAvviare($utente);
            $out['quiPuo'] = $this->puoFirmareQui($utente);
            $out['qui'] = $out['sito'] && $out['quiPuo'];
            break;
        }

        return $out;
    }

    /** Il campo «torna» dei moduli delle pagine del link email: solo una di quelle tre pagine con il suo token, altrimenti null. */
    public static function tornaValido(string $torna): ?string
    {
        // D: «$» vale solo alla fine vera, non prima di un a capo finale
        return preg_match('/^(firma_incarico|firma_verbale|firma_pratica)\.php\?t=[A-Za-z0-9]+$/D', $torna) === 1 ? $torna : null;
    }

    /**
     * All'apertura della pagina: se ci sono richieste aperte, chiede a U-Sign come è andata.
     *
     * @param array<string, mixed> $utente riga di utenti
     * @return string|null l'avviso dei documenti appena registrati
     */
    public function apertura(array $utente): ?string
    {
        $uid = (int) ($utente['id'] ?? 0);
        if ($uid <= 0 || !array_filter($this->firma->inAttesa($uid), self::aperta(...))) {
            return null;
        }
        $n = $this->nuoviRegistrati($uid, fn () => $this->firma->aggiorna($uid, self::PER_VOLTA));

        return $n > 0 ? self::registrati($n) : null;
    }

    /**
     * Un pulsante premuto. Per AVVIA e QUI i documenti sono quello della riga (usign_riga, usign_qui_riga) oppure quelli spuntati (scelti).
     *
     * @param array<string, mixed> $dati i dati del modulo
     * @param array<string, mixed> $utente riga di utenti
     * @param list<DocumentoDaFirmare> $documenti la scrivania della persona
     * @return array{tipo: string, messaggio: string, link: string, schermata?: array{processo: int, token: string, base: string, origine: string, titoli: list<string>, chiavi: list<string>}, controlla?: int}
     *   tipo del messaggio (success|info|warning); link = dove firmare, solo dopo l'avvio; schermata = c'è da mostrare «Firma qui» (niente rimando);
     *   controlla = richiesta per cui offrire «Controlla di nuovo»
     */
    public function esegui(string $azione, array $dati, array $utente, array $documenti): array
    {
        $uid = (int) ($utente['id'] ?? 0);
        $processo = is_scalar($dati['processo'] ?? null) ? (int) $dati['processo'] : 0;

        return match (true) {
            $uid > 0 && $azione === self::AVVIA => $this->avvia($dati, $utente, $documenti),
            $uid > 0 && $azione === self::AGGIORNA => $this->aggiorna($uid, $processo),
            $uid > 0 && $azione === self::ANNULLA => $this->annulla($processo, $utente),
            $uid > 0 && $azione === self::QUI => $this->qui($dati, $utente, $documenti),
            $uid > 0 && $azione === self::QUI_RIPRENDI => $this->riprendi($processo, $utente, $documenti),
            $uid > 0 && $azione === self::QUI_FATTO => $this->fatto($processo, $uid),
            default => self::esito('warning', 'Azione non riconosciuta.'),
        };
    }

    /**
     * Il riquadro «Le tue richieste di firma con U-Sign».
     *
     * @param array<string, mixed> $utente riga di utenti
     * @param list<DocumentoDaFirmare> $documenti la scrivania della persona, per il link alla pagina di firma
     * @return array{richieste: list<array{id: int, data: string, stato: string, testo: string, nota: string, link: string, qui: bool, continua: bool, documenti: list<array{titolo: string, messaggio: string, pagina: string}>}>, inFirma: array<string, true>, aperte: bool, azioni: bool}
     *   stato: aperto|rifiutato|problema; inFirma: «tipo:numero» dei documenti in una richiesta aperta; aperte: si aspetta una firma sul sito di U-Sign;
     *   azioni: si può parlare con U-Sign; qui: richiesta di «Firma qui»; continua: si può riaprire il riquadro
     */
    public function riquadro(array $utente, array $documenti): array
    {
        $out = ['richieste' => [], 'inFirma' => [], 'aperte' => false, 'azioni' => $this->firma->configurata()];
        $uid = (int) ($utente['id'] ?? 0);
        $quiAccesa = $this->firma->quiAccesa();
        foreach ($uid > 0 ? $this->firma->inAttesa($uid) : [] as $p) {
            $stato = self::aperta($p) ? 'aperto' : ($p['stato'] === 'rifiutato' ? 'rifiutato' : 'problema');
            $qui = $p['modo'] === 'qui';
            $righe = [];
            foreach ($p['file'] as $f) {
                if ($stato === 'aperto') {
                    $out['inFirma'][$f['tipo'] . ':' . (int) $f['documento_id']] = true;
                    $out['aperte'] = $out['aperte'] || !$qui;
                }
                $storto = in_array($f['esito'], ['errore', 'scartato'], true);
                $righe[] = [
                    'titolo' => (string) ($f['titolo'] !== '' ? $f['titolo'] : $f['nome_file']),
                    'messaggio' => $storto ? (string) $f['messaggio'] : '',
                    'pagina' => $storto ? self::pagina($documenti, $f) : '',
                ];
            }
            $motivo = trim((string) $p['motivo_rifiuto']);
            $out['richieste'][] = [
                'id' => (int) $p['id'],
                'data' => date('d/m/Y H:i', (int) strtotime((string) $p['creato_il'])),
                'stato' => $stato,
                'testo' => match (true) {
                    $stato === 'aperto' => $qui ? 'La firma qui nel portale non è ancora completata' : 'Aspetta la tua firma su U-Sign',
                    $stato === 'rifiutato' => $motivo !== '' ? 'Hai rifiutato: ' . $motivo : 'Hai rifiutato la firma',
                    default => 'Non tutti i documenti firmati sono stati registrati.',
                },
                // il testo tecnico dell'errore resta nel database: alla persona basta sapere che si riprova
                'nota' => match (true) {
                    $stato !== 'aperto' => '',
                    (int) $p['tentativi'] >= FirmaRemota::TENTATIVI_AVVISO => self::NON_RISPONDE,
                    $p['ultimo_errore'] !== '' => 'L\'ultimo controllo non è riuscito: il portale riprova da solo.',
                    default => '',
                },
                'link' => !$qui && str_starts_with((string) $p['link'], 'https://') ? (string) $p['link'] : '',
                'qui' => $qui,
                'continua' => $qui && $quiAccesa && $p['stato'] === 'aperto',
                'documenti' => $righe,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $dati
     * @param array<string, mixed> $utente
     * @param list<DocumentoDaFirmare> $documenti
     * @return array{tipo: string, messaggio: string, link: string}
     */
    private function avvia(array $dati, array $utente, array $documenti): array
    {
        $scelti = self::scelti($dati, 'usign_riga', $documenti);
        if ($scelti === []) {
            return self::esito('warning', 'Seleziona almeno un documento da firmare.');
        }
        // «Firma sul sito di U-Sign» dalla schermata «Firma qui»: prima si lascia la richiesta del portale, che tiene occupati i documenti
        $lascia = is_scalar($dati['lascia'] ?? null) ? (int) $dati['lascia'] : 0;
        $uid = (int) $utente['id'];
        $vecchia = $lascia > 0 ? $this->firma->richiesta($lascia, $uid) : null;
        if ($vecchia !== null && $vecchia['modo'] === 'qui' && self::aperta($vecchia)) {
            $a = $this->firma->annulla($lascia, $utente);
            if ($a['errore'] !== null) {
                return self::esito('warning', $a['errore']);
            }
            // aveva già firmato nel riquadro: si è registrato, non c'è altro da avviare
            if (($this->firma->richiesta($lascia, $uid)['stato'] ?? '') !== 'annullato') {
                return self::esito('success', (string) $a['messaggio']);
            }
        }
        $inFirma = $this->riquadro($utente, $documenti)['inFirma'];
        $nuovi = array_values(array_filter($scelti, static fn (DocumentoDaFirmare $d): bool => !isset($inFirma[$d->tipo . ':' . $d->id])));
        if ($nuovi === []) {
            return self::esito('warning', 'I documenti scelti sono già in firma su U-Sign: firmali da lì oppure annulla quella richiesta.');
        }
        $r = $this->firma->avvia($utente, $nuovi);
        if ($r['errore'] !== null) {
            return self::esito('warning', $r['errore']);
        }
        $link = (string) $r['link'];
        $messaggio = $link !== ''
            ? 'Richiesta creata. Si apre U-Sign in una nuova scheda: entra con UNICAL_ID e firma con PIN e OTP. Ti arriva anche un\'email da U-Sign. Quando hai firmato torna qui.'
            : 'Richiesta creata. Apri U-Sign dal link dell\'email che ricevi, entra con UNICAL_ID e firma con PIN e OTP. Quando hai firmato torna qui.';
        $fuori = count($scelti) - count($nuovi);
        if ($fuori > 0) {
            $messaggio .= $fuori === 1 ? ' Un documento era già in firma su U-Sign e non è in questa richiesta.' : ' ' . $fuori . ' documenti erano già in firma su U-Sign e non sono in questa richiesta.';
        }

        return self::esito('success', $messaggio, $link);
    }

    /**
     * «Firma qui»: apre il riquadro per i documenti scelti. Se sono già in una firma qui aperta si riprende quella.
     *
     * @param array<string, mixed> $dati
     * @param array<string, mixed> $utente
     * @param list<DocumentoDaFirmare> $documenti
     * @return array{tipo: string, messaggio: string, link: string, schermata?: array<string, mixed>, controlla?: int}
     */
    private function qui(array $dati, array $utente, array $documenti): array
    {
        if (!$this->firma->quiDisponibile($utente)) {
            return self::esito('warning', self::QUI_NO);
        }
        $scelti = self::scelti($dati, 'usign_qui_riga', $documenti);
        if ($scelti === []) {
            return self::esito('warning', 'Seleziona almeno un documento da firmare.');
        }
        // «tipo:numero» dei documenti in una richiesta aperta => numero della richiesta se è una firma qui, 0 se è sul sito di U-Sign
        $inFirma = [];
        foreach ($this->firma->inAttesa((int) $utente['id']) as $p) {
            foreach (self::aperta($p) ? $p['file'] : [] as $f) {
                $inFirma[$f['tipo'] . ':' . (int) $f['documento_id']] = $p['modo'] === 'qui' ? (int) $p['id'] : 0;
            }
        }
        $nuovi = array_values(array_filter($scelti, static fn (DocumentoDaFirmare $d): bool => !isset($inFirma[$d->tipo . ':' . $d->id])));
        if ($nuovi === []) {
            foreach ($scelti as $d) {
                if ($inFirma[$d->tipo . ':' . $d->id] > 0) {
                    return $this->riprendi($inFirma[$d->tipo . ':' . $d->id], $utente, $documenti);
                }
            }

            return self::esito('warning', 'I documenti scelti sono già in firma su U-Sign: firmali da lì oppure annulla quella richiesta.');
        }
        $r = $this->firma->avvia($utente, $nuovi, true);
        if ($r['errore'] !== null) {
            return self::esito('warning', $r['errore']);
        }
        $fuori = count($scelti) - count($nuovi);
        $nota = match (true) {
            $fuori === 1 => 'Un documento era già in firma e non è in questa richiesta.',
            $fuori > 1 => $fuori . ' documenti erano già in firma e non sono in questa richiesta.',
            default => '',
        };

        return $this->schermata((int) $r['processoId'], $utente, (string) $r['token'], $nota);
    }

    /**
     * «Continua la firma» e «Riprova». Prima si chiede a U-Sign: se la persona ha già firmato (riquadro chiuso prima della fine) si registra.
     *
     * Una richiesta più vecchia di MINUTI_RIPRESA non si riapre: si annulla e se ne crea una nuova con gli stessi documenti.
     *
     * @param array<string, mixed> $utente
     * @param list<DocumentoDaFirmare> $documenti la scrivania della persona
     * @return array{tipo: string, messaggio: string, link: string, schermata?: array<string, mixed>, controlla?: int}
     */
    private function riprendi(int $processoId, array $utente, array $documenti): array
    {
        if ($this->firma->perFirmareQui($processoId, $utente) === null) {
            return self::esito('warning', self::QUI_NON_CONTINUA);
        }
        $uid = (int) $utente['id'];
        $this->firma->aggiornaUno($processoId, $uid);
        $token = $this->firma->perFirmareQui($processoId, $utente);

        if ($token === null) {
            return $this->comeEAndata($processoId, $uid);
        }
        $r = $this->firma->richiesta($processoId, $uid);
        if ($r !== null && (int) strtotime($r['creato_il']) < time() - FirmaRemota::MINUTI_RIPRESA * 60) {
            return $this->rifai($processoId, $utente, $r['chiavi'], $documenti);
        }

        return $this->schermata($processoId, $utente, $token);
    }

    /**
     * Al posto di una richiesta «qui» troppo vecchia: si annulla e se ne crea una con gli stessi documenti ancora sulla scrivania.
     *
     * @param array<string, mixed> $utente
     * @param list<string> $chiavi «tipo:numero» dei documenti della richiesta vecchia
     * @param list<DocumentoDaFirmare> $documenti
     * @return array{tipo: string, messaggio: string, link: string, schermata?: array<string, mixed>}
     */
    private function rifai(int $processoId, array $utente, array $chiavi, array $documenti): array
    {
        $a = $this->firma->annulla($processoId, $utente);
        if ($a['errore'] !== null) {
            return self::esito('warning', $a['errore']);
        }
        // firmata proprio adesso: annulla() l'ha registrata invece di cancellarla
        if (($this->firma->richiesta($processoId, (int) $utente['id'])['stato'] ?? '') !== 'annullato') {
            return self::esito('success', (string) $a['messaggio']);
        }
        $ancora = PacchettoFirme::scelti($documenti, $chiavi);
        if ($ancora === []) {
            return self::esito('warning', self::QUI_NON_CONTINUA);
        }
        $n = $this->firma->avvia($utente, $ancora, true);
        if ($n['errore'] !== null) {
            return self::esito('warning', $n['errore']);
        }

        return $this->schermata((int) $n['processoId'], $utente, (string) $n['token'], self::RIFATTA);
    }

    /**
     * Il riquadro ha detto che la firma è fatta: si controlla su U-Sign e si registra. Dal browser arriva solo il numero della richiesta.
     *
     * @return array{tipo: string, messaggio: string, link: string, controlla?: int}
     */
    private function fatto(int $processoId, int $utenteId): array
    {
        if (!$this->firma->configurata()) {
            return self::esito('warning', 'La firma con U-Sign non è disponibile in questo momento.');
        }
        if (!$this->firma->aggiornaUno($processoId, $utenteId)) {
            return self::esito('warning', 'Richiesta di firma non trovata.');
        }

        return $this->comeEAndata($processoId, $utenteId);
    }

    /** @return array{tipo: string, messaggio: string, link: string, controlla?: int} */
    private function comeEAndata(int $processoId, int $utenteId): array
    {
        $r = $this->firma->richiesta($processoId, $utenteId);
        if ($r === null) {
            return self::esito('warning', 'Richiesta di firma non trovata.');
        }
        if ($r['chiavi'] !== [] && $r['registrati'] === count($r['chiavi'])) {
            return self::esito('success', self::registrati($r['registrati']));
        }
        if (self::aperta($r)) {
            return self::esito('info', self::NON_RISULTA) + ['controlla' => $processoId];
        }

        return self::esito('warning', $r['stato'] === 'firmato'
            ? 'Non tutti i documenti firmati sono stati registrati: controlla il riquadro delle richieste.'
            : 'La richiesta di firma si è chiusa senza firma: i documenti restano da firmare.');
    }

    /**
     * @param array<string, mixed> $utente
     * @return array{tipo: string, messaggio: string, link: string, schermata?: array<string, mixed>}
     */
    private function schermata(int $processoId, array $utente, #[\SensitiveParameter] string $token, string $nota = ''): array
    {
        $r = $this->firma->richiesta($processoId, (int) $utente['id']);
        $sdk = $this->firma->indirizzoSdk();
        if ($r === null || $sdk === null) {
            return self::esito('warning', self::QUI_NO);
        }

        return self::esito('info', $nota) + ['schermata' => ['processo' => $processoId, 'token' => $token, 'titoli' => $r['titoli'], 'chiavi' => $r['chiavi']] + $sdk];
    }

    /**
     * I documenti del pulsante di una riga, altrimenti quelli spuntati.
     *
     * @param array<string, mixed> $dati
     * @param list<DocumentoDaFirmare> $documenti
     * @return list<DocumentoDaFirmare>
     */
    private static function scelti(array $dati, string $campoRiga, array $documenti): array
    {
        $chiavi = array_key_exists($campoRiga, $dati) ? [$dati[$campoRiga]] : (array) ($dati['scelti'] ?? []);

        return PacchettoFirme::scelti($documenti, array_values(array_filter($chiavi, 'is_string')));
    }

    /** @return array{tipo: string, messaggio: string, link: string} */
    private function aggiorna(int $utenteId, int $processoId): array
    {
        if (!$this->firma->configurata()) {
            return self::esito('warning', 'La firma con U-Sign non è disponibile in questo momento.');
        }
        $sua = false;
        $n = $this->nuoviRegistrati($utenteId, function () use ($processoId, $utenteId, &$sua): void {
            $sua = $this->firma->aggiornaUno($processoId, $utenteId);
        });
        if (!$sua) {
            return self::esito('warning', 'Richiesta di firma non trovata.');
        }
        if ($n > 0) {
            return self::esito('success', self::registrati($n));
        }
        foreach ($this->firma->inAttesa($utenteId) as $p) {
            if ((int) $p['id'] === $processoId && self::aperta($p)) {
                return $p['ultimo_errore'] !== ''
                    ? self::esito('warning', 'Il controllo non è riuscito: la richiesta resta aperta, riprova tra poco.')
                    : self::esito('info', 'La firma non risulta ancora completata su U-Sign. Se hai appena firmato, riprova tra qualche istante.');
            }
        }

        return self::esito('info', 'Richiesta controllata.');
    }

    /**
     * @param array<string, mixed> $utente
     * @return array{tipo: string, messaggio: string, link: string}
     */
    private function annulla(int $processoId, array $utente): array
    {
        $r = $this->firma->annulla($processoId, $utente);

        return $r['errore'] !== null ? self::esito('warning', $r['errore']) : self::esito('success', (string) $r['messaggio']);
    }

    /** Fa il controllo e dice quanti documenti della persona sono stati registrati nel farlo. */
    private function nuoviRegistrati(int $utenteId, \Closure $controllo): int
    {
        $prima = $this->firma->registrati($utenteId);
        $controllo();

        return $this->firma->registrati($utenteId) - $prima;
    }

    /** @param array<string, mixed> $processo */
    private static function aperta(array $processo): bool
    {
        return in_array($processo['stato'], ['aperto', 'in_raccolta'], true);
    }

    /**
     * La pagina di firma del documento di un file della richiesta, '' se non è più tra quelli da firmare.
     *
     * @param list<DocumentoDaFirmare> $documenti
     * @param array<string, mixed> $file
     */
    private static function pagina(array $documenti, array $file): string
    {
        // Come nella registrazione: con lo stesso tipo e numero ci possono essere più documenti, conta l'inizio del nome del file
        $chiave = DocumentoDaFirmare::chiaveDaNome((string) $file['nome_file']);
        foreach ($documenti as $d) {
            if ($d->chiave() === $chiave) {
                return $d->linkFirma;
            }
        }

        return '';
    }

    private static function registrati(int $n): string
    {
        return $n === 1 ? '1 documento firmato e registrato.' : $n . ' documenti firmati e registrati.';
    }

    /** @return array{tipo: string, messaggio: string, link: string} */
    private static function esito(string $tipo, string $messaggio, string $link = ''): array
    {
        return ['tipo' => $tipo, 'messaggio' => $messaggio, 'link' => $link];
    }
}
