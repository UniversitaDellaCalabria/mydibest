<?php

declare(strict_types=1);

namespace App\Auth\Abilitazioni;

use App\Auth\UtenteRepository;
use App\Uffici\ServizioUffici;

/**
 * Chi gestisce cosa, per una persona: i moduli interi, le funzionalità singole di CatalogoFunzioni e le aree (tutta, tutti gli eventi
 * o progetti, attività scelte). Si legge tutto insieme e si salvano solo le differenze: ciò che la scelta non nomina non si tocca.
 * Non controlla chi è collegato: lo fa la pagina che lo usa.
 */
final class ServizioGestori
{
    private const TIPI_ATTIVITA = ['progetti', 'eventi'];
    private const AREA_VUOTA = ['tutta' => false, 'tipi' => [], 'attivita' => []];

    public function __construct(
        private AbilitazioniRepository $repo,
        private ServizioAbilitazioni $abilitazioni,
        private PermessiGestoreAree $permessi,
        private UtenteRepository $utenti,
        private ServizioUffici $uffici,
    ) {
    }

    /**
     * Ciò che la persona ha di suo: non ciò che le arriva di conseguenza (chi ha tutto il modulo non risulta con le sue funzionalità).
     * Compaiono solo le aree in cui ha qualcosa.
     *
     * @return array{moduli: list<string>, funzioni: list<string>, aree: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>}
     */
    public function leggi(int $uid): array
    {
        $out = ['moduli' => [], 'funzioni' => [], 'aree' => []];
        if ($uid <= 0) {
            return $out;
        }
        $interi = [];
        $tipiArea = [];
        foreach ($this->abilitazioni->ambitiUtente($uid, true) as $a) {
            if ($a['pagina_id'] === 0) {
                $interi[$a['tipo']] = true;
            } else {
                $tipiArea[$a['pagina_id']][] = $a['tipo'];
            }
        }
        $utente = $this->utenti->perId($uid);
        foreach (CatalogoFunzioni::moduli() as $chiave => $modulo) {
            foreach ([$modulo['tipo'], ...$modulo['anche']] as $tipo) {
                if (isset($interi[$tipo])) {
                    $out['moduli'][] = $chiave;
                    break;
                }
            }
            foreach ($modulo['funzioni'] as $funzione => $dati) {
                $ha = $dati['ufficio'] === null ? isset($interi[$funzione]) : $this->righeUfficio($utente, $dati['ufficio']) !== [];
                if ($ha) {
                    $out['funzioni'][] = $funzione;
                }
            }
        }

        $attivita = [];
        foreach ($this->repo->gestoriTutteLeAttivita() as $e) {
            if (in_array($uid, IdsGestori::daCampi(0, $e['gestori_utenti_ids'], $e['permessi_gestori_json']), true)) {
                $attivita[(int) $e['pagina_id']][] = (int) $e['id'];
            }
        }
        foreach ($this->repo->tutteLeAree() as $a) {
            $id = (int) $a['id'];
            $area = self::area([
                'tutta' => in_array($uid, IdsGestori::daCampi($a['gestore_utente_id'] ?? 0, $a['gestori_utenti_ids'] ?? '', $a['permessi_gestori_json'] ?? ''), true),
                'tipi' => $tipiArea[$id] ?? [],
                'attivita' => $attivita[$id] ?? [],
            ]);
            if ($area !== self::AREA_VUOTA) {
                $out['aree'][$id] = $area;
            }
        }
        ksort($out['aree']);

        return $out;
    }

    /**
     * Porta la persona alla scelta (stessa forma di leggi()). Un'area assente resta com'è, un'area presente e vuota si revoca.
     * I perimetri che non sono nel catalogo non si toccano.
     *
     * @param array{moduli?: list<string>, funzioni?: list<string>, aree?: array<int, array{tutta?: bool, tipi?: list<string>, attivita?: list<int>}>} $scelta
     * @return list<string> avvisi da mostrare; vuoto se è andato tutto bene
     */
    public function salva(int $uid, array $scelta, int $da): array
    {
        $utente = $this->utenti->perId($uid);
        if ($utente === null) {
            return ['Persona non trovata.'];
        }
        $prima = $this->leggi($uid);
        $avvisi = [];
        foreach (CatalogoFunzioni::moduli() as $chiave => $modulo) {
            if (isset($scelta['moduli'])) {
                $vuole = in_array($chiave, $scelta['moduli'], true);
                if ($vuole !== in_array($chiave, $prima['moduli'], true)) {
                    if ($vuole) {
                        $this->permessi->applica($uid, $modulo['tipo'], 0, [], $da);
                    } else {
                        foreach ([$modulo['tipo'], ...$modulo['anche']] as $tipo) {
                            $this->abilitazioni->revocaAmbito($uid, $tipo, 0);
                        }
                    }
                }
            }
            if (!isset($scelta['funzioni'])) {
                continue;
            }
            foreach ($modulo['funzioni'] as $funzione => $dati) {
                $vuole = in_array($funzione, $scelta['funzioni'], true);
                if ($vuole === in_array($funzione, $prima['funzioni'], true)) {
                    continue;
                }
                if ($dati['ufficio'] !== null) {
                    $avviso = $vuole ? $this->entraInUfficio($utente, $dati['ufficio'], $dati['nome']) : $this->esceDaUfficio($utente, $dati['ufficio']);
                    if ($avviso !== null) {
                        $avvisi[] = $avviso;
                    }
                } elseif ($vuole) {
                    $this->permessi->applica($uid, $funzione, 0, [], $da);
                } else {
                    $this->abilitazioni->revocaAmbito($uid, $funzione, 0);
                }
            }
        }
        foreach ($scelta['aree'] ?? [] as $paginaId => $voluta) {
            $paginaId = (int) $paginaId;
            // con 0 la revoca qui sotto toglierebbe i moduli della persona
            if ($paginaId <= 0) {
                continue;
            }
            $nuova = self::area($voluta);
            if ($nuova !== ($prima['aree'][$paginaId] ?? self::AREA_VUOTA)) {
                $this->riscriviArea($uid, $paginaId, $nuova, $da);
            }
        }

        return $avvisi;
    }

    /** @param array{tutta: bool, tipi: list<string>, attivita: list<int>} $area */
    private function riscriviArea(int $uid, int $paginaId, array $area, int $da): void
    {
        $this->permessi->revoca($paginaId, $uid);
        $this->repo->togliGestorePrincipale($paginaId, $uid);
        $this->abilitazioni->revocaAmbito($uid, null, $paginaId);
        // «tutta l'area» per prima: assegnandola si tolgono le attività già scritte
        if ($area['tutta']) {
            $this->permessi->applica($uid, 'area', $paginaId, [], $da);
        }
        foreach ($area['tipi'] as $tipo) {
            $this->permessi->applica($uid, $tipo, $paginaId, [], $da);
        }
        if ($area['attivita']) {
            $this->permessi->applica($uid, 'attivita', $paginaId, $area['attivita'], $da);
        }
    }

    /**
     * La forma unica di un'area, per poter confrontare quella di prima con quella scelta.
     *
     * @param array<string, mixed> $a
     * @return array{tutta: bool, tipi: list<string>, attivita: list<int>}
     */
    private static function area(array $a): array
    {
        $attivita = array_values(array_unique(array_filter(array_map('intval', (array) ($a['attivita'] ?? [])), static fn (int $id): bool => $id > 0)));
        sort($attivita);

        return [
            'tutta' => !empty($a['tutta']),
            'tipi' => array_values(array_intersect(self::TIPI_ATTIVITA, (array) ($a['tipi'] ?? []))),
            'attivita' => $attivita,
        ];
    }

    /**
     * Le righe della persona nell'ufficio: quelle con il suo collegamento all'anagrafe o con la sua email verificata.
     *
     * @param array<string, mixed>|null $utente
     * @return list<int>
     */
    private function righeUfficio(?array $utente, string $chiave): array
    {
        $ufficio = $this->uffici->perChiave($chiave);
        if ($utente === null || $ufficio === null) {
            return [];
        }
        $persona = trim((string) ($utente['persona_id'] ?? ''));
        $email = (string) UtenteRepository::emailVerificata($utente);
        $out = [];
        foreach ($this->uffici->persone((int) $ufficio['id']) as $r) {
            if (($persona !== '' && (string) $r['persona_id'] === $persona) || ($email !== '' && strtolower(trim((string) $r['email'])) === $email)) {
                $out[] = (int) $r['id'];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $utente @return string|null l'avviso da mostrare */
    private function entraInUfficio(array $utente, string $chiave, string $nome): ?string
    {
        $ufficio = $this->uffici->perChiave($chiave);
        if ($ufficio === null) {
            return "«{$nome}» non assegnata: l'ufficio che serve non c'è (vedi «Uffici e persone»).";
        }
        $persona = trim((string) ($utente['persona_id'] ?? ''));
        if ($persona === '') {
            return "«{$nome}» non assegnata: l'account non è collegato all'anagrafe di Ateneo.";
        }
        $errore = $this->uffici->aggiungiDaAnagrafe((int) $ufficio['id'], $persona);
        if ($errore !== null) {
            return "«{$nome}» non assegnata: {$errore}";
        }
        if (!$this->uffici->utenteMembro($utente, $chiave)) {
            return "«{$nome}»: la persona è nell'ufficio, ma l'email verificata del suo account non è quella dell'anagrafe, quindi non può ancora entrare.";
        }

        return null;
    }

    /** @param array<string, mixed> $utente */
    private function esceDaUfficio(array $utente, string $chiave): ?string
    {
        foreach ($this->righeUfficio($utente, $chiave) as $riga) {
            $this->uffici->togliPersona($riga);
        }

        return null;
    }
}
