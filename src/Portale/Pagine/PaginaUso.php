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
use App\Portale\AreeRepository;
use App\Portale\CatalogoPagineMenu;
use App\Portale\Instradamento\Rotte;
use App\Portale\MenuRepository;
use App\Portale\Pannello\ContestoPannello;
use App\Portale\Pannello\MenuModuli;
use App\Portale\PulsantiTelefono;
use App\Sistema\ContaUso;
use App\Sistema\RiepilogoUso;
use App\Sistema\UsoRepository;

/**
 * Sistema › Uso del portale (admin/uso.php), solo amministratori (PermessiPagine): che cosa dicono i conteggi d'uso (ContaUso) negli ultimi 7 giorni,
 * 30 giorni o 12 mesi, da leggere a schermo o scaricare in Excel, PDF o CSV. I conti sono in App\Sistema\RiepilogoUso. Solo lettura.
 */
final class PaginaUso implements Pagina
{
    private const PRIME = 20;

    public function __construct(
        private readonly UsoRepository $uso,
        private readonly ContaUso $conta,
        private readonly PulsantiTelefono $pulsanti,
        private readonly AreeRepository $aree,
        private readonly MenuRepository $menu,
        private readonly CatalogoPagineMenu $catalogo,
        private readonly ContestoPannello $contesto,
        private readonly Flash $flash,
        private readonly Orologio $orologio
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        $area = $this->contesto->area($r);
        $periodo = $r->query('periodo');
        if (!is_string($periodo) || !isset(RiepilogoUso::PERIODI[$periodo])) {
            $periodo = RiepilogoUso::PREDEFINITO;
        }
        $qui = 'uso.php?p_id=' . $area . '&periodo=' . $periodo;

        $giorni = RiepilogoUso::periodo($periodo, $this->orologio->adesso());
        $ora = $this->uso->somme($giorni['dal'], $giorni['al']);
        $prima = $this->uso->somme($giorni['primaDal'], $giorni['primaAl']);
        $primo = $this->uso->primoGiorno();
        $confrontabile = $primo !== null && $primo <= $giorni['primaDal'];

        $nomi = $this->nomiDellePagine();
        $pagine = array_map(
            static fn (array $gruppo): array => array_map(static fn (array $p): array => $p + ['nome' => $nomi[$p['chiave']] ?? $p['chiave']], $gruppo),
            RiepilogoUso::pagine($ora, $prima, $confrontabile)
        );
        $pulsanti = $this->pulsantiConNome($ora, $prima, $confrontabile);
        $dispositivi = RiepilogoUso::dispositivi($ora, $prima, $confrontabile);
        $gruppi = RiepilogoUso::gruppi($ora, $prima, $confrontabile);
        $moduli = RiepilogoUso::moduli($ora, $prima, $confrontabile);
        $rapide = RiepilogoUso::azioniRapide($ora, $prima, $confrontabile);

        $formato = $r->query('scarica');
        if (is_string($formato) && $formato !== '') {
            return $this->esporta($formato, $periodo, $giorni, $pagine, $pulsanti, $rapide, $dispositivi, $gruppi, $moduli, $qui);
        }

        $tutte = $r->query('tutte') === '1';
        $spento = !$this->conta->acceso();

        return Risposta::html(Vista::pannello('Uso del portale', Vista::rendi('pannello/uso', [
            'area' => $area,
            'periodo' => $periodo,
            'periodi' => array_map(static fn (int|string $k, string $nome): array => ['valore' => (string) $k, 'nome' => $nome, 'scelto' => (string) $k === $periodo ? 1 : 0],
                array_keys(RiepilogoUso::PERIODI), RiepilogoUso::PERIODI),
            'dal' => self::data($giorni['dal']),
            'al' => self::data($giorni['al']),
            'acceso' => $spento ? 0 : 1,
            'primoGiorno' => $primo === null ? '' : self::data($primo),
            'scarica' => $qui,
            'vuoto' => $ora === [] ? $this->riquadroVuoto($spento, $area) : '',
            'pagine' => [
                $this->blocco('Pagine del sito', $pagine['pubbliche'], $tutte),
                $this->blocco('Pagine del pannello', $pagine['pannello'], $tutte),
            ],
            'pulsanti' => self::conBarra(array_map(static fn (array $p): array => $p + ['valore' => RiepilogoUso::numero($p['n'])], $pulsanti)),
            'maiUsati' => implode(', ', array_column(array_filter($pulsanti, static fn (array $p): bool => $p['acceso'] && $p['n'] === 0), 'nome')),
            'rapide' => self::conBarra(array_map(static fn (array $p): array => $p + ['valore' => RiepilogoUso::numero($p['n'])], $rapide)),
            'dispositivi' => self::conBarra(array_map(static fn (array $p): array => $p + ['valore' => RiepilogoUso::numero($p['n'])], $dispositivi)),
            'gruppi' => self::conBarra($gruppi, 'quanto'),
            'moduli' => array_map(static fn (array $m): array => [
                'nome' => $m['nome'], 'iniziati' => RiepilogoUso::numero($m['iniziati']), 'inviati' => RiepilogoUso::numero($m['inviati']),
                'varIniziati' => $m['varIniziati'], 'varInviati' => $m['varInviati'], 'suCento' => $m['suCento'],
                // la barra è la quota che arriva in fondo
                'barra' => ctype_digit($m['suCento']) ? (int) $m['suCento'] : 0,
            ], $moduli),
        ])));
    }

    /**
     * Chiave di una pagina => come si chiama: titolo della rotta, voce del menu (pannello, sito o catalogo delle pagine da mettere nel menu), titolo
     * dell'area. Vince il primo che c'è.
     *
     * @return array<string, string>
     */
    private function nomiDellePagine(): array
    {
        $nomi = ['index' => 'Home'];
        foreach (Rotte::elenco() as $rotta) {
            $nomi[$rotta->percorso] ??= $rotta->titolo;
        }
        foreach (MenuModuli::moduli() as $modulo) {
            foreach (MenuModuli::voci($modulo) as $voce) {
                if (preg_match('~^([a-z0-9_]+)\.php\z~', (string) $voce['href'], $m) === 1) {
                    $nomi['admin/' . $m[1]] ??= (string) $voce['testo'];
                }
            }
        }
        foreach (MenuModuli::SCHEDE_SISTEMA as $file => [, $nome]) {
            $nomi['admin/' . basename((string) $file, '.php')] ??= $nome;
        }
        foreach ($this->menu->righe() as $voce) {
            if (preg_match('~^([a-z0-9_-]+)\.php\z~', (string) ($voce['url'] ?? ''), $m) === 1 && trim((string) ($voce['etichetta'] ?? '')) !== '') {
                $nomi[$m[1]] ??= trim((string) $voce['etichetta']);
            }
        }
        foreach ($this->catalogo->catalogo() as $voci) {
            foreach ($voci as [$etichetta, $url]) {
                if (preg_match('~^([a-z0-9_-]+)\.php\z~', $url, $m) === 1) {
                    $nomi[$m[1]] ??= $etichetta;
                }
            }
        }
        foreach ($this->aree->tutte() as $a) {
            $nomi['area:' . (int) $a['id']] = (string) $a['titolo'];
            $nomi[(string) $a['slug']] ??= (string) $a['titolo'];
        }

        return $nomi;
    }

    /**
     * I pulsanti con il nome che si vede.
     *
     * @return list<array{chiave: string, acceso: bool, n: int, prima: int, variazione: string, nome: string}>
     */
    private function pulsantiConNome(array $ora, array $prima, bool $confrontabile): array
    {
        $elenco = $this->pulsanti->elenco();
        $titoli = array_column($elenco, 'titolo', 'chiave');

        return array_map(
            static fn (array $p): array => $p + ['nome' => ($titoli[$p['chiave']] ?? '') !== '' ? (string) $titoli[$p['chiave']] : (PulsantiTelefono::PORTALE[$p['chiave']][0] ?? $p['chiave'])],
            RiepilogoUso::pulsanti($ora, $prima, $confrontabile, $elenco)
        );
    }

    /**
     * Una tabella di pagine: le prime 20, o tutte.
     *
     * @param list<array{nome: string, n: int, variazione: string}> $pagine
     * @return array{titolo: string, righe: list<array<string, mixed>>, nascoste: int, totale: int}
     */
    private function blocco(string $titolo, array $pagine, bool $tutte): array
    {
        $righe = self::conBarra(array_map(static fn (array $p): array => ['nome' => $p['nome'], 'n' => $p['n'], 'valore' => RiepilogoUso::numero($p['n']), 'variazione' => $p['variazione']], $pagine));
        $mostrate = $tutte ? $righe : array_slice($righe, 0, self::PRIME);

        return ['titolo' => $titolo, 'righe' => $mostrate, 'nascoste' => count($righe) - count($mostrate), 'totale' => count($righe)];
    }

    /**
     * Aggiunge a ogni riga la lunghezza della barra, in centesimi del valore più grande.
     *
     * @param list<array<string, mixed>> $righe
     * @return list<array<string, mixed>>
     */
    private static function conBarra(array $righe, string $campo = 'n'): array
    {
        $massimo = $righe === [] ? 0 : max(array_column($righe, $campo));

        return array_map(static fn (array $r): array => $r + ['barra' => $massimo > 0 ? (int) round($r[$campo] * 100 / $massimo) : 0], $righe);
    }

    private function riquadroVuoto(bool $spento, int $area): string
    {
        if (!function_exists('ui_vuoto')) {
            require_once dirname(__DIR__, 3) . '/inc/ui.php';
        }

        return ui_vuoto(
            'fa-chart-simple', 'Nessun conteggio in questo periodo',
            $spento ? 'Il conteggio è spento: finché non lo si accende dalla pagina Sistema non si registra niente.' : 'Il conteggio è acceso: i numeri compaiono appena qualcuno apre una pagina.',
            $spento ? 'sistema.php?p_id=' . $area . '#uso' : '', $spento ? 'Vai alla pagina Sistema' : ''
        );
    }

    /**
     * Un file solo, con i blocchi uno sotto l'altro. I numeri piccoli dei gruppi restano nascosti anche qui.
     *
     * @param array{dal: string, al: string} $giorni
     */
    private function esporta(string $formato, string $periodo, array $giorni, array $pagine, array $pulsanti, array $rapide, array $dispositivi, array $gruppi, array $moduli, string $qui): Risposta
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
        foreach (['pubbliche' => 'Pagine del sito', 'pannello' => 'Pagine del pannello'] as $k => $sezione) {
            foreach ($pagine[$k] as $p) {
                $righe[] = [$sezione, $p['nome'], RiepilogoUso::numero($p['n']), RiepilogoUso::numero($p['prima']), $p['variazione']];
            }
        }
        foreach ($pulsanti as $p) {
            $righe[] = ['Pulsanti «Cosa vuoi fare?»', $p['nome'] . ($p['acceso'] ? '' : ' (spento)'), RiepilogoUso::numero($p['n']), RiepilogoUso::numero($p['prima']), $p['variazione']];
        }
        foreach ($rapide as $p) {
            $righe[] = ['Azioni rapide', $p['nome'], RiepilogoUso::numero($p['n']), RiepilogoUso::numero($p['prima']), $p['variazione']];
        }
        foreach ($dispositivi as $d) {
            $righe[] = ['Dispositivi', $d['nome'], RiepilogoUso::numero($d['n']), RiepilogoUso::numero($d['prima']), $d['variazione']];
        }
        foreach ($gruppi as $g) {
            $righe[] = ['Gruppi di persone', $g['nome'], $g['valore'], $g['prima'], $g['variazione']];
        }
        foreach ($moduli as $m) {
            $righe[] = ['Moduli', $m['nome'] . ': iniziati', RiepilogoUso::numero($m['iniziati']), RiepilogoUso::numero($m['primaIniziati']), $m['varIniziati']];
            $righe[] = ['Moduli', $m['nome'] . ': inviati', RiepilogoUso::numero($m['inviati']), RiepilogoUso::numero($m['primaInviati']), $m['varInviati']];
            $righe[] = ['Moduli', $m['nome'] . ': su 100 arrivano in fondo', $m['suCento'], '', ''];
        }
        $adesso = $this->orologio->adesso();
        $tab = new TabellaEsportabile('Uso del portale', ['Sezione', 'Voce', 'Numero', 'Periodo prima', 'Variazione'], $righe,
            'Ultimi ' . RiepilogoUso::PERIODI[$periodo] . ' (' . self::data($giorni['dal']) . ' – ' . self::data($giorni['al']) . ') · sono aperture, non persone · stampato il '
            . $adesso->format('d/m/Y'), [3, 5, 1, 1, 2]);
        $nome = 'Uso_del_portale_' . $periodo . '_' . $adesso->format('Y-m-d');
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

    private static function data(string $giorno): string
    {
        return date('d/m/Y', (int) strtotime($giorno));
    }
}
