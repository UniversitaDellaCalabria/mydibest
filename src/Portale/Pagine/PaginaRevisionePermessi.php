<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Csrf;
use App\Auth\Flash;
use App\Auth\Sessione;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Infrastructure\Audit\AuditLog;
use App\Infrastructure\Documenti\TabellaEsportabile;
use App\Portale\Pannello\ContestoPannello;
use App\Portale\Revisione\RaccoltaPermessi;
use App\Portale\Revisione\RimozionePermessi;
use App\Sistema\ImpostazioniSistemaRepository;

/**
 * Sistema › Revisione dei permessi (admin/revisione_permessi.php), solo amministratori (PermessiPagine): tutti i permessi in più di un utente normale,
 * da confermare o togliere uno per uno; «Revisione finita» registra la data (da lì partono il promemoria del cron e il semaforo della Salute del sito).
 * Le conferme valgono fino a «Revisione finita» e stanno nella sessione di chi fa la revisione.
 */
final class PaginaRevisionePermessi implements Pagina
{
    private const CONFERMATI = 'revisione_confermati';

    public function __construct(
        private readonly RaccoltaPermessi $raccolta,
        private readonly RimozionePermessi $rimozione,
        private readonly ImpostazioniSistemaRepository $impostazioni,
        private readonly ContestoPannello $contesto,
        private readonly Csrf $csrf,
        private readonly Flash $flash,
        private readonly Sessione $sessione,
        private readonly AuditLog $audit,
        private readonly IndirizzoClient $indirizzo,
        private readonly Orologio $orologio
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        $area = $this->contesto->area($r);
        $qui = 'revisione_permessi.php?p_id=' . $area;
        if ($r->eUnPost()) {
            return Risposta::vai($qui . $this->salva($r)); // il token è già stato verificato dal Nucleo
        }

        $righe = $this->raccolta->tutti();
        $formato = (string) ($r->query('scarica') ?? '');
        if ($formato !== '') {
            return $this->esporta($formato, $righe, $qui);
        }

        $confermati = $this->confermati();
        $ultima = $this->impostazioni->revisionePermessiIl();

        return Risposta::html(Vista::pannello('Revisione dei permessi', Vista::rendi('pannello/revisione_permessi', [
            'area' => $area,
            'campoCsrf' => $this->csrf->campo(),
            'ultima' => $ultima === null ? '' : date('d/m/Y', $ultima),
            'daFare' => ImpostazioniSistemaRepository::revisioneDaFare($ultima, $this->orologio->adesso()->getTimestamp()) ? 1 : 0,
            'righe' => array_map(static fn (array $x): array => [
                'ancora' => self::ancora($x['chiave']),
                'chiave' => $x['chiave'],
                'persona' => $x['persona'],
                'email' => $x['email'],
                'permesso' => $x['permesso'],
                'dal' => self::data($x['dal']),
                'ultimo' => self::ultimo($x),
                'togli' => $x['togli'] ? 1 : 0,
                'fermo' => $x['fermo'] ? 1 : 0,
                'confermato' => in_array($x['chiave'], $confermati, true) ? 1 : 0,
            ], $righe),
            'persone' => count(array_unique(array_map(static fn (array $x): string => $x['utente_id'] > 0 ? 'u' . $x['utente_id'] : $x['persona'] . '|' . $x['email'], array_filter($righe, static fn (array $x): bool => $x['persona_vera'])))),
            'fermi' => count(array_filter($righe, static fn (array $x): bool => $x['fermo'])),
            'confermati' => count(array_filter($righe, static fn (array $x): bool => in_array($x['chiave'], $confermati, true))),
        ])));
    }

    /** @return string l'ancora a cui tornare (o vuota) */
    private function salva(Richiesta $r): string
    {
        $chi = (int) $this->sessione->leggi('utente_id');
        if ($r->post('conferma') !== null) {
            $chiave = (string) $r->post('conferma');
            if ($this->raccolta->riga($chiave) !== null) {
                $this->sessione->scrivi(self::CONFERMATI, array_values(array_unique(array_merge($this->confermati(), [$chiave]))));
            }

            return '#' . self::ancora($chiave);
        }
        if ($r->post('togli') !== null) {
            $esito = $this->rimozione->togli((string) $r->post('togli'), $chi, $this->indirizzo->ip() ?? 'Sconosciuto');
            $this->flash->imposta($esito->messaggio, $esito->riuscito ? 'success' : 'danger');
        } elseif ($r->post('finita') !== null) {
            $righe = $this->raccolta->tutti();
            $confermati = array_filter($righe, fn (array $x): bool => in_array($x['chiave'], $this->confermati(), true));
            $this->registra(ImpostazioniSistemaRepository::AZIONE_REVISIONE, ['Permessi' => count($righe), 'Confermati uno per uno' => count($confermati)]);
            $this->sessione->togli(self::CONFERMATI);
            $this->flash->imposta('Revisione registrata. La prossima tra sei mesi.');
        }

        return '';
    }

    /** @return list<string> */
    private function confermati(): array
    {
        $v = $this->sessione->leggi(self::CONFERMATI);

        return is_array($v) ? array_values(array_map('strval', $v)) : [];
    }

    /** @param list<array<string, mixed>> $righe */
    private function esporta(string $formato, array $righe, string $qui): Risposta
    {
        if (!isset(TabellaEsportabile::FORMATI[$formato])) {
            $this->flash->imposta('Formato non disponibile.', 'danger');

            return Risposta::vai($qui);
        }
        if ($formato === 'xlsx' && !class_exists(\ZipArchive::class)) {
            $this->flash->imposta('Su questo server il file Excel non si può creare: scarica il CSV, che si apre con Excel.', 'warning');

            return Risposta::vai($qui);
        }
        $dati = array_map(static fn (array $x): array => [
            $x['persona'], $x['email'], $x['permesso'], self::data($x['dal']),
            self::ultimo($x),
            $x['fermo'] ? 'sì' : '',
        ], $righe);
        $adesso = $this->orologio->adesso();
        $tab = new TabellaEsportabile('Revisione dei permessi', ['Persona', 'Email', 'Può fare', 'Da quando', 'Ultimo accesso', 'Fermo da più di 12 mesi'], $dati,
            count($dati) . ' permessi · stampato il ' . $adesso->format('d/m/Y'), [3, 4, 7, 2, 2, 2]);
        $nome = 'Revisione_permessi_' . $adesso->format('Y-m-d');
        $this->registra('Revisione dei permessi esportata', ['Formato' => $formato, 'Righe' => count($dati)]);
        if ($formato === 'csv') {
            return Risposta::scaricabile($tab->csv(), $nome . '.csv', 'text/csv; charset=utf-8');
        }
        if ($formato === 'pdf') {
            return Risposta::scaricabile($tab->pdf(), $nome . '.pdf', 'application/pdf');
        }
        $tmp = $tab->xlsx();
        if ($tmp === null) {
            $this->flash->imposta('Il file Excel non si è potuto creare: scarica il CSV.', 'warning');

            return Risposta::vai($qui);
        }

        return Risposta::file($tmp, $nome . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', true);
    }

    /** @param array<string, mixed> $x una riga di RaccoltaPermessi */
    private static function ultimo(array $x): string
    {
        if ($x['ultimo_accesso'] !== '') {
            return self::data($x['ultimo_accesso']);
        }

        return $x['utente_id'] > 0 || !$x['persona_vera'] ? 'mai' : 'nessun account';
    }

    private static function ancora(string $chiave): string
    {
        return 'r-' . substr(sha1($chiave), 0, 12);
    }

    private static function data(string $quando): string
    {
        $t = $quando !== '' ? strtotime($quando) : false;

        return $t ? date('d/m/Y', $t) : '—';
    }

    /** @param array<string, mixed> $dettagli */
    private function registra(string $azione, array $dettagli): void
    {
        $uid = (int) $this->sessione->leggi('utente_id');
        if ($uid > 0) {
            $this->audit->registra($uid, $azione, $dettagli, $this->indirizzo->ip() ?? 'Sconosciuto');
        }
    }
}
