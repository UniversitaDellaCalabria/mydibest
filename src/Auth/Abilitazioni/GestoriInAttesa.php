<?php

declare(strict_types=1);

namespace App\Auth\Abilitazioni;

use App\Uffici\ServizioUffici;

/**
 * «Chi gestisce cosa» di chi non ha ancora un account: la stessa scelta di ServizioGestori, scritta in abilitazioni_attesa (si attiva al primo accesso
 * con quell'email). Le funzionalità di un ufficio fisso non aspettano: la persona entra nell'ufficio subito.
 * Si riscrivono tutte insieme le righe di quella email; quelle che la schermata non mostra (tipi sconosciuti, aree che non ci sono più) restano.
 */
final class GestoriInAttesa
{
    /** Quanto è larga abilitazioni_attesa.eventi_ids (schema di oggi). */
    private const LARGHEZZA_ATTIVITA = 500;
    private const VUOTA = ['moduli' => [], 'funzioni' => [], 'aree' => []];

    public function __construct(
        private AbilitazioniAttesaRepository $attesa,
        private AbilitazioniRepository $repo,
        private ServizioUffici $uffici,
    ) {
    }

    /**
     * Chi aspetta il primo accesso, una voce per email.
     *
     * @return list<array{id: int, email: string, persona_id: string, nome: string, scelta: array{moduli: list<string>, funzioni: list<string>, aree: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>}}>
     */
    public function elenco(): array
    {
        $per = [];
        foreach ($this->attesa->tutte() as $r) {
            $per[strtolower((string) $r['email'])][] = $r;
        }
        $out = [];
        foreach ($per as $email => $righe) {
            $scelta = $this->daRighe($righe);
            if ($scelta === self::VUOTA) {
                continue;
            }
            $ultima = $righe[count($righe) - 1];
            $out[] = ['id' => (int) $ultima['id'], 'email' => (string) $email, 'persona_id' => (string) ($ultima['persona_id'] ?? ''),
                'nome' => trim((string) ($ultima['nominativo'] ?? '')) ?: (string) $email, 'scelta' => $scelta];
        }
        usort($out, static fn (array $a, array $b): int => strcasecmp($a['nome'], $b['nome']));

        return $out;
    }

    /** @return array{id: int, email: string, persona_id: string, nome: string}|null la persona di quella riga */
    public function perRiga(int $id): ?array
    {
        foreach ($this->attesa->tutte() as $r) {
            if ((int) $r['id'] === $id) {
                return ['id' => $id, 'email' => strtolower((string) $r['email']), 'persona_id' => (string) ($r['persona_id'] ?? ''),
                    'nome' => trim((string) ($r['nominativo'] ?? '')) ?: (string) $r['email']];
            }
        }

        return null;
    }

    /** @return array{moduli: list<string>, funzioni: list<string>, aree: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>} come ServizioGestori::leggi() */
    public function leggi(string $email, string $personaId): array
    {
        $scelta = $this->daRighe($this->attesa->diEmail($email));
        foreach (CatalogoFunzioni::funzioni() as $funzione => $dati) {
            if ($dati['ufficio'] !== null && $this->righeUfficio($dati['ufficio'], $email, $personaId) !== []) {
                $scelta['funzioni'][] = $funzione;
            }
        }

        return $scelta;
    }

    /**
     * @param array{moduli?: list<string>, funzioni?: list<string>, aree?: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>} $scelta
     *        un'area assente resta com'è, un'area presente e vuota si toglie
     * @return list<string> avvisi da mostrare
     */
    public function salva(string $email, string $personaId, string $nome, array $scelta, int $da): array
    {
        $email = strtolower(trim($email));
        $prima = $this->leggi($email, $personaId);
        $avvisi = [];
        $moduli = $scelta['moduli'] ?? $prima['moduli'];
        $funzioni = $scelta['funzioni'] ?? $prima['funzioni'];
        $aree = ($scelta['aree'] ?? []) + $prima['aree'];

        foreach (CatalogoFunzioni::funzioni() as $funzione => $dati) {
            if ($dati['ufficio'] === null) {
                continue;
            }
            $vuole = in_array($funzione, $funzioni, true);
            if ($vuole === in_array($funzione, $prima['funzioni'], true)) {
                continue;
            }
            if (!$vuole) {
                foreach ($this->righeUfficio($dati['ufficio'], $email, $personaId) as $riga) {
                    $this->uffici->togliPersona($riga);
                }
                continue;
            }
            $ufficio = $this->uffici->perChiave($dati['ufficio']);
            $errore = $ufficio === null ? "l'ufficio che serve non c'è (vedi «Uffici e persone»)."
                : ($personaId === '' ? "la persona non è scelta dall'anagrafe di Ateneo." : $this->uffici->aggiungiDaAnagrafe((int) $ufficio['id'], $personaId));
            if ($errore !== null) {
                $avvisi[] = "«{$dati['nome']}» non assegnata: {$errore}";
            }
        }

        $esistenti = array_fill_keys(array_map(static fn (array $a): int => (int) $a['id'], $this->repo->tutteLeAree()), true);
        $conosciuti = $this->conosciuti();
        foreach ($this->attesa->diEmail($email) as $r) {
            $paginaId = (int) $r['pagina_id'];
            if (isset($conosciuti[(string) $r['ambito']]) && ($paginaId === 0 || isset($esistenti[$paginaId]))) {
                $this->attesa->elimina((int) $r['id']);
            }
        }

        $scrivi = function (string $ambito, int $paginaId, string $attivita = '') use ($email, $personaId, $nome, $da): void {
            $this->attesa->inserisci($email, $personaId !== '' ? $personaId : null, $nome, $paginaId, $attivita, $da, $ambito);
        };
        foreach (CatalogoFunzioni::moduli() as $chiave => $modulo) {
            if (in_array($chiave, $moduli, true)) {
                $scrivi($modulo['tipo'], 0);
            }
        }
        foreach (CatalogoFunzioni::funzioni() as $funzione => $dati) {
            if ($dati['ufficio'] === null && in_array($funzione, $funzioni, true)) {
                $scrivi($funzione, 0);
            }
        }
        foreach ($aree as $paginaId => $area) {
            if (!isset($esistenti[(int) $paginaId])) {
                continue;
            }
            // «tutta l'area» per prima: all'attivazione, assegnandola si tolgono le attività già scritte
            if ($area['tutta']) {
                $scrivi('area', (int) $paginaId);
            }
            foreach ($area['tipi'] as $tipo) {
                $scrivi($tipo, (int) $paginaId);
            }
            $gruppo = '';
            foreach ($area['attivita'] as $id) {
                if ($gruppo !== '' && strlen($gruppo) + strlen(",$id") > self::LARGHEZZA_ATTIVITA) {
                    $scrivi('attivita', (int) $paginaId, $gruppo);
                    $gruppo = '';
                }
                $gruppo .= ($gruppo === '' ? '' : ',') . $id;
            }
            if ($gruppo !== '') {
                $scrivi('attivita', (int) $paginaId, $gruppo);
            }
        }

        return $avvisi;
    }

    /** Toglie tutto ciò che quella email ha in attesa (le persone già inserite negli uffici ci restano). */
    public function annulla(string $email): void
    {
        $conosciuti = $this->conosciuti();
        foreach ($this->attesa->diEmail($email) as $r) {
            if (isset($conosciuti[(string) $r['ambito']])) {
                $this->attesa->elimina((int) $r['id']);
            }
        }
    }

    /** @return array<string, true> i valori di «ambito» che questa schermata sa leggere e riscrivere */
    private function conosciuti(): array
    {
        $out = ['area' => true, 'attivita' => true, 'progetti' => true, 'eventi' => true];
        foreach (CatalogoFunzioni::moduli() as $modulo) {
            foreach ([$modulo['tipo'], ...$modulo['anche']] as $tipo) {
                $out[$tipo] = true;
            }
            foreach ($modulo['funzioni'] as $funzione => $dati) {
                if ($dati['ufficio'] === null) {
                    $out[$funzione] = true;
                }
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $righe
     * @return array{moduli: list<string>, funzioni: list<string>, aree: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>}
     */
    private function daRighe(array $righe): array
    {
        $interi = [];
        $aree = [];
        foreach ($righe as $r) {
            $ambito = (string) ($r['ambito'] ?? 'area');
            $paginaId = (int) $r['pagina_id'];
            $ids = array_values(array_filter(array_map('intval', explode(',', (string) $r['eventi_ids']))));
            if (in_array($ambito, ['area', 'attivita', 'progetti', 'eventi'], true)) {
                if ($paginaId <= 0) {
                    continue;
                }
                $aree[$paginaId] ??= ['tutta' => false, 'tipi' => [], 'attivita' => []];
                if ($ambito === 'progetti' || $ambito === 'eventi') {
                    $aree[$paginaId]['tipi'][] = $ambito;
                } elseif ($ids) {
                    $aree[$paginaId]['attivita'] = array_merge($aree[$paginaId]['attivita'], $ids);
                } elseif ($ambito === 'area') {
                    $aree[$paginaId]['tutta'] = true;
                }
            } else {
                $interi[$ambito] = true;
            }
        }
        $out = self::VUOTA;
        foreach (CatalogoFunzioni::moduli() as $chiave => $modulo) {
            foreach ([$modulo['tipo'], ...$modulo['anche']] as $tipo) {
                if (isset($interi[$tipo])) {
                    $out['moduli'][] = $chiave;
                    break;
                }
            }
            foreach ($modulo['funzioni'] as $funzione => $dati) {
                if ($dati['ufficio'] === null && isset($interi[$funzione])) {
                    $out['funzioni'][] = $funzione;
                }
            }
        }
        ksort($aree);
        foreach ($aree as $paginaId => $a) {
            $attivita = array_values(array_unique($a['attivita']));
            sort($attivita);
            $a = ['tutta' => $a['tutta'], 'tipi' => array_values(array_intersect(['progetti', 'eventi'], $a['tipi'])), 'attivita' => $attivita];
            if ($a['tutta'] || $a['tipi'] || $a['attivita']) {
                $out['aree'][$paginaId] = $a;
            }
        }

        return $out;
    }

    /** @return list<int> le righe della persona nell'ufficio, per collegamento all'anagrafe o per email */
    private function righeUfficio(string $chiave, string $email, string $personaId): array
    {
        $ufficio = $this->uffici->perChiave($chiave);
        if ($ufficio === null) {
            return [];
        }
        $email = strtolower(trim($email));
        $out = [];
        foreach ($this->uffici->persone((int) $ufficio['id']) as $r) {
            if (($personaId !== '' && (string) $r['persona_id'] === $personaId) || ($email !== '' && strtolower(trim((string) $r['email'])) === $email)) {
                $out[] = (int) $r['id'];
            }
        }

        return $out;
    }
}
