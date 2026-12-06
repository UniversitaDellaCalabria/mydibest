<?php

declare(strict_types=1);

namespace App\Risorse\Vista;

use App\Core\Orologio;
use App\Portale\Colori;
use App\Risorse\CalendarioRisorse;
use App\Risorse\Chiusure;
use App\Risorse\Costanti;
use App\Risorse\RichiestaRisorsaRepository;
use App\Risorse\RisorsaRepository;
use App\Risorse\ServizioRisorse;
use App\Risorse\StatiRichiesta;

/**
 * UNA sola vista a calendario delle risorse, usata dal pannello (admin/prenotazioni_risorse.php), dalla pagina pubblica dell'area
 * (calendario_area.php) e da «Gestisci la risorsa» (risorsa_gestisci.php):
 *  - giorno e settimana: griglia risorse × ore con le prenotazioni a blocchi colorati e le ore chiuse in rosso;
 *  - settimana condensata: una riga per risorsa e una colonna per ognuno dei sette giorni, nella cella le prenotazioni del giorno come etichette
 *    brevi «09:00–11:00 Rossi» (una prenotazione di più giorni compare su ogni giorno che tocca); cella rossa se la risorsa è chiusa tutto il
 *    giorno, a strisce rosse se è chiusa solo per alcune ore;
 *  - mese: calendario con il numero di prenotazioni per giorno.
 * I laboratori a campioni (risorsa con modalita = 'richiesta') non hanno ore da prenotare: nessuna cella è prenotabile. Le richieste aperte con una data di
 * consegna stimata (presa in carico, in lavorazione, pronta) compaiono SULLA DATA DI CONSEGNA, come etichetta «Consegna · Rossi · 12 campioni» (il nome e i
 * campioni solo a chi vede i nomi della risorsa, agli altri «Consegna prevista»), col colore dello stato e il collegamento alla scheda per chi può vederla
 * (chi gestisce la risorsa e chi ha fatto la richiesta). Nel mese e nella settimana condensata sono etichette nelle celle del giorno; nel giorno e nella
 * settimana la riga della risorsa dice «Su richiesta» con le stesse etichette del giorno, senza ore.
 *
 * Chi vede i nomi lo decide ogni volta la RISORSA (opzione `vede_nomi`, una funzione che riceve la riga della risorsa: la regola sta in
 * PermessiRisorsa::vedeNomi); agli altri si mostra «Prenotato» (e «La tua prenotazione» per le proprie).
 * Un clic su un'ora libera porta alla prenotazione di quella risorsa a quell'ora (opzione `url_slot`, che dice anche chi non può prenotare:
 * restituisce null e la cella non è un collegamento).
 */
final class Calendario
{
    public const VISTE = ['giorno' => 'Giorno', 'settimana' => 'Settimana', 'condensata' => 'Condensata', 'mese' => 'Mese'];

    public function __construct(private RisorsaRepository $risorse, private Orologio $orologio, private ?ServizioRisorse $servizio = null, private ?RichiestaRisorsaRepository $richieste = null)
    {
    }

    /**
     * $risorse: righe di risorse (già filtrate). $o:
     *  - vista (giorno|settimana|condensata|mese), data (Y-m-d), uid (utente collegato o 0);
     *  - vede_nomi: fn(array $risorsa): bool — chi gestisce la risorsa vede i nomi (PermessiRisorsa::vedeNomi); assente = nessuno;
     *  - url: fn(array $cambia): string per navigazione e filtri; url_risorsa: fn(int $id, string $data): string;
     *  - url_slot (facoltativa): fn(array $risorsa, string $inizio 'Y-m-d H:i:s'): ?string — dove porta un'ora libera, null = non si può prenotare;
     *  - url_prenotazione (facoltativa): fn(array $prenotazione, array $risorsa): ?string — la scheda di una prenotazione (solo dove si vedono i nomi);
     *  - url_richiesta (facoltativa): fn(array $richiesta, array $risorsa): string — la scheda di una richiesta a campioni; assente = etichette senza collegamento;
     *  - aree (facoltativa): list di ['titolo' => , 'url' => , 'corrente' => bool]: il menu delle aree, solo se sono più di una;
     *  - filtri (['tipo' => '', 'capienza' => 0]), campi_nascosti, senza_filtri (true = niente filtri per tipo e capienza).
     *
     * @param list<array<string, mixed>> $risorse
     * @param array<string, mixed> $o
     */
    public function html(array $risorse, array $o): string
    {
        $oggi = $this->orologio->adesso()->format('Y-m-d');
        $h = fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $vista = isset(self::VISTE[$o['vista'] ?? '']) ? (string) $o['vista'] : 'settimana';
        $data = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($o['data'] ?? '')) ? (string) $o['data'] : $oggi;
        $url = $o['url'];
        [$dal, $al] = CalendarioRisorse::periodo($vista, $data);
        $pren = $this->risorse->nelPeriodo(array_map('intval', array_column($risorse, 'id')), $dal, $al);
        // Le consegne stimate dei laboratori a campioni (solo per le risorse «su richiesta»; senza il repository delle richieste non ce ne sono)
        $ids_richiesta = [];
        foreach ($risorse as $r) {
            if (self::aRichiesta($r)) {
                $ids_richiesta[] = (int) $r['id'];
            }
        }
        $consegne = $this->richieste !== null && $ids_richiesta !== [] ? $this->richieste->consegneNelPeriodo($ids_richiesta, $dal, $al) : [];
        $leg = Costanti::LEGENDA_CALENDARIO;
        $uid = (int)($o['uid'] ?? 0);
        $mesi = [1 => 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

        // Navigazione: precedente / oggi / successivo e titolo del periodo
        $passo = ['giorno' => '1 day', 'settimana' => '7 days', 'condensata' => '7 days', 'mese' => '1 month'][$vista];
        $prec = date('Y-m-d', strtotime("-$passo", strtotime($vista === 'mese' ? $dal : $data)));
        $succ = date('Y-m-d', strtotime("+$passo", strtotime($vista === 'mese' ? $dal : $data)));
        $titolo = $vista === 'mese' ? ucfirst($mesi[(int)date('n', (int) strtotime($dal))]) . ' ' . date('Y', (int) strtotime($dal))
                : ($dal === $al ? Costanti::GIORNI[(int)date('N', (int) strtotime($dal))] . ' ' . date('d/m/Y', (int) strtotime($dal)) : date('d/m/Y', (int) strtotime($dal)) . ' – ' . date('d/m/Y', (int) strtotime($al)));

        $out = '<div class="cal-ris">';

        // Scelta dell'area (come «Calendari» di LibreBooking): solo se ce n'è più di una
        $aree = $o['aree'] ?? [];
        if (count($aree) > 1) {
            $out .= '<div class="cal-ris-aree mb-2"><label class="form-label small fw-bold mb-0" for="calRisArea">Calendario</label>'
                  . '<select class="form-select form-select-sm" id="calRisArea" data-vai="__V__">';
            foreach ($aree as $a) {
                $out .= '<option value="' . $h($a['url']) . '"' . (!empty($a['corrente']) ? ' selected' : '') . '>' . $h($a['titolo']) . '</option>';
            }
            $out .= '</select></div>';
        }

        $out .= '<div class="cal-ris-barra d-flex flex-wrap align-items-center gap-2 mb-2">'
              . '<div class="btn-group btn-group-sm" role="group" aria-label="Vista">';
        foreach (self::VISTE as $k => $n) {
            $out .= '<a class="btn ' . ($vista === $k ? 'btn-dark' : 'btn-outline-dark') . '" href="' . $h($url(['vista' => $k, 'data' => $data])) . '"' . ($vista === $k ? ' aria-current="true"' : '') . '>' . $n . '</a>';
        }
        $out .= '</div><div class="d-flex align-items-center gap-1 mx-auto">'
              . '<a class="btn btn-sm btn-light" href="' . $h($url(['vista' => $vista, 'data' => $oggi])) . '" title="Oggi" aria-label="Vai a oggi"><i class="fa fa-house" aria-hidden="true"></i></a>'
              . '<a class="btn btn-sm btn-light" href="' . $h($url(['vista' => $vista, 'data' => $prec])) . '" aria-label="Periodo precedente"><i class="fa fa-arrow-left" aria-hidden="true"></i></a>'
              . '<span class="fw-bold px-2 cal-ris-titolo">' . $h($titolo) . '</span>'
              . '<a class="btn btn-sm btn-light" href="' . $h($url(['vista' => $vista, 'data' => $succ])) . '" aria-label="Periodo successivo"><i class="fa fa-arrow-right" aria-hidden="true"></i></a>'
              . '<form method="GET" class="d-inline m-0 ms-1" data-no-invio><label class="visually-hidden" for="calRisData">Vai al giorno</label>'
              . '<input type="date" id="calRisData" class="form-control form-control-sm" value="' . $h($data) . '" data-vai="' . $h($url(['vista' => $vista, 'data' => '__V__'])) . '"></form>'
              . '</div><button type="button" class="btn btn-sm btn-outline-secondary" data-stampa><i class="fa fa-print me-1" aria-hidden="true"></i>Stampa</button></div>';

        // Filtri: tipo di risorsa e capienza minima
        if (empty($o['senza_filtri'])) {
            $f = $o['filtri'] ?? [];
            $out .= '<form method="GET" class="cal-ris-filtri d-flex flex-wrap gap-2 align-items-end mb-2">';
            foreach ($o['campi_nascosti'] ?? [] as $k => $v) {
                $out .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '">';
            }
            $out .= '<input type="hidden" name="vista" value="' . $h($vista) . '"><input type="hidden" name="data" value="' . $h($data) . '">'
                  . '<div><label class="form-label small fw-bold mb-0" for="calRisTipo">Tipo di risorsa</label><select class="form-select form-select-sm" id="calRisTipo" name="tipo_ris"><option value="">Tutte</option>';
            foreach (Costanti::TIPI as $k => [$n, $_]) {
                $out .= '<option value="' . $k . '"' . (($f['tipo'] ?? '') === $k ? ' selected' : '') . '>' . $h($n) . '</option>';
            }
            $out .= '</select></div><div><label class="form-label small fw-bold mb-0" for="calRisCap">Capienza minima</label><input type="number" min="0" class="form-control form-control-sm cal-ris-cap" id="calRisCap" name="capienza" value="' . ((int)($f['capienza'] ?? 0) ?: '') . '"></div>'
                  . '<button class="btn btn-sm btn-primary fw-bold"><i class="fa fa-filter me-1" aria-hidden="true"></i>Filtra</button>'
                  . (!empty($f['tipo']) || !empty($f['capienza']) ? '<a class="btn btn-sm btn-outline-secondary" href="' . $h($url(['vista' => $vista, 'data' => $data, 'tipo_ris' => '', 'capienza' => ''])) . '">Togli i filtri</a>' : '')
                  . '</form>';
        }

        // Legenda
        $out .= '<div class="cal-ris-legenda d-flex flex-wrap gap-2 mb-2" aria-label="Legenda">';
        foreach ($leg as $k => [$n, $bg, $fg]) {
            if ($k === 'mia' && !$uid) {
                continue;
            }
            $out .= '<span class="cal-ris-leg" style="background:' . $bg . ';color:' . $fg . ';">' . $n . '</span>';
        }
        $out .= '</div>';

        if (!$risorse) {
            return $out . '<div class="alert alert-light border">Nessuna risorsa con questi filtri.</div></div>';
        }

        if ($vista === 'mese') {
            return $out . $this->mese($risorse, $pren, $consegne, $dal, $al, $oggi, $uid, $url, $o) . '</div>';
        }
        if ($vista === 'condensata') {
            return $out . $this->condensata($risorse, $pren, $consegne, $dal, $oggi, $o) . '</div>';
        }

        return $out . $this->griglia($risorse, $pren, $consegne, $dal, $al, $oggi, $o) . '</div>';
    }

    /**
     * Calendario del mese: per ogni giorno quante prenotazioni ci sono (in sospeso a parte) e, sotto, le consegne stimate dei laboratori a campioni.
     *
     * @param list<array<string, mixed>> $risorse
     * @param array<int, list<array<string, mixed>>> $pren
     * @param array<int, list<array<string, mixed>>> $consegne
     * @param array<string, mixed> $o
     */
    private function mese(array $risorse, array $pren, array $consegne, string $dal, string $al, string $oggi, int $uid, callable $url, array $o): string
    {
        $per_risorsa = [];
        foreach ($risorse as $r) {
            $per_risorsa[(int) $r['id']] = $r;
        }
        $consegne_giorno = [];
        foreach ($consegne as $rid => $lista) {
            foreach ($lista as $q) {
                $consegne_giorno[(string) $q['consegna_stimata']][] = [$q, $per_risorsa[$rid] ?? ['id' => $rid, 'nome' => '']];
            }
        }
        $h = fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $leg = Costanti::LEGENDA_CALENDARIO;
        $per_giorno = [];
        foreach ($pren as $lista) {
            foreach ($lista as $p) {
                // una prenotazione di più giorni (un mezzo) conta su ogni giorno che tocca, dentro il mese mostrato
                $t_fin = (int) strtotime((string) $p['fine']);
                $ultimo = date('Y-m-d', max((int) strtotime((string) $p['inizio']), $t_fin - 1));
                for ($t_g = (int) strtotime(max(substr($p['inizio'], 0, 10), $dal)); date('Y-m-d', $t_g) <= min($ultimo, $al); $t_g = (int) strtotime('+1 day', $t_g)) {
                    $g = date('Y-m-d', $t_g);
                    $per_giorno[$g]['n'] = ($per_giorno[$g]['n'] ?? 0) + 1;
                    if ($p['stato'] === 'da_approvare') {
                        $per_giorno[$g]['sospese'] = ($per_giorno[$g]['sospese'] ?? 0) + 1;
                    }
                    if ($uid && (int)$p['utente_id'] === $uid) {
                        $per_giorno[$g]['mie'] = ($per_giorno[$g]['mie'] ?? 0) + 1;
                    }
                }
            }
        }
        $out = '<div class="table-responsive"><table class="table table-bordered cal-ris-mese mb-0"><thead><tr>';
        foreach (Costanti::GIORNI as $n) {
            $out .= '<th scope="col" class="text-center small">' . mb_substr($n, 0, 3) . '</th>';
        }
        $out .= '</tr></thead><tbody><tr>';
        $primo = (int) strtotime($dal);
        $vuoti = (int)date('N', $primo) - 1;
        for ($i = 0; $i < $vuoti; $i++) {
            $out .= '<td class="bg-light"></td>';
        }
        for ($t = $primo, $col = $vuoti; $t <= (int) strtotime($al); $t = (int) strtotime('+1 day', $t), $col++) {
            if ($col > 0 && $col % 7 === 0) {
                $out .= '</tr><tr>';
            }
            $g = date('Y-m-d', $t);
            $x = $per_giorno[$g] ?? [];
            $out .= '<td class="' . ($g === $oggi ? 'cal-ris-oggi' : '') . '"><a class="d-block text-decoration-none" href="' . $h($url(['vista' => 'giorno', 'data' => $g])) . '">'
                  . '<span class="fw-bold">' . (int)date('j', $t) . '</span>'
                  . (!empty($x['n']) ? '<span class="d-block small text-dark">' . $x['n'] . ' ' . ($x['n'] === 1 ? 'prenotazione' : 'prenotazioni') . '</span>' : '')
                  . (!empty($x['sospese']) ? '<span class="badge" style="background:' . $leg['sospesa'][1] . ';">' . $x['sospese'] . ' in sospeso</span> ' : '')
                  . (!empty($x['mie']) ? '<span class="badge" style="background:' . $leg['mia'][1] . ';">' . $x['mie'] . ' tue</span>' : '')
                  . '</a>';
            foreach ($consegne_giorno[$g] ?? [] as [$q, $r_q]) {
                $out .= $this->consegna($q, $r_q, $o);
            }
            $out .= '</td>';
        }
        while ($col % 7 !== 0) {
            $out .= '<td class="bg-light"></td>';
            $col++;
        }

        return $out . '</tr></tbody></table></div>';
    }

    /**
     * Settimana condensata: righe = risorse, colonne = i sette giorni.
     *
     * @param list<array<string, mixed>> $risorse
     * @param array<int, list<array<string, mixed>>> $pren
     * @param array<int, list<array<string, mixed>>> $consegne richieste a campioni con la consegna nella settimana, per risorsa
     * @param array<string, mixed> $o
     */
    private function condensata(array $risorse, array $pren, array $consegne, string $dal, string $oggi, array $o): string
    {
        $h = fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $url = $o['url'];
        $url_ris = $o['url_risorsa'];
        $vede = $o['vede_nomi'] ?? static fn (array $r): bool => false;
        $url_pren = $o['url_prenotazione'] ?? null;
        $uid = (int)($o['uid'] ?? 0);
        $adesso = $this->orologio->adesso()->getTimestamp();
        $giorni = [];
        for ($i = 0; $i < 7; $i++) {
            $giorni[] = date('Y-m-d', strtotime("+$i days", (int) strtotime($dal)));
        }

        $out = '<div class="cal-ris-cond"><div class="cal-ris-cond-scroll"><table class="table table-bordered cal-ris-cond-tab mb-0"><thead><tr><th scope="col" class="cal-ris-cond-nome">Risorsa</th>';
        foreach ($giorni as $g) {
            $out .= '<th scope="col" class="text-center cal-ris-cond-giorno' . ($g === $oggi ? ' cal-ris-cond-oggi' : '') . '"><a class="text-reset text-decoration-none" href="' . $h($url(['vista' => 'giorno', 'data' => $g])) . '">'
                  . mb_substr(Costanti::GIORNI[(int)date('N', (int) strtotime($g))], 0, 3) . ' ' . date('d/m', (int) strtotime($g)) . '</a></th>';
        }
        $out .= '</tr></thead><tbody>';
        foreach ($risorse as $r) {
            $rid = (int)$r['id'];
            $col_r = Colori::valido($r['colore'] ?? '', '#e2e8f0');
            $vede_r = (bool) $vede($r);
            $out .= '<tr><th scope="row" class="cal-ris-cond-nome" style="border-left:5px solid ' . $h($col_r) . ';"><a class="text-reset text-decoration-none" href="' . $h($url_ris($rid, $giorni[0])) . '">' . $h($r['nome']) . '</a>'
                  . (!empty($r['capienza']) ? '<span class="d-block text-secondary cal-ris-posti">' . (int)$r['capienza'] . ' posti</span>' : '') . '</th>';
            foreach ($giorni as $g) {
                $gs = (int)date('N', (int) strtotime($g));
                $chiusure = $this->risorse->chiusureDelGiorno($rid, (int)$r['pagina_id'], $g);
                $intera = null;
                $a_ore = [];
                foreach ($chiusure as $c) {
                    if (Chiusure::giornoIntero($c)) {
                        $intera ??= Chiusure::motivo($c);
                    } else {
                        $a_ore[] = $c;
                    }
                }
                if (!(int)($r['attiva'] ?? 1)) {
                    $intera = 'Non prenotabile';
                }
                // un laboratorio a campioni non ha orari: non si segna «chiuso» perché senza fasce
                $aperta = self::aRichiesta($r) || ($this->risorse->orariEffettivi($r)[$gs] ?? []) !== [];
                $classe = $intera !== null ? ' cal-ris-cond-chiusa' : ($a_ore ? ' cal-ris-cond-strisce' : (!$aperta ? ' cal-ris-cond-nonaperta' : ''));
                $titolo_c = $intera !== null ? $intera : implode(' · ', array_map(fn ($c) => Chiusure::motivo($c) . ' (' . Chiusure::testoOre($c) . ')', $a_ore));
                $out .= '<td class="cal-ris-cond-cella' . $classe . ($g === $oggi ? ' cal-ris-cond-oggi-cella' : '') . '"' . ($titolo_c !== '' ? ' title="' . $h($titolo_c) . '"' : '') . '>';
                if ($intera !== null) {
                    $out .= '<span class="cal-ris-cond-motivo">' . $h($intera) . '</span>';
                } elseif ($a_ore) {
                    $out .= '<span class="cal-ris-cond-motivo">' . $h($titolo_c) . '</span>';
                } elseif (!$aperta) {
                    $out .= '<span class="visually-hidden">Chiusa: nessun orario di apertura</span>';
                }
                $d0 = (int) strtotime("$g 00:00:00");
                $d1 = (int) strtotime('+1 day', $d0);
                foreach ($pren[$rid] ?? [] as $p) {
                    $ini = max((int) strtotime($p['inizio']), $d0);
                    $fin = min((int) strtotime($p['fine']), $d1);
                    if ($fin <= $ini) {
                        continue;
                    }
                    [$tipo, $chi] = $this->chi($p, $vede_r, $uid, $adesso);
                    $ora = $ini === $d0 && $fin === $d1 ? 'tutto il giorno' : date('H:i', $ini) . '–' . ($fin === $d1 ? '24:00' : date('H:i', $fin));
                    $breve = $vede_r ? (trim((string)$p['cognome']) !== '' ? mb_convert_case(trim((string)$p['cognome']), MB_CASE_TITLE) : trim((string)$p['nome'])) : $chi;
                    $tit = $chi . ' · ' . $ora . ($vede_r && $p['motivo'] !== '' ? ' · ' . $p['motivo'] : '') . ($p['stato'] === 'da_approvare' ? ' (da approvare)' : '');
                    $dove = $vede_r && is_callable($url_pren) ? $url_pren($p, $r) : null;
                    $stile = 'background:' . $this->legenda($tipo)[1] . ';color:' . $this->legenda($tipo)[2] . ';';
                    $contenuto = '<span class="visually-hidden">' . $h($r['nome']) . ': </span>' . $h($ora . ' ' . $breve);
                    $out .= $dove !== null
                        ? '<a class="cal-ris-pren" href="' . $h($dove) . '" style="' . $stile . '" title="' . $h($tit) . '">' . $contenuto . '</a>'
                        : '<span class="cal-ris-pren" style="' . $stile . '" title="' . $h($tit) . '">' . $contenuto . '</span>';
                }
                foreach ($consegne[$rid] ?? [] as $q) {
                    if ((string) $q['consegna_stimata'] === $g) {
                        $out .= $this->consegna($q, $r, $o);
                    }
                }
                $out .= '</td>';
            }
            $out .= '</tr>';
        }

        return $out . '</tbody></table></div></div>';
    }

    /**
     * Giorno e settimana: per ogni giorno una griglia risorse × ore.
     *
     * @param list<array<string, mixed>> $risorse
     * @param array<int, list<array<string, mixed>>> $pren
     * @param array<int, list<array<string, mixed>>> $consegne richieste a campioni con la consegna nel periodo, per risorsa
     * @param array<string, mixed> $o
     */
    private function griglia(array $risorse, array $pren, array $consegne, string $dal, string $al, string $oggi, array $o): string
    {
        $h = fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $url = $o['url'];
        $url_ris = $o['url_risorsa'];
        $url_slot = $o['url_slot'] ?? null;
        $url_pren = $o['url_prenotazione'] ?? null;
        $vede = $o['vede_nomi'] ?? static fn (array $r): bool => false;
        $uid = (int)($o['uid'] ?? 0);
        $leg = Costanti::LEGENDA_CALENDARIO;
        $adesso = $this->orologio->adesso()->getTimestamp();
        $out = '';
        for ($t = (int) strtotime($dal); $t <= (int) strtotime($al); $t = (int) strtotime('+1 day', $t)) {
            $g = date('Y-m-d', $t);
            $gs = (int)date('N', $t);
            // Ore mostrate: dalla prima apertura all'ultima chiusura delle risorse in quel giorno (minimo 8–20)
            $min_h = 8;
            $max_h = 20;
            $tutte_a_richiesta = true;
            foreach ($risorse as $r) {
                if (self::aRichiesta($r)) {
                    continue;   // un laboratorio a campioni non ha ore: non allarga la griglia
                }
                $tutte_a_richiesta = false;
                foreach ($this->risorse->orariEffettivi($r)[$gs] ?? [] as [$da, $a]) {
                    $min_h = min($min_h, (int)substr($da, 0, 2));
                    $max_h = max($max_h, (int)ceil((strtotime("$g $a") - strtotime("$g 00:00:00")) / 3600));
                }
            }
            $t0 = strtotime("$g " . sprintf('%02d', $min_h) . ':00:00');
            $t1 = strtotime("$g 00:00:00") + $max_h * 3600;
            $span = max(1, $t1 - $t0);
            $pos = fn ($ts) => max(0, min(100, ($ts - $t0) / $span * 100));
            $out .= '<div class="cal-ris-giorno mb-3"><div class="cal-ris-riga cal-ris-testa"><div class="cal-ris-nome' . ($g === $oggi ? ' cal-ris-oggi' : '') . '">'
                  . '<a class="text-reset text-decoration-none" href="' . $h($url(['vista' => 'giorno', 'data' => $g])) . '">' . Costanti::GIORNI[$gs] . ', ' . date('d/m/Y', $t) . '</a></div><div class="cal-ris-ore">';
            for ($o_h = $min_h; !$tutte_a_richiesta && $o_h < $max_h; $o_h++) {
                $out .= '<span style="left:' . round($pos(strtotime("$g " . sprintf('%02d', $o_h) . ':00:00')), 3) . '%;">' . sprintf('%02d', $o_h) . ':00</span>';
            }
            $out .= '</div></div>';
            foreach ($risorse as $r) {
                $rid = (int)$r['id'];
                $vede_r = (bool) $vede($r);
                $col_r = Colori::valido($r['colore'] ?? '', '#e2e8f0');
                $out .= '<div class="cal-ris-riga"><div class="cal-ris-nome" style="border-left:5px solid ' . $h($col_r) . ';"><a class="text-reset text-decoration-none" href="' . $h($url_ris($rid, $g)) . '">' . $h($r['nome']) . '</a>'
                      . (!empty($r['capienza']) ? '<span class="d-block text-secondary cal-ris-posti">' . (int)$r['capienza'] . ' posti</span>' : '') . '</div>';
                if (self::aRichiesta($r)) {
                    // Su richiesta: niente ore né celle da prenotare, solo le consegne stimate di quel giorno
                    $out .= '<div class="cal-ris-surichiesta"><span class="cal-ris-sr-testo">Su richiesta</span>';
                    foreach ($consegne[$rid] ?? [] as $q) {
                        if ((string) $q['consegna_stimata'] === $g) {
                            $out .= $this->consegna($q, $r, $o);
                        }
                    }
                    $out .= '</div></div>';
                    continue;
                }
                $out .= '<div class="cal-ris-linea" data-href="' . $h($url_ris($rid, $g)) . '" title="Apri ' . $h($r['nome']) . '">';
                // Ore non prenotabili: fuori dagli orari, risorsa non attiva o chiusa per tutto il giorno (un solo blocco rosso col motivo);
                // le indisponibilità a ore sono blocchi rossi solo sulle ore chiuse, col motivo e le ore nel title
                $chiusure_g = $this->risorse->chiusureDelGiorno($rid, (int)$r['pagina_id'], $g);
                $intera = null;
                foreach ($chiusure_g as $cg) {
                    if (Chiusure::giornoIntero($cg)) {
                        $intera = Chiusure::motivo($cg);
                        break;
                    }
                }
                $chiusa = !(int)($r['attiva'] ?? 1) ? 'Non prenotabile' : $intera;
                $fasce = $this->risorse->orariEffettivi($r)[$gs] ?? [];
                if ($chiusa !== null || !$fasce) {
                    $out .= '<span class="cal-ris-blocco cal-ris-chiuso" style="left:0;width:100%;" title="' . $h($chiusa ?? 'Chiuso') . '">' . $h($chiusa ?? 'Chiuso') . '</span>';
                } else {
                    $cur = $t0;
                    foreach ($fasce as [$da, $a]) {
                        $ta = strtotime("$g $da");
                        if ($ta > $cur) {
                            $out .= '<span class="cal-ris-blocco cal-ris-chiuso" style="left:' . round($pos($cur), 3) . '%;width:' . round($pos($ta) - $pos($cur), 3) . '%;" aria-hidden="true"></span>';
                        }
                        $cur = max($cur, strtotime("$g $a"));
                    }
                    if ($cur < $t1) {
                        $out .= '<span class="cal-ris-blocco cal-ris-chiuso" style="left:' . round($pos($cur), 3) . '%;width:' . round(100 - $pos($cur), 3) . '%;" aria-hidden="true"></span>';
                    }
                    foreach ($chiusure_g as $cg) {
                        $ci = max((int) strtotime("$g " . $cg['dalle']), $t0);
                        $cf = min((int) strtotime("$g " . $cg['alle']), $t1);
                        if ($cf <= $ci) {
                            continue;
                        }
                        $tit_c = Chiusure::motivo($cg) . ' · ' . Chiusure::testoOre($cg);
                        $out .= '<span class="cal-ris-blocco cal-ris-chiuso cal-ris-chiuso-ore" style="left:' . round($pos($ci), 3) . '%;width:' . round($pos($cf) - $pos($ci), 3) . '%;" title="' . $h($tit_c) . '"><span class="visually-hidden">' . $h($r['nome'] . ': ' . $tit_c) . '</span></span>';
                    }
                    // Le ore libere sono collegamenti alla prenotazione di quella risorsa a quell'ora (solo per chi può prenotarla)
                    if (is_callable($url_slot) && $this->servizio !== null) {
                        foreach ($this->servizio->slot($r, $g) as $s) {
                            if ($s['stato'] !== 'libero') {
                                continue;
                            }
                            $dove = $url_slot($r, $s['inizio']);
                            if ($dove === null) {
                                continue;
                            }
                            $si = max((int) strtotime($s['inizio']), $t0);
                            $sf = min((int) strtotime($s['fine']), $t1);
                            if ($sf <= $si) {
                                continue;
                            }
                            $q = date('H:i', (int) strtotime($s['inizio'])) . '–' . date('H:i', (int) strtotime($s['fine']));
                            $out .= '<a class="cal-ris-cella" href="' . $h($dove) . '" style="left:' . round($pos($si), 3) . '%;width:' . round($pos($sf) - $pos($si), 3) . '%;" title="Prenota alle ' . $q . '">'
                                  . '<span class="visually-hidden">Prenota ' . $h($r['nome']) . ', ' . Costanti::GIORNI[$gs] . ' ' . date('d/m', $t) . ', ' . $q . '</span></a>';
                        }
                    }
                }
                foreach ($pren[$rid] ?? [] as $p) {
                    $pi = max(strtotime($p['inizio']), $t0);
                    $pf = min(strtotime($p['fine']), $t1);
                    if ($pf <= $pi || substr($p['inizio'], 0, 10) > $g || substr($p['fine'], 0, 10) < $g) {
                        continue;
                    }
                    [$tipo, $chi] = $this->chi($p, $vede_r, $uid, $adesso);
                    if ($vede_r) {
                        $chi = mb_strtoupper(trim($p['cognome'] . ' ' . $p['nome']));
                    }
                    $ora = substr($p['inizio'], 0, 10) === substr($p['fine'], 0, 10) ? date('H:i', strtotime($p['inizio'])) . '–' . date('H:i', strtotime($p['fine']))
                        : 'dal ' . date('d/m H:i', strtotime($p['inizio'])) . ' al ' . date('d/m H:i', strtotime($p['fine']));   // un viaggio di più giorni compare su ogni giorno che tocca
                    $tit = $chi . ' · ' . $ora . ($vede_r && $p['motivo'] !== '' ? ' · ' . $p['motivo'] : '') . ($p['stato'] === 'da_approvare' ? ' (da approvare)' : '');
                    $dove = $vede_r && is_callable($url_pren) ? $url_pren($p, $r) : null;
                    $stile = 'left:' . round($pos($pi), 3) . '%;width:' . round($pos($pf) - $pos($pi), 3) . '%;background:' . $leg[$tipo][1] . ';color:' . $leg[$tipo][2] . ';';
                    $contenuto = '<span class="visually-hidden">' . $h($r['nome']) . ': </span>' . $h($chi);
                    $out .= $dove !== null
                        ? '<a class="cal-ris-blocco cal-ris-pren-link" href="' . $h($dove) . '" style="' . $stile . '" title="' . $h($tit) . '">' . $contenuto . '</a>'
                        : '<span class="cal-ris-blocco" style="' . $stile . '" title="' . $h($tit) . '">' . $contenuto . '</span>';
                }
                $out .= '</div></div>';
            }
            $out .= '</div>';
        }

        return $out;
    }

    /** @param array<string, mixed> $risorsa */
    private static function aRichiesta(array $risorsa): bool
    {
        return (string) ($risorsa['modalita'] ?? 'orario') === 'richiesta';
    }

    /**
     * L'etichetta di una consegna stimata (richiesta a un laboratorio a campioni) nella cella del suo giorno: «Consegna · Rossi · 12 campioni» a chi vede i nomi
     * della risorsa, «Consegna prevista» agli altri; colore dello stato; collegamento alla scheda (opzione url_richiesta) per chi può vederla: chi gestisce la
     * risorsa e chi ha fatto la richiesta.
     *
     * @param array<string, mixed> $q richiesta (cognome, nome, numero_campioni, stato, utente_id, titolo, consegna_stimata)
     * @param array<string, mixed> $risorsa
     * @param array<string, mixed> $o le opzioni della vista
     */
    private function consegna(array $q, array $risorsa, array $o): string
    {
        $h = fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $vede = (bool) (($o['vede_nomi'] ?? static fn (array $r): bool => false)($risorsa));
        $uid = (int) ($o['uid'] ?? 0);
        $stato = (string) $q['stato'];
        $n = (int) $q['numero_campioni'];
        $breve = trim((string) $q['cognome']) !== '' ? mb_convert_case(trim((string) $q['cognome']), MB_CASE_TITLE) : trim((string) $q['nome']);
        $testo = $vede ? 'Consegna · ' . $breve . ' · ' . $n . ($n === 1 ? ' campione' : ' campioni') : 'Consegna prevista';
        $tit = ($vede ? trim((string) $q['nome'] . ' ' . (string) $q['cognome']) . ' · ' . $q['titolo'] . ' · ' : '') . StatiRichiesta::etichetta($stato) . ' · consegna stimata il ' . date('d/m/Y', (int) strtotime((string) $q['consegna_stimata']));
        $stile = 'background:' . StatiRichiesta::colore($stato) . ';color:#fff;';
        $contenuto = '<span class="visually-hidden">' . $h($risorsa['nome'] ?? '') . ': </span>' . $h($testo);
        $url = $o['url_richiesta'] ?? null;
        $puoAprire = is_callable($url) && ($vede || ($uid > 0 && $uid === (int) $q['utente_id']));

        return $puoAprire
            ? '<a class="cal-ris-pren cal-ris-consegna" href="' . $h($url($q, $risorsa)) . '" style="' . $stile . '" title="' . $h($tit) . '">' . $contenuto . '</a>'
            : '<span class="cal-ris-pren cal-ris-consegna" style="' . $stile . '" title="' . $h($tit) . '">' . $contenuto . '</span>';
    }

    /**
     * Il tipo di colore (chiave della legenda) e il testo di una prenotazione per chi guarda: con i nomi visibili il nome (cognome e nome),
     * altrimenti «La tua prenotazione», «In sospeso» o «Prenotato».
     *
     * @param array<string, mixed> $p
     * @return array{0: string, 1: string}
     */
    private function chi(array $p, bool $vedeNomi, int $uid, int $adesso): array
    {
        $mia = $uid > 0 && (int)$p['utente_id'] === $uid;
        $tipo = strtotime($p['fine']) < $adesso ? 'passato' : ($mia ? 'mia' : ($p['stato'] === 'da_approvare' ? 'sospesa' : 'occupato'));
        $chi = $vedeNomi ? trim($p['cognome'] . ' ' . $p['nome']) : ($mia ? 'La tua prenotazione' : ($p['stato'] === 'da_approvare' ? 'In sospeso' : 'Prenotato'));

        return [$tipo, $chi];
    }

    /** @return array{0: string, 1: string, 2: string} nome, sfondo e testo del colore della legenda */
    private function legenda(string $tipo): array
    {
        return Costanti::LEGENDA_CALENDARIO[$tipo];
    }

    /** Stile della vista a calendario (una volta per pagina). */
    public function css(): string
    {
        return '<style>
.cal-ris { min-width:0; max-width:100%; }
.cal-ris-leg { display:inline-block; padding:4px 14px; border-radius:6px; border:1px solid #cbd5e1; font-size:.8rem; font-weight:600; }
.cal-ris-aree { max-width:360px; }
.cal-ris-cap { width:110px; }
.cal-ris-posti { font-size:.7rem; }
.cal-ris-giorno { border:1px solid #cbd5e1; border-radius:8px; overflow:hidden; background:#fff; }
.cal-ris-riga { display:grid; grid-template-columns: 200px 1fr; border-top:1px solid #e2e8f0; min-height:42px; }
.cal-ris-testa { border-top:0; background:#e2e8f0; min-height:34px; }
.cal-ris-testa .cal-ris-nome { background:#4f8fd6; color:#fff; font-weight:700; }
.cal-ris-nome { color:#0f172a; padding:6px 10px; font-size:.82rem; background:#f8fafc; border-right:1px solid #cbd5e1; line-height:1.2; display:flex; flex-direction:column; justify-content:center; }
.cal-ris-nome.cal-ris-oggi { background:#1e3a8a; }
.cal-ris-ore { position:relative; }
.cal-ris-ore span { position:absolute; top:8px; font-size:.72rem; color:#334155; padding-left:3px; border-left:1px solid #94a3b8; height:100%; }
.cal-ris-linea { position:relative; cursor:pointer; background-image: repeating-linear-gradient(90deg, transparent 0, transparent calc(100%/12 - 1px), #e2e8f0 calc(100%/12 - 1px), #e2e8f0 calc(100%/12)); }
.cal-ris-linea:hover { background-color:#f0f9ff; }
.cal-ris-blocco { position:absolute; top:3px; bottom:3px; border-radius:4px; font-size:.72rem; font-weight:600; padding:2px 6px; overflow:hidden; white-space:nowrap; text-overflow:ellipsis; }
.cal-ris-pren-link { text-decoration:none; }
.cal-ris-pren-link:hover, .cal-ris-pren-link:focus-visible { outline:2px solid #0f172a; }
.cal-ris-chiuso { background:#dc2626; color:#fff; opacity:.85; top:0; bottom:0; border-radius:0; }
.cal-ris-cella { position:absolute; top:0; bottom:0; display:block; }
.cal-ris-cella:hover, .cal-ris-cella:focus-visible { background:rgba(22,163,74,.22); outline:2px solid #16a34a; outline-offset:-2px; }
.cal-ris-mese td { height:86px; vertical-align:top; width:14.28%; }
.cal-ris-mese td.cal-ris-oggi { background:#eff6ff; }
.cal-ris-cond-scroll { position:relative; overflow-x:auto; max-width:100%; border:1px solid #cbd5e1; border-radius:8px; background:#fff; }
.cal-ris-cond-tab { min-width:860px; table-layout:fixed; margin:0; color:#0f172a; --bs-table-color:#0f172a; --bs-table-bg:transparent; --bs-table-border-color:#cbd5e1; }
.cal-ris-cond-tab > :not(caption) > * > * { padding:0; }
.cal-ris-cond-tab tbody th.cal-ris-cond-nome { color:#0f172a; }
.cal-ris-cond-nome { width:170px; position:sticky; left:0; z-index:1; background:#f8fafc; padding:6px 10px !important; font-size:.82rem; font-weight:600; line-height:1.2; }
.cal-ris-cond-tab thead th { background:#4f8fd6; color:#fff; font-size:.8rem; padding:6px 4px !important; text-align:center; }
.cal-ris-cond-tab thead th.cal-ris-cond-oggi { background:#1e3a8a; }
.cal-ris-cond-cella { vertical-align:top; height:64px; padding:3px !important; font-size:.72rem; overflow:hidden; }
.cal-ris-cond-oggi-cella { box-shadow: inset 0 0 0 2px #1e3a8a; }
.cal-ris-cond-chiusa { background:#dc2626; color:#fff; }
.cal-ris-cond-strisce { background-image:repeating-linear-gradient(45deg, rgba(220,38,38,.55) 0 8px, rgba(220,38,38,.12) 8px 16px); }
.cal-ris-cond-nonaperta { background:#f1f5f9; }
.cal-ris-cond-motivo { display:block; font-weight:600; margin-bottom:3px; }
.cal-ris-cond-strisce .cal-ris-cond-motivo { color:#7f1d1d; }
.cal-ris-pren { display:block; border-radius:4px; padding:2px 6px; margin-bottom:3px; font-weight:600; line-height:1.2; text-decoration:none; overflow-wrap:anywhere; }
a.cal-ris-pren:hover, a.cal-ris-pren:focus-visible { outline:2px solid #0f172a; }
.cal-ris-surichiesta { display:flex; flex-wrap:wrap; align-items:center; gap:4px 8px; padding:6px 10px; background:#f8fafc; }
.cal-ris-surichiesta .cal-ris-pren { margin-bottom:0; }
.cal-ris-sr-testo { font-size:.78rem; font-style:italic; color:#475569; }
.cal-ris-mese .cal-ris-pren { font-size:.68rem; margin-top:3px; margin-bottom:0; }
.cal-ris-barra > div { flex-wrap:wrap; justify-content:center; }
html[data-tema="scuro"] .cal-ris-barra .btn-outline-dark, html[data-bs-theme="dark"] .cal-ris-barra .btn-outline-dark { color:#e2e8f0; border-color:#64748b; }
html[data-tema="scuro"] .cal-ris-barra .btn-dark, html[data-bs-theme="dark"] .cal-ris-barra .btn-dark { background:#334155; border-color:#94a3b8; color:#fff; }
@media (max-width: 767.98px) { .cal-ris-riga { grid-template-columns: 110px 1fr; } .cal-ris-ore span:nth-child(odd) { display:none; } .cal-ris-cond-nome { width:120px; } .cal-ris-barra .btn-group .btn { padding-left:.55rem; padding-right:.55rem; } }
@media print { .cal-ris-barra, .cal-ris-aree, .cal-ris-filtri, nav, header, footer, #sidebar, .navbar { display:none !important; } .cal-ris-giorno { break-inside:avoid; } }
</style>
<script nonce="' . csp_nonce() . '">
document.addEventListener("click", function (e) {
    var l = e.target.closest(".cal-ris-linea"); if (!l || e.target.closest("a")) return;
    if (l.dataset.href) location.href = l.dataset.href;
});
</script>';
    }
}
