<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Anagrafi\ServizioPersone;
use App\Auth\Abilitazioni\CatalogoFunzioni;
use App\Auth\Abilitazioni\ElencoGestori;
use App\Auth\Abilitazioni\GestoriInAttesa;
use App\Auth\Abilitazioni\ServizioAbilitazioni;
use App\Auth\Abilitazioni\ServizioGestori;
use App\Auth\Flash;
use App\Auth\Permessi;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\IndirizzoClient;
use App\Http\Richiesta;
use App\Infrastructure\Audit\AuditLog;

/**
 * I salvataggi di «Chi gestisce» (PaginaGestori): la scelta del modulo inviato si controlla tutta (moduli e funzionalità del catalogo, aree che
 * esistono, attività di quell'area) e solo allora si passa a ServizioGestori, o a GestoriInAttesa per chi non ha ancora un account.
 * Accesso e token CSRF li ha già controllati il Nucleo.
 */
final class AzioniGestori
{
    private const AREA_VUOTA = ['tutta' => false, 'tipi' => [], 'attivita' => []];

    public function __construct(
        private readonly ServizioGestori $gestori,
        private readonly GestoriInAttesa $attesa,
        private readonly ElencoGestori $elenco,
        private readonly ServizioAbilitazioni $abilitazioni,
        private readonly UtenteRepository $utenti,
        private readonly ServizioPersone $persone,
        private readonly Flash $flash,
        private readonly Sessione $sessione,
        private readonly AuditLog $audit,
        private readonly IndirizzoClient $indirizzo,
    ) {
    }

    /**
     * @param string $qui «gestori.php?p_id=N»
     * @return string dove andare dopo
     */
    public function esegui(Richiesta $r, string $qui): string
    {
        if ($r->post('annulla_attesa') !== null) {
            return $this->annulla((int) $r->post('annulla_attesa'), $qui);
        }
        if ($r->post('salva') === null) {
            return $qui;
        }
        $modulo = (string) $r->query('modulo', '');
        $coda = isset(CatalogoFunzioni::moduli()[$modulo]) ? '&modulo=' . $modulo : '';
        if ($r->post('persona') !== null) {
            return $this->salvaAccount($r, (int) $r->post('persona'), $qui, $coda);
        }
        if ($r->post('anagrafe') !== null) {
            return $this->salvaDaAnagrafe($r, (string) $r->post('anagrafe'), $qui, $coda);
        }
        if ($r->post('nuova') !== null) {
            return $this->salvaNuova($r, $qui, $coda);
        }

        return $this->salvaAttesa($r, (int) $r->post('attesa'), $qui, $coda);
    }

    private function salvaAccount(Richiesta $r, int $uid, string $qui, string $coda): string
    {
        $utente = $this->utenti->perId($uid);
        if ($utente === null) {
            $this->flash->imposta('Persona non trovata.', 'danger');

            return $qui;
        }
        $torna = $qui . '&persona=' . $uid . $coda;
        if (Permessi::eAmministratoreDa($utente)) {
            $this->flash->imposta('È amministratore: può già tutto, non c\'è niente da salvare.', 'warning');

            return $torna;
        }
        $aree = $this->elenco->aree();
        $prima = $this->gestori->leggi($uid);
        $letto = $this->leggiModulo($r, $aree, $prima);
        if (is_string($letto)) {
            $this->flash->imposta($letto, 'danger');

            return $torna;
        }
        // «riceve le email»: com'era mostrato (chi non è ancora nell'area le riceverebbe solo se l'elenco non è mai stato scelto)
        $emailPrima = [];
        foreach (array_keys($letto['email']) as $paginaId) {
            $attivi = $this->abilitazioni->notificheGestoriAttive($paginaId);
            $emailPrima[$paginaId] = $attivi === null || in_array($uid, $attivi, true);
        }

        $avvisi = $this->gestori->salva($uid, $letto['scelta'], $this->chiSono());

        $email = [];
        foreach ($letto['email'] as $paginaId => $riceve) {
            if ($riceve !== $emailPrima[$paginaId]) {
                $this->abilitazioni->impostaNotificaGestore($paginaId, $uid, $riceve);
                $email[] = $aree[$paginaId]['titolo'] . ($riceve ? ': sì' : ': no');
            }
        }
        $dopo = $this->gestori->leggi($uid);
        if ($dopo !== $prima || $email !== []) {
            $this->registra('Gestori: abilitazioni salvate', ['Utente' => $uid, 'Persona' => trim($utente['nome'] . ' ' . $utente['cognome']),
                'Prima' => $this->testo($prima, $aree), 'Dopo' => $this->testo($dopo, $aree)] + ($email ? ['Email prenotazioni' => implode(', ', $email)] : []));
        }
        $this->esito($avvisi, 'Salvato.');

        return $torna;
    }

    private function salvaDaAnagrafe(Richiesta $r, string $personaId, string $qui, string $coda): string
    {
        $p = $this->persone->persona($personaId);
        $email = strtolower(trim((string) ($p['email'] ?? '')));
        if ($p === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->flash->imposta('Persona non trovata, o senza email nell\'anagrafe di Ateneo.', 'danger');

            return $qui;
        }
        $account = $this->utenti->perPersonaOEmailVerificata($personaId, $email);
        if ($account !== null) {
            // il modulo di chi non ha account non mostra tutto ciò che ha un account: non si salva alla cieca
            $this->flash->imposta('Questa persona ha un account nel portale: ricontrolla le spunte e salva di nuovo.', 'warning');

            return $qui . '&persona=' . (int) $account['id'] . $coda;
        }

        $torna = $qui . '&anagrafe=' . rawurlencode($personaId) . $coda;

        return $this->salvaSenzaAccount($r, $email, $personaId, trim($p['nome'] . ' ' . $p['cognome']), $torna, $torna);
    }

    /** Persona esterna: nome ed email scritti a mano. Se quell'email c'è già, si apre la sua scheda senza salvare. */
    private function salvaNuova(Richiesta $r, string $qui, string $coda): string
    {
        $torna = $qui . '&nuova=1' . $coda;
        $nome = mb_substr(trim((string) $r->post('nome', '')), 0, 200);
        $email = strtolower(trim((string) $r->post('email', '')));
        if ($nome === '' || strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->flash->imposta('Servono il nome e un\'email valida. Non è stato salvato niente.', 'danger');

            return $torna;
        }
        $account = $this->utenti->perPersonaOEmailVerificata('', $email);
        if ($account !== null) {
            $this->flash->imposta('C\'è già un account con questa email: ecco la sua scheda. Non è stato salvato niente: ricontrolla le spunte e salva.', 'warning');

            return $qui . '&persona=' . (int) $account['id'] . $coda;
        }
        foreach ($this->attesa->elenco() as $a) {
            if ($a['email'] === $email) {
                $this->flash->imposta('Questa email ha già un\'abilitazione in attesa: eccola. Non è stato salvato niente: ricontrolla le spunte e salva.', 'warning');

                return $qui . '&attesa=' . $a['id'] . $coda;
            }
        }

        return $this->salvaSenzaAccount($r, $email, '', $nome, $torna, $qui, true);
    }

    private function salvaAttesa(Richiesta $r, int $riga, string $qui, string $coda): string
    {
        $chi = $this->attesa->perRiga($riga);
        if ($chi === null) {
            $this->flash->imposta('Quell\'abilitazione in attesa non c\'è più: forse la persona ha appena fatto l\'accesso. Cercala di nuovo.', 'warning');

            return $qui;
        }

        // le righe vengono riscritte e cambiano numero: dopo si torna all'elenco
        return $this->salvaSenzaAccount($r, $chi['email'], $chi['persona_id'], $chi['nome'], $qui . '&attesa=' . $riga . $coda, $qui);
    }

    /**
     * @param bool $soloAggiunte il modulo inviato non mostrava ciò che la persona ha già (persona esterna): le spunte che ha non si tolgono
     * @return string dove andare: $errore se la scelta non va bene, $fatto se è salvata
     */
    private function salvaSenzaAccount(Richiesta $r, string $email, string $personaId, string $nome, string $errore, string $fatto, bool $soloAggiunte = false): string
    {
        $aree = $this->elenco->aree();
        $prima = $this->attesa->leggi($email, $personaId);
        $letto = $this->leggiModulo($r, $aree, $prima);
        if (is_string($letto)) {
            $this->flash->imposta($letto, 'danger');

            return $errore;
        }
        if ($soloAggiunte) {
            $letto['scelta']['funzioni'] = array_values(array_unique(array_merge($prima['funzioni'], $letto['scelta']['funzioni'])));
        }
        $avvisi = $this->attesa->salva($email, $personaId, $nome, $letto['scelta'], $this->chiSono());
        $dopo = $this->attesa->leggi($email, $personaId);
        // Non c'era niente e non resta niente: dire «Salvato» farebbe credere che qualcosa aspetti il primo accesso
        if (self::vuota($prima) && self::vuota($dopo)) {
            $this->flash->imposta(trim('Non c\'era niente da salvare: spunta almeno una cosa. ' . implode(' ', $avvisi)), 'warning');

            return $errore;
        }
        if ($dopo !== $prima) {
            $this->registra('Gestori: abilitazione in attesa salvata', ['Email' => $email, 'Persona' => $nome, 'Prima' => $this->testo($prima, $aree), 'Dopo' => $this->testo($dopo, $aree)]);
        }
        $this->esito($avvisi, "Salvato. {$nome} non ha ancora fatto l'accesso al portale: vale dal primo accesso con $email.");

        return $fatto;
    }

    /** @param array{moduli: list<string>, funzioni: list<string>, aree: array<int, mixed>} $scelta */
    private static function vuota(array $scelta): bool
    {
        return !$scelta['moduli'] && !$scelta['funzioni'] && !$scelta['aree'];
    }

    private function annulla(int $riga, string $qui): string
    {
        $chi = $this->attesa->perRiga($riga);
        if ($chi === null) {
            $this->flash->imposta('Quell\'abilitazione in attesa non c\'è più.', 'warning');

            return $qui;
        }
        $aree = $this->elenco->aree();
        $prima = $this->attesa->leggi($chi['email'], $chi['persona_id']);
        $this->attesa->annulla($chi['email']);
        $dopo = $this->attesa->leggi($chi['email'], $chi['persona_id']);
        $this->registra('Gestori: abilitazione in attesa annullata', ['Email' => $chi['email'], 'Persona' => $chi['nome'], 'Prima' => $this->testo($prima, $aree), 'Dopo' => $this->testo($dopo, $aree)]);
        $this->flash->imposta($dopo['funzioni'] === []
            ? 'Abilitazione in attesa annullata.'
            : 'Abilitazione in attesa annullata. La persona resta nell\'ufficio in cui era già stata inserita: per toglierla, cercala e togli la spunta.');

        return $qui;
    }

    /**
     * La scelta scritta nel modulo, controllata. Un'area lasciata com'era non entra nella scelta (così non si riscrive); un'area che il modulo
     * non porta resta com'è.
     *
     * @param array<int, array{titolo: string, modulo: string, attivita: array<int, array<string, mixed>>}> $aree
     * @param array{moduli: list<string>, funzioni: list<string>, aree: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>} $prima
     * @return array{scelta: array{moduli: list<string>, funzioni: list<string>, aree: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>}, email: array<int, bool>}|string
     *         il testo dell'errore se qualcosa non torna
     */
    private function leggiModulo(Richiesta $r, array $aree, array $prima): array|string
    {
        $no = 'Il modulo inviato non è valido: ricarica la pagina e riprova. Non è stato salvato niente.';
        $moduli = $this->chiavi($r->post('modulo', []), array_keys(CatalogoFunzioni::moduli()));
        $funzioni = $this->chiavi($r->post('funzione', []), array_keys(CatalogoFunzioni::funzioni()));
        $inviate = $r->post('area', []);
        if ($moduli === null || $funzioni === null || !is_array($inviate)) {
            return $no;
        }
        $scelta = ['moduli' => $moduli, 'funzioni' => $funzioni, 'aree' => []];
        $email = [];
        foreach ($inviate as $paginaId => $a) {
            $paginaId = (int) $paginaId;
            $come = is_array($a) ? (string) ($a['scelta'] ?? '') : '';
            if (!isset($aree[$paginaId]) || !in_array($come, ['niente', 'tutta', 'parte'], true)) {
                return $no;
            }
            $tipi = $this->chiavi($a['tipi'] ?? [], ['progetti', 'eventi']);
            $attivita = $this->chiavi($a['attivita'] ?? [], array_map('strval', array_keys($aree[$paginaId]['attivita'])));
            if ($tipi === null || $attivita === null) {
                return $no;
            }
            $attivita = array_map('intval', $attivita);
            sort($attivita);
            $tipi = array_values(array_intersect(['progetti', 'eventi'], $tipi));
            if ($come === 'parte' && !$tipi && !$attivita) {
                return "«{$aree[$paginaId]['titolo']}»: hai scelto «solo una parte» ma non hai spuntato niente. Non è stato salvato niente.";
            }
            if ($come !== 'niente') {
                $email[$paginaId] = !empty($a['email']);
            }
            $era = $prima['aree'][$paginaId] ?? self::AREA_VUOTA;
            $comeEra = $era['tutta'] ? 'tutta' : ($era['tipi'] || $era['attivita'] ? 'parte' : 'niente');
            if ($come === $comeEra && ($come !== 'parte' || ($tipi === $era['tipi'] && $attivita === $era['attivita']))) {
                continue;
            }
            $scelta['aree'][$paginaId] = ['tutta' => $come === 'tutta', 'tipi' => $come === 'parte' ? $tipi : [], 'attivita' => $come === 'parte' ? $attivita : []];
        }

        return ['scelta' => $scelta, 'email' => $email];
    }

    /**
     * @param list<string> $ammesse
     * @return list<string>|null null se c'è un valore non ammesso
     */
    private function chiavi(mixed $inviate, array $ammesse): ?array
    {
        if (!is_array($inviate)) {
            return null;
        }
        $out = [];
        foreach ($inviate as $v) {
            if (!is_string($v) || !in_array($v, $ammesse, true)) {
                return null;
            }
            $out[$v] = $v;
        }

        return array_values($out);
    }

    /**
     * @param array{moduli: list<string>, funzioni: list<string>, aree: array<int, array{tutta: bool, tipi: list<string>, attivita: list<int>}>} $scelta
     * @param array<int, array{titolo: string}> $aree
     */
    private function testo(array $scelta, array $aree): string
    {
        return ElencoGestori::testo($scelta, array_map(static fn (array $a): string => $a['titolo'], $aree), MODULI_PORTALE);
    }

    /** @param list<string> $avvisi */
    private function esito(array $avvisi, string $bene): void
    {
        if ($avvisi === []) {
            $this->flash->imposta($bene);
        } else {
            $this->flash->imposta('Salvato, ma attenzione. ' . implode(' ', $avvisi), 'warning');
        }
    }

    private function chiSono(): int
    {
        return (int) $this->sessione->leggi('utente_id');
    }

    /** @param array<string, mixed> $dettagli */
    private function registra(string $azione, array $dettagli): void
    {
        if ($this->chiSono() > 0) {
            $this->audit->registra($this->chiSono(), $azione, $dettagli, $this->indirizzo->ip() ?? 'Sconosciuto');
        }
    }
}
