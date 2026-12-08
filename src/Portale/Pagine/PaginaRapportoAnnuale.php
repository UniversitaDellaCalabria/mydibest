<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Flash;
use App\Core\Orologio;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Infrastructure\Documenti\TabellaEsportabile;
use App\Portale\Pannello\ContestoPannello;
use App\Sistema\RapportoAnnuale;

/**
 * Sistema › Rapporto annuale (admin/rapporto_annuale.php), solo amministratori (PermessiPagine): i numeri di un anno solare
 * (eventi area per area e gli altri moduli) da leggere a schermo o scaricare in Excel, PDF o CSV. Solo lettura.
 */
final class PaginaRapportoAnnuale implements Pagina
{
    public function __construct(
        private readonly RapportoAnnuale $rapporto,
        private readonly ContestoPannello $contesto,
        private readonly Flash $flash,
        private readonly Orologio $orologio
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        $area = $this->contesto->area($r);
        $annoCorrente = (int) $this->orologio->adesso()->format('Y');
        $anni = $this->rapporto->anni($annoCorrente);
        $anno = (int) ($r->query('anno') ?? $annoCorrente);
        if (!in_array($anno, $anni, true)) {
            $anno = $annoCorrente;
        }
        $qui = 'rapporto_annuale.php?p_id=' . $area . '&anno=' . $anno;
        $eventi = $this->rapporto->eventiPerArea($anno);
        $altri = $this->rapporto->altriNumeri($anno);

        $formato = (string) ($r->query('scarica') ?? '');
        if ($formato !== '') {
            return $this->esporta($formato, $anno, $eventi, $altri, $qui);
        }

        return Risposta::html(Vista::pannello('Rapporto annuale', Vista::rendi('pannello/rapporto_annuale', [
            'area' => $area,
            'anno' => $anno,
            'anni' => array_map(static fn (int $a): array => ['valore' => $a, 'scelto' => $a === $anno ? 1 : 0], $anni),
            'inCorso' => $anno === $annoCorrente ? 1 : 0,
            'scarica' => $qui,
            'eventi' => $eventi,
            'altri' => array_map(static fn (array $x): array => ['modulo' => $x['modulo'], 'voce' => $x['voce'], 'valore' => self::numero($x['valore'])], $altri),
        ])));
    }

    /**
     * Un file solo con le due tabelle una sotto l'altra (colonne: Sezione, Voce, Eventi, Turni, Iscrizioni, Presenze / Numero).
     *
     * @param list<array{area: string, eventi: int, turni: int, iscrizioni: int, presenze: int}> $eventi
     * @param list<array{modulo: string, voce: string, valore: ?int}> $altri
     */
    private function esporta(string $formato, int $anno, array $eventi, array $altri, string $qui): Risposta
    {
        if (!isset(TabellaEsportabile::FORMATI[$formato])) {
            $this->flash->imposta('Formato non disponibile.', 'danger');

            return Risposta::vai($qui);
        }
        if ($formato === 'xlsx' && !class_exists(\ZipArchive::class)) {
            $this->flash->imposta('Su questo server il file Excel non si può creare: scarica il CSV, che si apre con Excel.', 'warning');

            return Risposta::vai($qui);
        }
        $righe = [];
        foreach ($eventi as $e) {
            $righe[] = ['Eventi', $e['area'], (string) $e['eventi'], (string) $e['turni'], (string) $e['iscrizioni'], (string) $e['presenze']];
        }
        foreach ($altri as $x) {
            $righe[] = [$x['modulo'], $x['voce'], '', '', '', self::numero($x['valore'])];
        }
        $adesso = $this->orologio->adesso();
        $tab = new TabellaEsportabile('Rapporto annuale ' . $anno, ['Sezione', 'Voce', 'Eventi', 'Turni', 'Iscrizioni', 'Presenze / numero'], $righe,
            'Anno solare ' . $anno . ($anno === (int) $adesso->format('Y') ? ' (in corso)' : '') . ' · stampato il ' . $adesso->format('d/m/Y'), [3, 6, 1, 1, 1, 2]);
        $nome = 'Rapporto_annuale_' . $anno;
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

    private static function numero(?int $n): string
    {
        return $n === null ? '—' : number_format($n, 0, ',', '.');
    }
}
