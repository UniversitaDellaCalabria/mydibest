<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Anagrafi\PersonaRepository;
use App\Anagrafi\ServizioPersone;
use App\Anagrafi\Vista\Persone;
use App\Assistenza\OperatoriAssistenza;
use App\Auth\Abilitazioni\CatalogoFunzioni;
use App\Auth\Abilitazioni\ElencoGestori;
use App\Auth\Abilitazioni\GestoriInAttesa;
use App\Auth\Abilitazioni\ServizioAbilitazioni;
use App\Auth\Abilitazioni\ServizioGestori;
use App\Auth\Csrf;
use App\Auth\Flash;
use App\Auth\Permessi;
use App\Auth\UtenteRepository;
use App\Didattica\ServizioUffici as UfficiDidattica;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Portale\Pannello\ContestoPannello;
use App\Uffici\ServizioUffici;

/**
 * Persone e permessi › Chi gestisce cosa (admin/gestori.php), solo amministratori (PermessiPagine). Una pagina con due porte:
 * l'elenco di chi gestisce (tutti i moduli, o uno solo con ?modulo=) e la scheda di una persona con tutte le spunte e un solo «Salva»
 * (?persona= un account, ?anagrafe= una persona dell'anagrafe, ?attesa= chi aspetta il primo accesso, ?nuova=1 una persona esterna, di cui si
 * scrivono nome ed email: l'email viaggia solo nel modulo, mai nell'indirizzo). I salvataggi stanno in AzioniGestori.
 */
final class PaginaGestori implements Pagina
{
    /** Gli uffici fissi che fanno entrare in un modulo: modulo => chiave dell'ufficio => cosa dà. */
    private const DA_UFFICIO = [
        'fsl' => ['convenzioni_fsl' => 'Scuole e convenzioni'],
        'didattica' => ['convenzioni_tesi' => 'Convenzioni di tesi', 'tirocini_motorie' => 'Tirocini di Scienze motorie'],
    ];

    public function __construct(
        private readonly AzioniGestori $azioni,
        private readonly ElencoGestori $elenco,
        private readonly ServizioGestori $gestori,
        private readonly GestoriInAttesa $attesa,
        private readonly ServizioAbilitazioni $abilitazioni,
        private readonly UtenteRepository $utenti,
        private readonly ServizioPersone $persone,
        private readonly PersonaRepository $anagrafe,
        private readonly ServizioUffici $uffici,
        private readonly UfficiDidattica $didattica,
        private readonly OperatoriAssistenza $assistenza,
        private readonly ContestoPannello $contesto,
        private readonly Csrf $csrf,
        private readonly Flash $flash,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        $qui = 'gestori.php?p_id=' . $this->contesto->area($r);
        if ($r->eUnPost()) {
            return Risposta::vai($this->azioni->esegui($r, $qui)); // il token è già stato verificato dal Nucleo
        }
        $modulo = (string) $r->query('modulo', '');
        $modulo = isset(CatalogoFunzioni::moduli()[$modulo]) ? $modulo : '';

        if ($r->query('persona') !== null) {
            return $this->schedaAccount((int) $r->query('persona'), $modulo, $qui);
        }
        if ($r->query('anagrafe') !== null) {
            return $this->daAnagrafe((string) $r->query('anagrafe'), $modulo, $qui);
        }
        if ($r->query('attesa') !== null) {
            $chi = $this->attesa->perRiga((int) $r->query('attesa'));

            return $chi === null ? $this->rimanda('Quell\'abilitazione in attesa non c\'è più: cerca la persona.', $qui)
                : $this->schedaSenzaAccount($chi['email'], $chi['persona_id'], $chi['nome'], ['attesa', (string) $chi['id']], $modulo, $qui);
        }
        if ($r->query('nuova') !== null) {
            return $this->schedaSenzaAccount('', '', '', ['nuova', '1'], $modulo, $qui);
        }

        return $this->elencoGestori($modulo, trim((string) $r->query('cerca', '')), (int) $this->contesto->area($r), $qui);
    }

    private function rimanda(string $messaggio, string $qui): Risposta
    {
        $this->flash->imposta($messaggio, 'warning');

        return Risposta::vai($qui);
    }

    // ─────────────────────────── L'elenco ───────────────────────────

    private function elencoGestori(string $modulo, string $cerca, int $area, string $qui): Risposta
    {
        $coda = $modulo !== '' ? '&modulo=' . $modulo : '';
        $aree = $this->elenco->aree();
        $tutti = $this->elenco->tutti();
        $utenti = $this->utenti->perIds(array_keys($tutti));
        $attese = $this->attesa->elenco();

        $schede = [];
        foreach (CatalogoFunzioni::moduli() as $chiave => $catalogo) {
            if ($modulo !== '' && $chiave !== $modulo) {
                continue;
            }
            $persone = [];
            foreach ($tutti as $uid => $scelta) {
                $u = $utenti[$uid] ?? null;
                $testo = $u === null || Permessi::eAmministratoreDa($u) ? null : $this->nelModulo($scelta, $chiave, $aree);
                if ($testo !== null) {
                    $persone[] = ['nome' => self::nome($u), 'testo' => $testo, 'url' => $qui . '&persona=' . $uid . '&modulo=' . $chiave, 'attesa' => false];
                }
            }
            foreach ($attese as $a) {
                $testo = $this->nelModulo($a['scelta'], $chiave, $aree);
                if ($testo !== null) {
                    $persone[] = ['nome' => $a['nome'], 'testo' => $testo, 'url' => $qui . '&attesa=' . $a['id'] . '&modulo=' . $chiave, 'attesa' => true];
                }
            }
            usort($persone, static fn (array $a, array $b): int => strcasecmp($a['nome'], $b['nome']));
            // chi è già fra le persone con il suo account non si ripete per l'ufficio che gli dà una spunta (Assistenza)
            $elencati = [];
            foreach ($tutti as $uid => $scelta) {
                if (isset($utenti[$uid]) && !Permessi::eAmministratoreDa($utenti[$uid]) && $this->nelModulo($scelta, $chiave, $aree) !== null) {
                    $elencati[] = $utenti[$uid];
                }
            }
            $daUfficio = array_values(array_filter($this->daUffici($chiave), static function (array $x) use ($elencati): bool {
                foreach ($x['diSpunta'] ? $elencati : [] as $u) {
                    if (self::stessaPersona($x, $u)) {
                        return false;
                    }
                }

                return true;
            }));
            $schede[] = self::aspetto($chiave) + [
                'url' => $qui . '&modulo=' . $chiave,
                'persone' => $persone,
                'uffici' => $modulo !== '' ? $daUfficio : [],
                'altri' => $modulo === '' ? count($daUfficio) : 0,
                'nota' => $chiave === 'orientamento' ? 'Chi ha tutto il modulo gestisce anche la Formazione Scuola Lavoro.' : '',
            ];
        }

        $titoli = array_map(static fn (array $a): string => $a['titolo'], $aree);
        $trovati = [];
        foreach ($cerca === '' ? [] : $this->utenti->cercaPerNomeOEmail($cerca) as $u) {
            $trovati[] = ['nome' => self::nome($u), 'email' => (string) $u['email'], 'nonVerificata' => UtenteRepository::emailVerificata($u) === null,
                'url' => $qui . '&persona=' . (int) $u['id'] . $coda];
        }

        return Risposta::html(Vista::pannello('Chi gestisce cosa', Vista::rendi('pannello/gestori', [
            'solo' => $modulo !== '' ? MODULI_PORTALE[$modulo]['nome'] : '',
            'tutti' => $qui,
            'campoCsrf' => $this->csrf->campo(),
            'filtro' => $area,
            'modulo' => $modulo,
            'ricerca' => $this->pannelloRicerca(),
            'vai' => $qui . $coda . '&anagrafe=',
            'nuova' => $qui . $coda . '&nuova=1',
            'cerca' => $cerca,
            'trovati' => $trovati,
            'amministratori' => $modulo !== '' ? [] : array_map(static fn (array $u): array => ['nome' => self::nome($u), 'url' => $qui . '&persona=' . (int) $u['id']], $this->utenti->amministratori()),
            'schede' => $schede,
            'attese' => $modulo !== '' ? [] : array_map(fn (array $a): array => ['id' => $a['id'], 'nome' => $a['nome'], 'email' => $a['email'],
                'testo' => ElencoGestori::testo($a['scelta'], $titoli, MODULI_PORTALE), 'url' => $qui . '&attesa=' . $a['id']], $attese),
        ])));
    }

    /**
     * Che cosa ha in quel modulo, in parole; null se niente.
     *
     * @param array{moduli: list<string>, funzioni: list<string>, aree: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>} $scelta
     * @param array<int, array{titolo: string, modulo: string}> $aree
     */
    private function nelModulo(array $scelta, string $modulo, array $aree): ?string
    {
        if (in_array($modulo, $scelta['moduli'], true)) {
            return 'tutto il modulo';
        }
        if ($modulo === 'fsl' && in_array('orientamento', $scelta['moduli'], true)) {
            return 'tutta la Formazione Scuola Lavoro, da «' . MODULI_PORTALE['orientamento']['nome'] . '»';
        }
        $parti = [];
        foreach (CatalogoFunzioni::moduli()[$modulo]['funzioni'] as $funzione => $dati) {
            if (in_array($funzione, $scelta['funzioni'], true)) {
                $parti[] = $dati['nome'];
            }
        }
        foreach ($scelta['aree'] as $paginaId => $area) {
            if (($aree[$paginaId]['modulo'] ?? '') === $modulo) {
                $parti[] = ElencoGestori::testoArea($aree[$paginaId]['titolo'], $area);
            }
        }

        return $parti ? 'solo: ' . implode(', ', $parti) : null;
    }

    /**
     * Chi entra nel modulo perché sta in un ufficio. diSpunta = l'ufficio è quello di una funzionalità del catalogo (la stessa persona, se ha un
     * account, risulta anche con la spunta).
     *
     * @return list<array{nome: string, testo: string, ufficio: string, persona_id: string, email: string, diSpunta: bool}>
     */
    private function daUffici(string $modulo): array
    {
        $diSpunta = [];
        foreach (CatalogoFunzioni::moduli()[$modulo]['funzioni'] as $dati) {
            if ($dati['ufficio'] !== null && ($u = $this->uffici->perChiave($dati['ufficio']))) {
                $diSpunta[(int) $u['id']] = $dati['nome'];
            }
        }
        $out = [];
        $voce = function (array $p, int $ufficioId, string $testo) use (&$out, $diSpunta): void {
            $out[] = ['nome' => (string) ($p['nominativo'] ?: $p['email']), 'testo' => $testo, 'ufficio' => (string) ($this->uffici->ufficio($ufficioId)['nome'] ?? ''),
                'persona_id' => (string) ($p['persona_id'] ?? ''), 'email' => strtolower(trim((string) ($p['email'] ?? ''))), 'diSpunta' => isset($diSpunta[$ufficioId])];
        };
        $aggiungi = function (int $ufficioId, string $testo) use ($voce): void {
            foreach ($this->uffici->persone($ufficioId) as $p) {
                $voce($p, $ufficioId, $testo);
            }
        };
        if ($modulo === 'didattica') {
            foreach ($this->didattica->operatori() as $o) {
                $voce($o, (int) $o['ufficio_id'], 'tutta la Didattica');
            }
        }
        foreach (self::DA_UFFICIO[$modulo] ?? [] as $chiave => $testo) {
            if ($u = $this->uffici->perChiave($chiave)) {
                $aggiungi((int) $u['id'], $testo);
            }
        }
        foreach ($diSpunta as $ufficioId => $testo) {
            $aggiungi($ufficioId, $testo);
        }
        if ($modulo === 'didattica') {
            foreach ($this->assistenza->ufficiCollegati() as $u) {
                $aggiungi($u['id'], 'chat di Didacticus');
            }
        }

        return $out;
    }

    /**
     * La riga di un ufficio è di quella persona: stesso collegamento all'anagrafe, oppure stessa email (di un account, solo se verificata).
     *
     * @param array{persona_id: string, email: string} $riga
     * @param array<string, mixed> $utente
     */
    private static function stessaPersona(array $riga, array $utente): bool
    {
        $persona = trim((string) ($utente['persona_id'] ?? ''));
        $email = (string) UtenteRepository::emailVerificata($utente);

        return ($persona !== '' && $riga['persona_id'] === $persona) || ($email !== '' && $riga['email'] === $email);
    }

    /**
     * Ciò che le arriva dagli uffici, in parole; vuoto se niente.
     *
     * @param array<string, mixed> $utente l'account, o solo persona_id ed email di chi non ce l'ha
     */
    private function dagliUffici(array $utente): string
    {
        $parti = [];
        foreach (array_keys(CatalogoFunzioni::moduli()) as $modulo) {
            foreach ($this->daUffici($modulo) as $x) {
                if (self::stessaPersona($x, $utente)) {
                    $parti[] = $x['testo'] . ' (ufficio «' . $x['ufficio'] . '»)';
                }
            }
        }

        return implode('; ', array_unique($parti));
    }

    private function pannelloRicerca(): string
    {
        return $this->anagrafe->conta(true) === 0 ? Persone::ricercaAnagrafeVuota(true)
            : Persone::ricerca($this->anagrafe->opzioni('ruolo'), $this->anagrafe->opzioni('struttura'), 'Scegli', '', 'rp_gestori');
    }

    // ─────────────────────────── La persona ───────────────────────────

    private function daAnagrafe(string $personaId, string $modulo, string $qui): Risposta
    {
        $p = $this->persone->persona($personaId);
        if ($p === null) {
            return $this->rimanda('Persona non trovata nell\'anagrafe di Ateneo.', $qui);
        }
        $email = strtolower(trim((string) ($p['email'] ?? '')));
        $account = $this->utenti->perPersonaOEmailVerificata($personaId, $email);
        if ($account !== null) {
            return Risposta::vai($qui . '&persona=' . (int) $account['id'] . ($modulo !== '' ? '&modulo=' . $modulo : ''));
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->rimanda('La persona scelta non ha un\'email nell\'anagrafe di Ateneo e non ha un account: non si può abilitare.', $qui);
        }

        return $this->schedaSenzaAccount($email, $personaId, trim($p['nome'] . ' ' . $p['cognome']), ['anagrafe', $personaId], $modulo, $qui);
    }

    private function schedaAccount(int $uid, string $modulo, string $qui): Risposta
    {
        $u = $this->utenti->perId($uid);
        if ($u === null) {
            return $this->rimanda('Persona non trovata.', $qui);
        }
        $riceve = function (int $paginaId) use ($uid): bool {
            $attivi = $this->abilitazioni->notificheGestoriAttive($paginaId);

            return $attivi === null || in_array($uid, $attivi, true);
        };

        return $this->scheda([
            'nome' => self::nome($u),
            'email' => (string) $u['email'],
            'campo' => 'persona',
            'valore' => $uid,
            'senzaAccount' => false,
            'amministratore' => Permessi::eAmministratoreDa($u),
            'nonVerificata' => UtenteRepository::emailVerificata($u) === null,
            'senzaAnagrafe' => trim((string) ($u['persona_id'] ?? '')) === '',
            'nuova' => false,
            'dagliUffici' => $this->dagliUffici($u),
        ], $this->gestori->leggi($uid), $modulo, $qui, $riceve);
    }

    /** @param array{0: string, 1: string} $chi campo nascosto del modulo e suo valore */
    private function schedaSenzaAccount(string $email, string $personaId, string $nome, array $chi, string $modulo, string $qui): Risposta
    {
        return $this->scheda([
            'nome' => $nome,
            'email' => $email,
            'campo' => $chi[0],
            'valore' => $chi[1],
            'senzaAccount' => true,
            'amministratore' => false,
            'nonVerificata' => false,
            'senzaAnagrafe' => $personaId === '',
            'nuova' => $chi[0] === 'nuova',
            // qui l'email viene dall'anagrafe o dall'abilitazione in attesa: non c'è un account che l'abbia scritta a mano
            'dagliUffici' => $this->dagliUffici(['persona_id' => $personaId, 'email' => $email]),
        ], $chi[0] === 'nuova' ? ['moduli' => [], 'funzioni' => [], 'aree' => []] : $this->attesa->leggi($email, $personaId), $modulo, $qui, null);
    }

    /**
     * @param array<string, mixed> $chi
     * @param array{moduli: list<string>, funzioni: list<string>, aree: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>} $scelta
     * @param (callable(int): bool)|null $riceve «riceve le email delle prenotazioni» di quell'area; null = non si chiede
     */
    private function scheda(array $chi, array $scelta, string $modulo, string $qui, ?callable $riceve): Risposta
    {
        $aree = $this->elenco->aree();
        $moduli = [];
        foreach (CatalogoFunzioni::moduli() as $chiave => $catalogo) {
            $sue = [];
            $assegnate = 0;
            foreach ($catalogo['aree'] ? $aree : [] as $paginaId => $area) {
                if ($area['modulo'] !== $chiave) {
                    continue;
                }
                $mia = $scelta['aree'][$paginaId] ?? ['tutta' => false, 'tipi' => [], 'attivita' => []];
                $come = $mia['tutta'] ? 'tutta' : ($mia['tipi'] || $mia['attivita'] ? 'parte' : 'niente');
                $assegnate += $come === 'niente' ? 0 : 1;
                $gruppi = [];
                foreach (['progetto' => 'Progetti', 'evento' => 'Eventi'] as $tipo => $titolo) {
                    $attivita = [];
                    foreach ($area['attivita'] as $id => $a) {
                        if ($a['tipo'] === $tipo) {
                            $attivita[] = ['id' => $id, 'titolo' => $a['titolo'], 'archiviata' => $a['archiviata'], 'spuntata' => in_array($id, $mia['attivita'], true)];
                        }
                    }
                    if ($attivita) {
                        $gruppi[] = ['titolo' => $titolo, 'attivita' => $attivita];
                    }
                }
                $sue[] = ['id' => $paginaId, 'titolo' => $area['titolo'], 'come' => $come, 'progetti' => in_array('progetti', $mia['tipi'], true),
                    'eventi' => in_array('eventi', $mia['tipi'], true), 'gruppi' => $gruppi, 'chiediEmail' => $riceve !== null,
                    'riceve' => $riceve !== null && $riceve($paginaId)];
            }
            $funzioni = [];
            foreach ($catalogo['funzioni'] as $funzione => $dati) {
                $nota = '';
                if ($dati['ufficio'] !== null && $chi['senzaAnagrafe']) {
                    $nota = 'Per aggiungerla serve il collegamento della persona all\'anagrafe di Ateneo.';
                } elseif ($dati['ufficio'] !== null && $chi['senzaAccount']) {
                    $nota = 'Entra subito nell\'ufficio, senza aspettare il primo accesso.';
                }
                $funzioni[] = ['chiave' => $funzione, 'nome' => $dati['nome'], 'descrizione' => $dati['descrizione'], 'nota' => $nota, 'spuntata' => in_array($funzione, $scelta['funzioni'], true)];
            }
            $moduli[] = self::aspetto($chiave) + [
                'scelto' => $chiave === $modulo,
                'intero' => in_array($chiave, $scelta['moduli'], true),
                'nota' => $chiave === 'orientamento' ? 'Comprende anche la Formazione Scuola Lavoro.' : '',
                'funzioni' => $funzioni,
                'aree' => $sue,
                'assegnate' => $assegnate,
                'aperte' => $assegnate > 0 || $chiave === $modulo,
            ];
        }
        $coda = $modulo !== '' ? '&modulo=' . $modulo : '';

        return Risposta::html(Vista::pannello('Chi gestisce cosa', Vista::rendi('pannello/gestori_persona', $chi + [
            'campoCsrf' => $this->csrf->campo(),
            'azione' => $qui . '&' . $chi['campo'] . '=' . rawurlencode((string) $chi['valore']) . $coda,
            'indietro' => $qui . $coda,
            'moduli' => $moduli,
        ])));
    }

    /** @return array{chiave: string, nome: string, icona: string, colore: string} */
    private static function aspetto(string $modulo): array
    {
        $m = MODULI_PORTALE[$modulo];

        return ['chiave' => $modulo, 'nome' => $m['nome'], 'icona' => $m['icona'], 'colore' => $m['colore']];
    }

    /** @param array<string, mixed> $u */
    private static function nome(array $u): string
    {
        return trim(($u['cognome'] ?? '') . ' ' . ($u['nome'] ?? '')) ?: (string) ($u['email'] ?? 'Utente #' . ($u['id'] ?? ''));
    }
}
