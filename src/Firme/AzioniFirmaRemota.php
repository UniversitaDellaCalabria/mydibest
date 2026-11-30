<?php

declare(strict_types=1);

namespace App\Firme;

/**
 * La firma con U-Sign vista dalla scrivania delle firme (firme.php): le azioni dei pulsanti e il riquadro delle richieste, in parole per la persona.
 * La pagina disegna e basta; le regole stanno in FirmaRemota. Il CSRF lo controlla la pagina prima di chiamare esegui(). Il token non passa mai di qui.
 */
final class AzioniFirmaRemota
{
    public const AVVIA = 'usign_avvia';
    public const AGGIORNA = 'usign_aggiorna';
    public const ANNULLA = 'usign_annulla';
    /** Quante richieste si controllano mentre la persona aspetta la pagina (le altre le prende il cron). */
    public const PER_VOLTA = 5;
    private const NON_RISPONDE = 'Da tempo il portale non riesce a controllare questa richiesta. Se hai già firmato, la firma verrà registrata appena il controllo riesce; altrimenti puoi annullare la richiesta (se non riesce, scrivi all\'assistenza).';

    public function __construct(private FirmaRemota $firma)
    {
    }

    /** @param array<string, mixed> $utente riga di utenti */
    public function puoAvviare(array $utente): bool
    {
        return $this->firma->disponibile($utente);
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
     * Un pulsante premuto. Per AVVIA i documenti sono quello della riga (usign_riga) oppure quelli spuntati (scelti).
     *
     * @param array<string, mixed> $dati i dati del modulo
     * @param array<string, mixed> $utente riga di utenti
     * @param list<DocumentoDaFirmare> $documenti la scrivania della persona
     * @return array{tipo: string, messaggio: string, link: string} tipo del messaggio (success|info|warning); link = dove firmare, solo dopo l'avvio
     */
    public function esegui(string $azione, array $dati, array $utente, array $documenti): array
    {
        $uid = (int) ($utente['id'] ?? 0);
        $processo = is_scalar($dati['processo'] ?? null) ? (int) $dati['processo'] : 0;

        return match (true) {
            $uid > 0 && $azione === self::AVVIA => $this->avvia($dati, $utente, $documenti),
            $uid > 0 && $azione === self::AGGIORNA => $this->aggiorna($uid, $processo),
            $uid > 0 && $azione === self::ANNULLA => $this->annulla($processo, $utente),
            default => self::esito('warning', 'Azione non riconosciuta.'),
        };
    }

    /**
     * Il riquadro «Le tue richieste di firma con U-Sign».
     *
     * @param array<string, mixed> $utente riga di utenti
     * @param list<DocumentoDaFirmare> $documenti la scrivania della persona, per il link alla pagina di firma
     * @return array{richieste: list<array{id: int, data: string, stato: string, testo: string, nota: string, link: string, documenti: list<array{titolo: string, messaggio: string, pagina: string}>}>, inFirma: array<string, true>, aperte: bool, azioni: bool}
     *   stato: aperto|rifiutato|problema; inFirma: «tipo:numero» dei documenti in una richiesta aperta; azioni: si può parlare con U-Sign
     */
    public function riquadro(array $utente, array $documenti): array
    {
        $out = ['richieste' => [], 'inFirma' => [], 'aperte' => false, 'azioni' => $this->firma->configurata()];
        $uid = (int) ($utente['id'] ?? 0);
        foreach ($uid > 0 ? $this->firma->inAttesa($uid) : [] as $p) {
            $stato = self::aperta($p) ? 'aperto' : ($p['stato'] === 'rifiutato' ? 'rifiutato' : 'problema');
            $righe = [];
            foreach ($p['file'] as $f) {
                if ($stato === 'aperto') {
                    $out['inFirma'][$f['tipo'] . ':' . (int) $f['documento_id']] = true;
                    $out['aperte'] = true;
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
                    $stato === 'aperto' => 'Aspetta la tua firma su U-Sign',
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
                'link' => str_starts_with((string) $p['link'], 'https://') ? (string) $p['link'] : '',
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
        $chiavi = array_key_exists('usign_riga', $dati) ? [$dati['usign_riga']] : (array) ($dati['scelti'] ?? []);
        $scelti = PacchettoFirme::scelti($documenti, array_values(array_filter($chiavi, 'is_string')));
        if ($scelti === []) {
            return self::esito('warning', 'Seleziona almeno un documento da firmare.');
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
