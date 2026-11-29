<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Csrf;
use App\Auth\LimiteRichieste;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Infrastructure\Audit\AuditLog;
use App\Portale\ConfigurazioneRepository;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Portale\MieiDati\PdfMieiDati;
use App\Portale\MieiDati\RaccoltaMieiDati;

/**
 * «I miei dati» (i_miei_dati.php): il diritto di accesso (art. 15 GDPR) per chi ha fatto l'accesso. Solo i dati della persona della sessione:
 * dalla richiesta non arriva nessun id. Lo scaricamento è un POST (il Nucleo controlla il token e con «Entra come…» la guardia lo ferma),
 * al massimo MAX_SCARICAMENTI al giorno per persona, e resta nel registro delle operazioni.
 */
final class PaginaIMieiDati implements Pagina
{
    public const MAX_SCARICAMENTI = 5;
    private const LIMITE = 'miei_dati';
    private const UN_GIORNO = 86400;

    public function __construct(
        private readonly RaccoltaMieiDati $raccolta,
        private readonly PdfMieiDati $pdf,
        private readonly ConfigurazioneRepository $configurazione,
        private readonly UtenteRepository $utenti,
        private readonly LimiteRichieste $limite,
        private readonly AuditLog $registro,
        private readonly Sessione $sessione,
        private readonly Csrf $csrf,
        private readonly IndirizzoClient $indirizzo,
        private readonly Orologio $orologio,
        private readonly SincronizzaAccesso $sincronizza,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        ($this->sincronizza)($r);
        $uid = (int) $this->sessione->leggi('utente_id');
        $utente = $uid > 0 ? $this->utenti->perId($uid) : null;
        if ($utente === null) {
            return Risposta::vai('saml_login.php?redirect=i_miei_dati.php', 302);
        }
        if (!$r->eUnPost()) {
            return $this->mostra($utente);
        }

        $formato = $r->post('formato');
        if ($formato !== 'json' && $formato !== 'pdf') {
            return Risposta::vai('i_miei_dati.php');
        }
        // senza IP: il limite è della persona, non della rete da cui si collega
        if (!$this->limite->consenti('utente:' . $uid, self::LIMITE, self::MAX_SCARICAMENTI, self::UN_GIORNO)) {
            return $this->mostra($utente, 'Hai già scaricato i tuoi dati ' . self::MAX_SCARICAMENTI . ' volte nelle ultime 24 ore: riprova domani.', 429);
        }

        $adesso = $this->orologio->adesso();
        $sezioni = $this->raccolta->di($utente);
        $nome = 'i_miei_dati_' . $adesso->format('Y-m-d') . '.' . $formato;
        $this->registro->registra($uid, 'Scaricati i miei dati', ['Formato' => strtoupper($formato)], (string) ($this->indirizzo->ip() ?? ''));

        if ($formato === 'pdf') {
            $persona = trim($utente['nome'] . ' ' . $utente['cognome']);

            return Risposta::scaricabile($this->pdf->genera($sezioni, $persona, $adesso->format('d/m/Y H:i')), $nome, 'application/pdf');
        }
        $json = [
            'generato_il' => $adesso->format('c'),
            'sezioni' => array_map(static fn (array $s): array => [
                'titolo' => $s['titolo'], 'conservazione' => $s['conservazione'], 'quanti' => count($s['elementi']), 'elementi' => $s['elementi'],
            ], $sezioni),
        ];

        return Risposta::scaricabile((string) json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $nome, 'application/json; charset=utf-8');
    }

    /** @param array<string, mixed> $utente */
    private function mostra(array $utente, string $errore = '', int $codice = 200): Risposta
    {
        $sezioni = [];
        foreach ($this->raccolta->di($utente) as $s) {
            $elementi = [];
            foreach ($s['elementi'] as $elemento) {
                $righe = [];
                foreach ($elemento as $etichetta => $valore) {
                    $righe[] = ['etichetta' => (string) $etichetta, 'valore' => RaccoltaMieiDati::inParole($valore)];
                }
                $elementi[] = ['righe' => $righe];
            }
            $sezioni[] = ['elementi' => $elementi, 'quanti' => count($elementi)] + $s;
        }

        // il contatto è quello scritto nel pannello (Testata e home): nessun indirizzo nel codice
        $cfg = $this->configurazione->riga() ?? [];
        $contatto = trim((string) ($cfg['footer_contatti'] ?? ''));
        $email = preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $contatto, $m) === 1 ? $m[0] : '';

        return Risposta::html(Vista::pagina('I miei dati', Vista::rendi('pubblico/i_miei_dati', [
            'sezioni' => $sezioni,
            'errore' => $errore,
            'massimo' => self::MAX_SCARICAMENTI,
            'campoCsrf' => $this->csrf->campo(),
            'dipartimento' => trim((string) ($cfg['footer_nome_dipartimento'] ?? '')),
            'contatto' => $contatto,
            'contattoEmail' => $email,
        ])), $codice);
    }
}
