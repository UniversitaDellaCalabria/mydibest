<?php

declare(strict_types=1);

namespace App\Sistema;

use App\Auth\GruppiUtente;
use App\Auth\Pubblico;
use App\Auth\Sessione;
use App\Auth\SimulazioneAccesso;
use App\Auth\UtenteRepository;
use App\Core\Ambiente;
use App\Core\File;
use App\Core\Orologio;
use App\Core\Sito;
use App\Http\Richiesta;
use App\Portale\AppAndroid;
use App\Portale\AreeRepository;
use App\Portale\CacheConfigurazione;
use App\Portale\ConfigurazioneRepository;
use App\Portale\HomeTelefono;
use App\Portale\PulsantiTelefono;

/**
 * Le statistiche d'uso: quali pagine e pulsanti si usano, da che dispositivo e da che gruppo largo di persone. Si salvano solo conteggi per giorno:
 * mai una riga per visita, mai IP, email, id, User-Agent o parametri dell'indirizzo. assets/js/uso.js manda solo il tipo e la chiave; tutto il resto
 * (se contare, dispositivo, profilo) lo decide questa classe. Si contano solo chiavi che il portale conosce, così nessuno può riempire la tabella.
 */
final class ContaUso
{
    public const MESI_CONSERVAZIONE = 24;

    /**
     * I moduli di cui si contano «iniziato» (tipo «modulo», lo manda uso.js) e «inviato» (tipo «inviato», lo conta solo il server). La chiave è quella
     * di data-uso-modulo sul <form>.
     */
    public const MODULI = [
        'pratica' => 'Pratica dello studente',
        'evento' => 'Iscrizione a un evento',
        'risorsa' => 'Prenotazione di una risorsa',
        'pubblicazione' => 'Richiesta di pubblicazione',
        'convenzione' => 'Convenzione della scuola',
    ];

    /** I pulsanti di «Fai subito» (data-uso): si contano come pulsanti, ma la pagina «Uso del portale» li mostra a parte. */
    public const AZIONI_RAPIDE = [
        'rapida_iscrizione' => "Approva un'iscrizione",
        'rapida_risorsa' => 'Approva la prenotazione di una risorsa',
        'rapida_chat' => 'Prendo io una chat',
    ];

    /** Il nome di una pagina (senza «.php»), con «admin/» davanti per il pannello. Si controlla PRIMA di guardare il disco. */
    private const FORMA_PAGINA = '~^(?:admin/)?[a-z0-9_-]+\z~';
    private const FORMA_AREA = '~^area:([1-9][0-9]{0,8})\z~';

    public function __construct(
        private readonly UsoRepository $uso,
        private readonly ConfigurazioneRepository $configurazione,
        private readonly CacheConfigurazione $cache,
        private readonly PulsantiTelefono $pulsanti,
        private readonly AreeRepository $aree,
        private readonly UtenteRepository $utenti,
        private readonly GruppiUtente $gruppi,
        private readonly SimulazioneAccesso $simulazione,
        private readonly Sessione $sessione,
        private readonly Ambiente $ambiente,
        private readonly Sito $sito,
        private readonly Orologio $orologio,
    ) {
    }

    /** L'interruttore della pagina Sistema. */
    public function acceso(): bool
    {
        return (int) ($this->cache->leggi()['uso_attivo'] ?? 0) === 1;
    }

    public function imposta(bool $acceso): void
    {
        $this->configurazione->salvaUsoAttivo($acceso);
        $this->cache->invalida();
    }

    /** Interruttore acceso, sito vero e nessuna simulazione «Entra come…». */
    public function siConta(): bool
    {
        return !$this->ambiente->inProva() && !$this->simulazione->attiva() && $this->acceso();
    }

    /**
     * Il <script> di uso.js da mettere in fondo alla pagina; '' se non si conta. La chiave della pagina la scrive il server.
     *
     * @param string $script SCRIPT_NAME della pagina aperta
     * @param int $area l'id dell'area, per le pagine delle aree (area.php)
     */
    public function script(string $script, int $area = 0): string
    {
        if (!$this->siConta()) {
            return '';
        }
        $base = rtrim((string) parse_url($this->sito->urlBase(), PHP_URL_PATH), '/');
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        return '<script src="' . $h($base . '/assets/js/uso.js?v=' . File::modificato($this->sito->radice() . '/assets/js/uso.js')) . '"'
            . ' data-pagina="' . $h(self::chiavePagina($script, $area)) . '" data-indirizzo="' . $h($base . '/conta_uso.php') . '" defer></script>' . "\n";
    }

    /** Un'apertura di pagina, un clic o un modulo iniziato mandato da uso.js. Quello che non va contato si scarta senza dire niente. */
    public function conta(Richiesta $r): void
    {
        if (!$r->eUnPost() || !self::stessoSito($r->intestazione('sec-fetch-site'), $r->intestazione('origin'), $r->intestazione('host')) || !$this->siConta()) {
            return;
        }
        $tipo = $r->post('tipo');
        $chiave = $r->post('chiave');
        if (!is_string($tipo) || !is_string($chiave) || !$this->chiaveAmmessa($tipo, $chiave)) {
            return;
        }

        $this->registra($tipo, $chiave, $r->intestazione('user-agent'));
    }

    /**
     * Un modulo arrivato in fondo: lo chiama la pagina del sito dove il salvataggio è riuscito (non le API dell'app, non il pannello, non i cron).
     * Non fa mai fallire l'invio: ogni errore finisce solo in error_log.
     */
    public function inviato(string $modulo, ?string $userAgent = null): void
    {
        try {
            if (isset(self::MODULI[$modulo]) && $this->siConta()) {
                $this->registra('inviato', $modulo, $userAgent);
            }
        } catch (\Throwable $e) {
            error_log('[ContaUso] invio non contato: ' . $e->getMessage());
        }
    }

    private function registra(string $tipo, string $chiave, ?string $userAgent): void
    {
        $id = (int) $this->sessione->leggi('utente_id');
        $utente = $id > 0 ? $this->utenti->perId($id) : null;
        $profilo = self::profilo(
            $tipo === 'pagina' && str_starts_with($chiave, 'admin/'),
            $utente !== null,
            $utente !== null ? Pubblico::profiliUtente($utente, $this->gruppi->nomi($utente)) : [],
        );
        $giorno = $this->orologio->adesso()->format('Y-m-d');
        if (!$this->uso->aggiungi($giorno, $tipo, $chiave, self::dispositivo($userAgent), $profilo)) {
            error_log('[ContaUso] conteggio non salvato: ' . $this->uso->errore());
        }
    }

    /** Cancella i conteggi oltre i 24 mesi, una volta al giorno (cron_background.php). Righe tolte. */
    public function pulisci(): int
    {
        $segno = $this->sito->radice() . '/cache/uso_pulizia.txt';
        $adesso = $this->orologio->adesso();
        $oggi = $adesso->format('Y-m-d');
        if (is_file($segno) && trim((string) file_get_contents($segno)) === $oggi) {
            return 0;
        }
        $tolte = $this->uso->eliminaPrimaDi($adesso->modify('-' . self::MESI_CONSERVAZIONE . ' months')->format('Y-m-d'));
        if ($tolte < 0) {
            error_log('[ContaUso] pulizia non riuscita: ' . $this->uso->errore());

            return 0;
        }
        File::scrivi($segno, $oggi);

        return $tolte;
    }

    private function chiaveAmmessa(string $tipo, string $chiave): bool
    {
        if ($tipo === 'pulsante') {
            return isset(self::AZIONI_RAPIDE[$chiave]) || in_array($chiave, array_column($this->pulsanti->elenco(), 'chiave'), true);
        }
        if ($tipo === 'modulo') {
            return isset(self::MODULI[$chiave]);
        }
        if ($tipo !== 'pagina') {
            return false;
        }
        if (preg_match(self::FORMA_AREA, $chiave, $m) === 1) {
            return $this->aree->slugETitolo((int) $m[1]) !== null;
        }

        return self::paginaEsiste($this->sito->radice(), $chiave);
    }

    /** Una pagina che c'è davvero: «admin/nome» in admin/, «nome» nella radice o in pagine/. */
    public static function paginaEsiste(string $radice, string $chiave): bool
    {
        if (preg_match(self::FORMA_PAGINA, $chiave) !== 1) {
            return false;
        }

        return is_file($radice . '/' . $chiave . '.php') || (!str_contains($chiave, '/') && is_file($radice . '/pagine/' . $chiave . '.php'));
    }

    /** La chiave della pagina aperta: '' se non se ne può contare una (un'area che non c'è). */
    public static function chiavePagina(string $script, int $area = 0): string
    {
        $script = str_replace('\\', '/', $script);
        $nome = basename($script, '.php');
        if (str_ends_with(dirname($script), '/admin')) {
            return 'admin/' . $nome;
        }
        if ($nome === 'area') {
            return $area > 0 ? 'area:' . $area : '';
        }

        return $nome;
    }

    /** app, telefono oppure computer (anche i tablet). */
    public static function dispositivo(?string $userAgent): string
    {
        return match (true) {
            AppAndroid::eLaApp($userAgent) => 'app',
            HomeTelefono::serve($userAgent) => 'telefono',
            default => 'computer',
        };
    }

    /**
     * Il gruppo largo di chi guarda: gestione (pagine del pannello), ospite, personale, studente, scuola, azienda, esterno, altro.
     *
     * @param list<string> $profili i profili di App\Auth\Pubblico di chi è entrato
     */
    public static function profilo(bool $diGestione, bool $entrato, array $profili): string
    {
        if ($diGestione) {
            return 'gestione';
        }
        if (!$entrato) {
            return 'ospite';
        }
        $g = array_values(array_diff(PulsantiTelefono::gruppiDi($profili), ['ospite']));

        return match (true) {
            in_array('personale', $g, true) => 'personale',
            in_array('studente', $g, true) => 'studente',
            in_array('scuola', $g, true) && in_array('azienda', $g, true) => 'esterno',
            default => $g[0] ?? 'altro',
        };
    }

    /** La richiesta arriva da una pagina di questo sito? Comanda Sec-Fetch-Site; i browser che non lo mandano si riconoscono da Origin. */
    public static function stessoSito(?string $secFetchSite, ?string $origin, ?string $host): bool
    {
        if ($secFetchSite !== null) {
            return $secFetchSite === 'same-origin';
        }
        $da = parse_url((string) $origin);
        if (!isset($da['host']) || $host === null) {
            return false;
        }

        return strcasecmp($da['host'] . (isset($da['port']) ? ':' . $da['port'] : ''), $host) === 0;
    }
}
