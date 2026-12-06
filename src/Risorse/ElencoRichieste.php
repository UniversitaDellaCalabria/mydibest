<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Infrastructure\Documenti\TabellaEsportabile;

/**
 * «Richieste ai laboratori» del pannello (admin/prenotazioni_risorse.php, scheda «Richieste»): l'elenco di tutte le richieste a campioni di UN'area, con i
 * filtri (stato, laboratorio, periodo di invio, testo su titolo, richiedente, email e codice) e la stessa tabella da scaricare in Excel, PDF e CSV
 * (TabellaEsportabile, come gli altri elenchi del pannello). L'area è sempre quella della pagina: il filtro «laboratorio» di un'altra area non vale e la
 * query è comunque ristretta all'area, quindi nessun dato di un'altra area arriva né sullo schermo né nel file.
 *
 * Le colonne del file: codice, inviata il, richiedente, email, laboratorio, titolo, campioni, servizi (R8: «Nome ×quantità; …»), stato, consegna stimata, presa in carico da, chiusa il, poi UNA
 * COLONNA PER OGNI CAMPO PERSONALIZZATO (l'etichetta come intestazione): quelli che i laboratori a richiesta dell'area hanno oggi nel modulo (o il solo
 * laboratorio filtrato) e, in coda, quelli che compaiono solo nelle risposte già date (un campo tolto dopo). Chi può vedere la pagina lo decide il pannello
 * (gestore dell'area), non questa classe.
 */
final class ElencoRichieste
{
    public function __construct(
        private readonly RichiestaRisorsaRepository $richieste,
        private readonly RisorsaRepository $risorse,
        private readonly ServizioCampiRisorsa $campi,
        private readonly ServiziRisorsaRepository $servizi,
    ) {
    }

    /** @return list<array{id: int, nome: string}> i laboratori a richiesta dell'area; vuoto = la scheda «Richieste» non compare */
    public function laboratori(int $paginaId): array
    {
        return $this->richieste->risorseARichiesta($paginaId);
    }

    /**
     * I filtri dal modulo (GET), puliti: stato (uno di StatiRichiesta::STATI o vuoto), risorsa (solo di quest'area, a richiesta; altrimenti 0), dal e al
     * (date vere o vuote), q (al massimo 80 caratteri).
     *
     * @param array<string, mixed> $get
     * @return array{stato: string, risorsa: int, dal: string, al: string, q: string}
     */
    public function filtri(int $paginaId, array $get): array
    {
        $stato = is_string($get['stato'] ?? null) && isset(StatiRichiesta::STATI[$get['stato']]) ? $get['stato'] : '';
        $risorsa = (int) ($get['risorsa'] ?? 0);
        if (!in_array($risorsa, array_column($this->laboratori($paginaId), 'id'), true)) {
            $risorsa = 0;
        }
        $data = static fn (mixed $v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false && date('Y-m-d', (int) strtotime($v)) === $v ? $v : '';
        $q = is_string($get['q'] ?? null) ? mb_substr(trim($get['q']), 0, 80) : '';

        return ['stato' => $stato, 'risorsa' => $risorsa, 'dal' => $data($get['dal'] ?? ''), 'al' => $data($get['al'] ?? ''), 'q' => $q];
    }

    /**
     * Le richieste dell'area che passano i filtri, le più recenti prima.
     *
     * @param array{stato: string, risorsa: int, dal: string, al: string, q: string} $filtri
     * @return list<array<string, string|null>>
     */
    public function righe(int $paginaId, array $filtri): array
    {
        return $this->richieste->elenco([
            'pagina_id' => $paginaId, 'risorsa_id' => $filtri['risorsa'], 'stati' => $filtri['stato'] !== '' ? [$filtri['stato']] : [],
            'dal' => $filtri['dal'], 'al' => $filtri['al'], 'q' => $filtri['q'],
        ]);
    }

    /**
     * Le righe dell'elenco a schermo, già pronte per il modello (date e testi leggibili, link alla scheda, quanti messaggi ha la richiesta, risposte ai campi personalizzati).
     *
     * @param list<array<string, string|null>> $righe quelle di righe()
     * @param string $schedaBase l'indirizzo della scheda senza il codice, secondo da dove si guarda (per esempio «../richiesta_risorsa.php?c=» dal pannello)
     * @return list<array<string, mixed>>
     */
    public function voci(array $righe, string $schedaBase, string $oggi): array
    {
        $data = static fn (?string $d): string => $d !== null && $d !== '' && strtotime($d) !== false ? date('d/m/Y', (int) strtotime($d)) : '';
        $ids = array_map(static fn (array $q): int => (int) $q['id'], $righe);
        $scelte = $this->servizi->scelteDelleR($ids);
        $messaggi = $this->richieste->quantiMessaggi($ids);   // R13: il numero sul pulsante «Messaggi», una query per tutto l'elenco
        $out = [];
        foreach ($righe as $q) {
            $stato = (string) $q['stato'];
            $consegna = (string) ($q['consegna_stimata'] ?? '');
            $out[] = [
                'codice' => (string) $q['codice'], 'url' => $schedaBase . urlencode((string) $q['codice']), 'messaggi' => $messaggi[(int) $q['id']] ?? 0, 'inviata' => $data($q['creata_il']), 'chi' => trim($q['nome'] . ' ' . $q['cognome']), 'email' => (string) $q['email'],
                'laboratorio' => (string) $q['risorsa_nome'], 'titolo' => (string) $q['titolo'], 'campioni' => (int) $q['numero_campioni'], 'servizi' => ServizioServiziRisorsa::testo($scelte[(int) $q['id']] ?? []), 'stato' => StatiRichiesta::etichetta($stato),
                'classeStato' => StatiRichiesta::classeBadge($stato), 'consegna' => $data($consegna), 'presoDa' => (string) ($q['preso_da'] ?? ''), 'chiusa' => $data($q['chiusa_il'] ?? null),
                'ritardo' => $consegna !== '' && $consegna < $oggi && in_array($stato, ['presa_in_carico', 'in_lavorazione'], true) ? 1 : 0,
                'risposte' => array_map(static fn (array $c): array => ['domanda' => $c[0], 'risposta' => $c[1]], ServizioCampiRisorsa::coppie($q['valori_json'] ?? null)),
            ];
        }

        return $out;
    }

    /**
     * La tabella da scaricare (le stesse righe dell'elenco, con una colonna per ogni campo personalizzato).
     *
     * @param array{stato: string, risorsa: int, dal: string, al: string, q: string} $filtri
     */
    public function tabella(int $paginaId, array $filtri, string $titoloArea): TabellaEsportabile
    {
        $righe = $this->righe($paginaId, $filtri);

        // Le colonne dei campi: prima quelli di oggi (nell'ordine del modulo), poi quelli che esistono solo nelle risposte
        $colonne = [];
        foreach ($this->risorse->dellArea($paginaId) as $r) {
            if (($r['modalita'] ?? 'orario') !== 'richiesta' || ($filtri['risorsa'] > 0 && (int) $r['id'] !== $filtri['risorsa'])) {
                continue;
            }
            foreach ($this->campi->campi($r) as $c) {
                if ((string) $c['tipo'] !== 'info' && trim((string) $c['etichetta']) !== '') {
                    $colonne[trim((string) $c['etichetta'])] = true;
                }
            }
        }
        $risposte = [];
        foreach ($righe as $i => $q) {
            foreach (ServizioCampiRisorsa::coppie($q['valori_json'] ?? null) as [$domanda, $valore]) {
                $colonne[trim($domanda)] = true;
                $risposte[$i][trim($domanda)] = $valore;
            }
        }
        $colonne = array_map('strval', array_keys($colonne));   // un'etichetta fatta di sole cifre è una chiave intera

        $data = static fn (?string $d): string => $d !== null && $d !== '' && strtotime($d) !== false ? date('d/m/Y', (int) strtotime($d)) : '';
        $scelte = $this->servizi->scelteDelleR(array_map(static fn (array $q): int => (int) $q['id'], $righe));
        $dati = [];
        foreach ($righe as $i => $q) {
            $dati[] = array_merge(
                [
                    $q['codice'], $data($q['creata_il']), trim($q['nome'] . ' ' . $q['cognome']), $q['email'], $q['risorsa_nome'], $q['titolo'], (int) $q['numero_campioni'], ServizioServiziRisorsa::testo($scelte[(int) $q['id']] ?? []),
                    StatiRichiesta::etichetta((string) $q['stato']), $data($q['consegna_stimata']), $q['preso_da'], $data($q['chiusa_il']),
                ],
                array_map(static fn (string $c): string => (string) ($risposte[$i][$c] ?? ''), $colonne)
            );
        }

        return new TabellaEsportabile(
            'Richieste: ' . $titoloArea,
            array_merge(['Codice', 'Inviata il', 'Richiedente', 'Email', 'Laboratorio', 'Titolo', 'Campioni', 'Servizi', 'Stato', 'Consegna stimata', 'Presa in carico da', 'Chiusa il'], $colonne),
            $dati,
            'Stampato il ' . date('d/m/Y')
        );
    }
}
