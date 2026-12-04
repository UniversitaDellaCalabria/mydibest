<?php

declare(strict_types=1);

namespace App\Auth\Abilitazioni;

use App\Auth\UtenteRepository;
use App\Uffici\ServizioUffici;

/**
 * Chi gestisce cosa, per tutti insieme: la stessa forma di ServizioGestori::leggi() per ogni account che ha qualcosa, ma con una lettura sola di
 * perimetri, aree e attività (leggi() le rilegge a ogni persona). Qui stanno anche le parole con cui una scelta si racconta.
 */
final class ElencoGestori
{
    public function __construct(
        private AbilitazioniRepository $repo,
        private UtenteRepository $utenti,
        private ServizioUffici $uffici,
        private ModuliAree $moduli,
    ) {
    }

    /**
     * Le aree che si possono assegnare, nell'ordine del portale, con il loro modulo e le attività (le attive prima, poi le archiviate).
     *
     * @return array<int, array{titolo: string, modulo: string, attivita: array<int, array{titolo: string, tipo: string, archiviata: bool}>}>
     */
    public function aree(): array
    {
        $righe = $this->repo->tutteLeAree();
        usort($righe, static fn (array $a, array $b): int => [(int) ($a['ordine'] ?? 0), (string) $a['titolo']] <=> [(int) ($b['ordine'] ?? 0), (string) $b['titolo']]);
        $out = [];
        foreach ($righe as $a) {
            $out[(int) $a['id']] = ['titolo' => (string) $a['titolo'], 'modulo' => $this->moduli->moduloDiArea($a), 'attivita' => []];
        }
        foreach ($this->repo->tutteLeAttivitaConTitolo() as $e) {
            if (isset($out[(int) $e['pagina_id']])) {
                $out[(int) $e['pagina_id']]['attivita'][(int) $e['id']] = ['titolo' => (string) $e['titolo'], 'tipo' => $e['tipo'] === 'progetto' ? 'progetto' : 'evento', 'archiviata' => (int) $e['archiviato'] === 1];
            }
        }

        return $out;
    }

    /** @return array<int, array{moduli: list<string>, funzioni: list<string>, aree: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>}> per id utente */
    public function tutti(): array
    {
        $interi = [];
        $tipiArea = [];
        foreach ($this->repo->tuttiIPerimetri() as $a) {
            if ($a['pagina_id'] === 0) {
                $interi[$a['utente_id']][$a['tipo']] = true;
            } elseif (in_array($a['tipo'], ['progetti', 'eventi'], true)) {
                $tipiArea[$a['utente_id']][$a['pagina_id']][] = $a['tipo'];
            }
        }
        $aree = [];
        foreach ($tipiArea as $uid => $perArea) {
            foreach ($perArea as $paginaId => $tipi) {
                $aree[$uid][$paginaId]['tipi'] = $tipi;
            }
        }
        foreach ($this->repo->tutteLeAree() as $a) {
            foreach (IdsGestori::daCampi($a['gestore_utente_id'] ?? 0, $a['gestori_utenti_ids'] ?? '', $a['permessi_gestori_json'] ?? '') as $uid) {
                $aree[$uid][(int) $a['id']]['tutta'] = true;
            }
        }
        foreach ($this->repo->tutteLeAttivitaConTitolo() as $e) {
            foreach (IdsGestori::daCampi(0, $e['gestori_utenti_ids'], $e['permessi_gestori_json']) as $uid) {
                $aree[$uid][(int) $e['pagina_id']]['attivita'][] = (int) $e['id'];
            }
        }
        $esistenti = array_fill_keys(array_map(static fn (array $a): int => (int) $a['id'], $this->repo->tutteLeAree()), true);
        $diUfficio = $this->daUffici();

        $out = [];
        $ids = array_unique(array_merge(array_keys($interi), array_keys($aree), array_keys($diUfficio)));
        foreach (array_keys($this->utenti->perIds(array_values($ids))) as $uid) {
            $mio = ['moduli' => [], 'funzioni' => [], 'aree' => []];
            foreach (CatalogoFunzioni::moduli() as $chiave => $modulo) {
                foreach ([$modulo['tipo'], ...$modulo['anche']] as $tipo) {
                    if (isset($interi[$uid][$tipo])) {
                        $mio['moduli'][] = $chiave;
                        break;
                    }
                }
                foreach ($modulo['funzioni'] as $funzione => $dati) {
                    if ($dati['ufficio'] === null ? isset($interi[$uid][$funzione]) : isset($diUfficio[$uid][$funzione])) {
                        $mio['funzioni'][] = $funzione;
                    }
                }
            }
            foreach ($aree[$uid] ?? [] as $paginaId => $a) {
                if (!isset($esistenti[$paginaId])) {
                    continue;
                }
                $attivita = array_values(array_unique($a['attivita'] ?? []));
                sort($attivita);
                $mio['aree'][$paginaId] = ['tutta' => !empty($a['tutta']), 'tipi' => array_values(array_intersect(['progetti', 'eventi'], $a['tipi'] ?? [])), 'attivita' => $attivita];
            }
            ksort($mio['aree']);
            if ($mio !== ['moduli' => [], 'funzioni' => [], 'aree' => []]) {
                $out[$uid] = $mio;
            }
        }

        return $out;
    }

    /**
     * Le funzionalità che arrivano da un ufficio fisso, riportate sugli account (collegamento all'anagrafe o email verificata).
     *
     * @return array<int, array<string, true>> utente => funzione => true
     */
    private function daUffici(): array
    {
        $out = [];
        foreach (CatalogoFunzioni::funzioni() as $funzione => $dati) {
            $ufficio = $dati['ufficio'] === null ? null : $this->uffici->perChiave($dati['ufficio']);
            if ($ufficio === null) {
                continue;
            }
            $persone = [];
            $email = [];
            foreach ($this->uffici->persone((int) $ufficio['id']) as $r) {
                $persone[(string) $r['persona_id']] = true;
                $email[strtolower(trim((string) $r['email']))] = true;
            }
            unset($persone[''], $email['']);
            foreach ($this->utenti->conPersonaOEmail(array_map('strval', array_keys($persone)), array_map('strval', array_keys($email))) as $u) {
                if (isset($persone[(string) ($u['persona_id'] ?? '')]) || isset($email[(string) UtenteRepository::emailVerificata($u)])) {
                    $out[(int) $u['id']][$funzione] = true;
                }
            }
        }

        return $out;
    }

    /**
     * La scelta in parole, per intero (registro, elenco di chi è in attesa).
     *
     * @param array{moduli: list<string>, funzioni: list<string>, aree: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>} $scelta
     * @param array<int, string> $titoliAree
     * @param array<string, array<string, mixed>> $moduliPortale MODULI_PORTALE (i nomi dei moduli)
     */
    public static function testo(array $scelta, array $titoliAree, array $moduliPortale): string
    {
        $parti = [];
        foreach ($scelta['moduli'] as $m) {
            $parti[] = 'tutto il modulo ' . ($moduliPortale[$m]['nome'] ?? $m);
        }
        $funzioni = CatalogoFunzioni::funzioni();
        foreach ($scelta['funzioni'] as $f) {
            $parti[] = $funzioni[$f]['nome'] ?? $f;
        }
        foreach ($scelta['aree'] as $paginaId => $area) {
            $parti[] = self::testoArea($titoliAree[$paginaId] ?? "area $paginaId", $area);
        }

        return $parti ? implode('; ', $parti) : 'niente';
    }

    /** @param array{tutta: bool, tipi: list<string>, attivita: list<int>} $area */
    public static function testoArea(string $titolo, array $area): string
    {
        $parti = [];
        if ($area['tutta']) {
            $parti[] = 'tutta';
        } else {
            foreach ($area['tipi'] as $t) {
                $parti[] = $t === 'progetti' ? 'tutti i progetti' : 'tutti gli eventi';
            }
            if ($area['attivita']) {
                $parti[] = count($area['attivita']) . ' attività';
            }
        }

        return "«{$titolo}»: " . ($parti ? implode(', ', $parti) : 'niente');
    }
}
