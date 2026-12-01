<?php

declare(strict_types=1);

namespace App\Fsl;

use App\Core\Database;
use App\Email\InvioEmail;
use App\Infrastructure\Mail\Mailer;
use App\Anagrafi\ServizioScuole;
use App\Sistema\FileEnv;
use Closure;
use Throwable;

/**
 * La PEC alla scuola della convenzione conclusa dopo l'iter «approva e firma» e l'indirizzo PEC della scuola (colonna scuole.pec).
 * Chi la spedisce lo dice il file .env: PEC_DA_TITULUS=1 (la spedisce Titulus, il portale scrive solo «spedita da Titulus»); altrimenti, con tutte
 * le chiavi PEC_SMTP_*, la manda il portale con il file allegato; senza né l'una né le altre resta una cosa da fare dell'ufficio («Manda la PEC alla
 * scuola», con «PEC mandata»). Lo stato sta in convenzioni_compilate.pec_stato: la PEC non parte due volte. La password non si scrive in nessun registro.
 */
final class PecScuola
{
    /** Chiavi del .env per spedire la PEC dal portale: servono tutte. */
    public const CHIAVI_SMTP = ['host' => 'PEC_SMTP_HOST', 'porta' => 'PEC_SMTP_PORTA', 'utente' => 'PEC_SMTP_UTENTE', 'password' => 'PEC_SMTP_PASSWORD', 'mittente' => 'PEC_SMTP_MITTENTE'];

    /** Un «invio» più vecchio di così è di un processo caduto: la PEC torna una cosa da fare, come «da_mandare». */
    public const MINUTI_INVIO = 15;

    /** Per le query: la PEC fermata a metà. */
    public static function sqlFerma(string $alias = ''): string
    {
        $p = $alias !== '' ? $alias . '.' : '';

        return "({$p}pec_stato = 'invio' AND {$p}pec_il < NOW() - INTERVAL " . self::MINUTI_INVIO . ' MINUTE)';
    }

    /** Per le query: la PEC che l'ufficio deve mandare. */
    public static function sqlDaMandare(string $alias = ''): string
    {
        return '(' . ($alias !== '' ? $alias . '.' : '') . "pec_stato = 'da_mandare' OR " . self::sqlFerma($alias) . ')';
    }

    /** @param Closure(array<string, string>): Mailer $spedizioniere il mailer che spedisce con il server PEC indicato */
    public function __construct(
        private Database $db,
        private ServizioScuole $scuole,
        private ConvenzioneCompilataRepository $compilate,
        private ServizioConvenzioneFirmata $iter,
        private FileEnv $env,
        private InvioEmail $email,
        private Closure $spedizioniere,
    ) {
    }

    /** La PEC della scuola (della sede, o dell'istituto) se è un indirizzo valido; '' altrimenti. */
    public function indirizzo(?string $codice): string
    {
        $codice = strtoupper(trim((string) $codice));
        $istituto = $this->scuole->codiceIstituto($codice);
        if ($istituto === '') {
            return '';
        }
        foreach (array_unique([$codice, $istituto]) as $c) {
            $pec = trim((string) $this->db->valore('SELECT pec FROM scuole WHERE codice = ?', [$c]));
            if (filter_var($pec, FILTER_VALIDATE_EMAIL) !== false) {
                return mb_strtolower($pec);
            }
        }

        return '';
    }

    /** L'ufficio scrive la PEC della scuola: vale per l'istituto e le sue sedi. Ritorna il motivo per cui non è andata. */
    public function salva(string $istituto, string $pec): ?string
    {
        $pec = mb_strtolower(trim($pec));
        if (filter_var($pec, FILTER_VALIDATE_EMAIL) === false || mb_strlen($pec) > 190) {
            return 'Scrivi un indirizzo PEC valido (per esempio csps00000a@pec.istruzione.it).';
        }
        if ($istituto === '' || (int) $this->db->valore('SELECT COUNT(*) FROM scuole WHERE codice = ? OR istituto_codice = ?', [$istituto, $istituto]) === 0) {
            return 'Questa scuola non è nell\'anagrafe: abbinala prima, poi scrivi la PEC.';
        }
        $this->db->esegui('UPDATE scuole SET pec = ? WHERE codice = ? OR istituto_codice = ?', [$pec, $istituto, $istituto]);

        return null;
    }

    /** La spedisce Titulus? */
    public function daTitulus(): bool
    {
        return in_array(strtolower($this->valore('PEC_DA_TITULUS')), ['1', 'true', 'yes', 'on', 'si', 'sì'], true);
    }

    /** Il server PEC del .env, null se manca anche una sola chiave. @return array<string, string>|null */
    public function server(): ?array
    {
        $out = [];
        foreach (self::CHIAVI_SMTP as $nome => $chiave) {
            $out[$nome] = $this->valore($chiave);
            if ($out[$nome] === '') {
                return null;
            }
        }

        return $out;
    }

    /** La PEC della convenzione registrata, una volta sola. Non lancia eccezioni: se non parte resta la cosa da fare dell'ufficio. */
    public function spedisci(int $id): void
    {
        $cc = $this->compilate->perId($id);
        if (!$cc || (string) $cc['stato_iter'] !== Costanti::ITER_PROTOCOLLATA || (string) ($cc['pec_stato'] ?? '') !== '') {
            return;
        }
        $a = $this->indirizzo((string) ($cc['scuola_codice'] ?? ''));
        if (!$this->compilate->statoPec($id, [''], 'invio', $a)) {
            return;   // un altro processo la sta già mandando
        }
        $esito = function (string $stato, string $nota = '') use ($id, $a): void {
            $this->compilate->statoPec($id, ['invio'], $stato, $a, $nota);
        };
        try {
            if ($this->daTitulus()) {
                $esito('titulus');

                return;
            }
            $server = $this->server();
            if ($server === null) {
                $esito('da_mandare');

                return;
            }
            $allegati = $this->iter->allegatiPerLaScuola($id);
            if ($a === '' || !$allegati) {
                $esito('da_mandare', $a === '' ? 'Manca la PEC della scuola.' : 'I file della convenzione non si leggono.');

                return;
            }
            $dati = json_decode((string) ($cc['dati_json'] ?? ''), true) ?: [];
            $testo = $this->email->prepara('fsl_convenzione_pec', [
                'scuola' => (string) (($dati['scuola']['denominazione'] ?? '') ?: 'Scuola'),
                'protocollo' => (string) $cc['protocollo'],
            ]);
            $mailer = ($this->spedizioniere)($server);
            $ok = $mailer->invia($a, $testo['oggetto'], $testo['corpo'], $testo['colore'], $allegati);
            $esito($ok ? 'inviata' : 'da_mandare', $ok ? '' : 'La PEC non è partita: ' . $mailer->ultimoErrore());
        } catch (Throwable $e) {
            error_log('[convenzione FSL] PEC della compilazione ' . $id . ': ' . $e->getMessage());
            $esito('da_mandare', 'La PEC non è partita per un errore del portale.');
        }
    }

    /** «PEC mandata»: l'ufficio l'ha spedita dalla casella di posta certificata. */
    public function segnaMandata(int $id): ?string
    {
        return $this->compilate->statoPec($id, ['da_mandare', 'invio'], 'mandata', '') ? null : 'Per questa convenzione non c\'è nessuna PEC da segnare.';
    }

    /** Dal .env; se manca, dalle variabili d'ambiente del processo (così la password non va scritta in un file, per una prova in locale). */
    private function valore(string $chiave): string
    {
        return trim((string) ($this->env->valore($chiave) ?: getenv($chiave) ?: ''));
    }
}
