<?php

declare(strict_types=1);

namespace App\Pubblicazioni;

use App\Core\Database;
use App\Core\Esito;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Infrastructure\Audit\AuditLog;
use RuntimeException;
use Throwable;

/**
 * Approvare o respingere una richiesta di pubblicazione nei due passaggi (stati di Costanti::STATI_DI_ATTESA):
 *
 *   da_rivedere (chi controlla) → da_decidere (Direttore) → ricevuta («Approvata»), con respinta in ogni passaggio.
 *
 * Niente HTML, niente email (le manda NotifichePubblicazioni, chiamata dalla pagina dopo che la decisione è salvata).
 *
 * - Chi può fare un passaggio: il primo, chi sta in «Chi controlla e corregge»; il secondo, il Direttore (account collegato per persona_id, mai per email).
 *   Gli «Informati all'invio» leggono le richieste con una delle loro voci di «A chi è rivolto», ma non decidono niente. Il controllo sta qui, non nell'elenco: chi non può decidere non decide anche se conosce l'indirizzo. Si può approvare anche una richiesta propria.
 * - Ne basta UNO per passaggio. Ogni decisione è un solo UPDATE ... WHERE id = ? AND stato = <passaggio che la persona ha visto>: se due decidono insieme vince il primo, il secondo non
 *   cambia niente e legge chi ha deciso e quando. Il modulo manda sempre la fase vista (lo stato di partenza): chi sta in due ruoli e preme due volte non approva anche il passaggio dopo.
 * - Il controllo si salta se nessuno che controlla ha un account (statoDopo). Il Direttore non si salta mai.
 * - Ogni passaggio scrive chi e quando (rivista_da/il, decisa_da/il; primo_da/il è la storia delle richieste di quando c'era il primo approvatore). decisa_* è anche il rifiuto, di qualunque passaggio, con il motivo (obbligatorio, al massimo 1000 caratteri).
 * - L'approvazione finale è nella stessa transazione: stato «ricevuta», nel_monitoraggio = 1 e le colonne precompilate (la regola è una sola, ServizioPubblicazioni::daPrecompilare):
 *   o tutto o niente. Le colonne già compilate non si toccano.
 * - Ogni decisione lascia una riga nel registro (log_attivita, AuditLog) con id, titolo e passaggio.
 * - inoltro() serve solo a leggere le richieste di prima (v159: un passaggio «Inoltra agli operatori» che non c'è più; le colonne inoltrata_* restano come storia).
 */
final class ApprovazionePubblicazioni
{
    /** Gli stati di attesa per le query. */
    private const ATTESA = "'da_rivedere', 'da_decidere'";

    public function __construct(
        private Database $db,
        private PersonePubblicazioni $persone,
        private AuditLog $audit,
        private IndirizzoClient $client,
        private Orologio $orologio,
        private PubblicazioniRepository $repo,
    ) {
    }

    // ───────────────────────────── Chi, cosa, quando ─────────────────────────────

    /**
     * Il prossimo stato dopo un passaggio, saltando quelli vuoti, senza database.
     *
     * @param string|null $fatto null = la richiesta è appena nata; altrimenti il passaggio appena fatto, come stato di attesa («da_rivedere», «da_decidere»)
     * @param bool $haRevisori se qualcuno di «Chi controlla e corregge» ha un account
     */
    public static function statoDopo(?string $fatto, bool $haRevisori): string
    {
        if ($fatto === 'da_decidere') {
            return 'ricevuta';
        }
        if ($fatto === 'da_rivedere') {
            return 'da_decidere';
        }

        return $haRevisori ? 'da_rivedere' : 'da_decidere';
    }

    /**
     * Dove va la richiesta quando si approva il passaggio in cui sta adesso (lo stato dopo), per dirlo a chi approva prima di premere: «da_decidere», «ricevuta»…
     *
     * @param string $fase il passaggio in attesa: «da_rivedere» o «da_decidere»
     */
    public function prossimoStato(string $fase): string
    {
        return self::statoDopo($fase, $this->persone->revisoriConAccount() > 0);
    }

    /** Se l'utente ha un ruolo in uno dei due passaggi: controlla o è il Direttore. @param array<string, mixed>|null $utente la riga di utenti */
    public function puoApprovare(?array $utente): bool
    {
        return $this->persone->eInFlusso($utente);
    }

    /** Se l'utente può aprire la pagina delle richieste: chi decide e chi le riceve all'invio per conoscenza (che legge e basta). @param array<string, mixed>|null $utente la riga di utenti */
    public function puoLeggere(?array $utente): bool
    {
        $ruoli = $this->persone->ruoliDi($utente);

        return PersonePubblicazioni::inFlussoCon($ruoli) || $ruoli['informato'];
    }

    /**
     * Se l'utente può decidere ADESSO questa richiesta, nel passaggio in cui si trova: chi controlla
     * quando è da controllare, il Direttore quando aspetta lui. Una richiesta che non è in attesa non si decide.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     * @param array<string, mixed> $p la riga di pubblicazioni
     */
    public function puoDecidere(?array $utente, array $p): bool
    {
        return match ((string) ($p['stato'] ?? '')) {
            'da_rivedere' => $this->persone->eRevisore($utente),
            'da_decidere' => $this->persone->eDirettore($utente),
            default => false,
        };
    }

    /**
     * La stessa regola di puoDecidere, senza database: per chi guarda molte richieste con i ruoli già letti (PersonePubblicazioni::ruoliDi).
     *
     * @param array{informato: bool, revisore: bool, direttore: bool, voci: list<string>} $ruoli
     * @param array<string, mixed> $p la riga di pubblicazioni
     */
    public static function puoDecidereCon(array $ruoli, array $p): bool
    {
        return match ((string) ($p['stato'] ?? '')) {
            'da_rivedere' => $ruoli['revisore'],
            'da_decidere' => $ruoli['direttore'],
            default => false,
        };
    }

    /**
     * Tutte le richieste che aspettano una decisione, di qualunque passaggio, dalla più vecchia: l'elenco in sola lettura di chi gestisce le richieste.
     *
     * @return list<array<string, mixed>>
     */
    public function inAttesa(): array
    {
        return $this->db->righe('SELECT * FROM pubblicazioni WHERE stato IN (' . self::ATTESA . ') ORDER BY inviata_il, id');
    }

    /**
     * Le richieste che QUELLA persona può decidere adesso, dalla più vecchia.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     * @return list<array<string, mixed>>
     */
    public function daFare(?array $utente): array
    {
        // i ruoli della persona si leggono una volta sola, prima del ciclo: le richieste in attesa sono molte e il numero si calcola a ogni apertura dell'area personale
        $ruoli = $this->persone->ruoliDi($utente);
        if (!PersonePubblicazioni::inFlussoCon($ruoli)) {
            return [];
        }

        return array_values(array_filter($this->inAttesa(), static fn (array $p): bool => self::puoDecidereCon($ruoli, $p)));
    }

    /**
     * Le richieste in attesa che quella persona legge solo per conoscenza (una sua voce di «A chi è rivolto»), dalla più vecchia. Chi controlla e il Direttore non ne hanno:
     * le loro arrivano quando tocca a loro.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     * @return list<array<string, mixed>>
     */
    public function perConoscenza(?array $utente): array
    {
        $ruoli = $this->persone->ruoliDi($utente);
        if (!$ruoli['informato'] || PersonePubblicazioni::inFlussoCon($ruoli)) {
            return [];
        }

        return array_values(array_filter($this->inAttesa(), static fn (array $p): bool => PersonePubblicazioni::leggibileCon($ruoli, $p)));
    }

    /** Quante richieste quella persona può decidere adesso (il numero sulla tessera dell'area personale e su «Il mio lavoro»). @param array<string, mixed>|null $utente */
    public function contaDaFare(?array $utente): int
    {
        return count($this->daFare($utente));
    }

    /**
     * Come sta ogni passaggio, senza nomi: i due passaggi nell'ordine del flusso e, davanti, il primo approvatore solo per le richieste che l'hanno fatto quando c'era. È l'unica regola, per storia() e per chi ha inviato la richiesta
     * (ServizioPubblicazioni::perChiHaInviato): esito «fatto» (quando), «attesa» (è il passaggio in cui sta ora), «da_fare» (verrà dopo, se non si salta),
     * «saltato» (la richiesta lo ha passato senza che nessuno lo facesse: non c'era nessuno con un account, oppure è di prima dell'approvazione) e
     * «non_fatto» (la richiesta è stata respinta in quel passaggio o prima di arrivarci).
     *
     * @param array<string, mixed> $p la riga di pubblicazioni
     * @return list<array{passo: string, titolo: string, esito: string, quando: string}>
     */
    public static function esiti(array $p): array
    {
        $stato = (string) ($p['stato'] ?? '');
        $posizione = array_search($stato, array_keys(Costanti::PASSAGGI), true); // false se non è in attesa
        $out = [];
        $primoIl = (string) ($p[Costanti::PRIMO_OK[3]] ?? '');
        if ($primoIl !== '' || self::passaggioDelRifiuto($p) === Costanti::FASE_PRIMO_OK) {
            $out[] = ['passo' => Costanti::FASE_PRIMO_OK, 'titolo' => Costanti::PRIMO_OK[0], 'esito' => $primoIl !== '' ? 'fatto' : 'non_fatto', 'quando' => $primoIl];
        }
        foreach (array_keys(Costanti::PASSAGGI) as $i => $fase) {
            [$titolo, , , $colonnaIl] = Costanti::PASSAGGI[$fase];
            // decisa_* di una richiesta respinta è il rifiuto, non un'approvazione del Direttore
            $fatto = !empty($p[$colonnaIl]) && !($fase === 'da_decidere' && $stato === 'respinta');
            if ($fatto) {
                $esito = 'fatto';
            } elseif ($posizione !== false) {
                $esito = $i === $posizione ? 'attesa' : ($i < $posizione ? 'saltato' : 'da_fare');
            } else {
                $esito = $stato === 'respinta' ? 'non_fatto' : 'saltato';
            }
            $out[] = ['passo' => $fase, 'titolo' => $titolo, 'esito' => $esito, 'quando' => $fatto ? (string) $p[$colonnaIl] : ''];
        }

        return $out;
    }

    /**
     * A quale passaggio è stata respinta; '' se non è respinta o se non l'ha respinta chi approva (dal pannello, senza data della decisione).
     * I rifiuti di prima della colonna respinta_fase si ricavano dai passaggi già fatti.
     *
     * @param array<string, mixed> $p
     */
    public static function passaggioDelRifiuto(array $p): string
    {
        if ((string) ($p['stato'] ?? '') !== 'respinta' || empty($p['decisa_il'])) {
            return '';
        }
        $fase = (string) ($p['respinta_fase'] ?? '');
        if (isset(Costanti::PASSAGGI[$fase]) || $fase === Costanti::FASE_PRIMO_OK) {
            return $fase;
        }

        return !empty($p['rivista_il']) ? 'da_decidere' : (!empty($p['primo_il']) ? 'da_rivedere' : 'da_approvare');
    }

    /**
     * Gli esiti con CHI ha fatto ogni passaggio, per la pagina di chi approva, la scheda del pannello e le email (chi ha respinto lo dice decisione()).
     *
     * @param array<string, mixed> $p la riga di pubblicazioni
     * @return list<array{passo: string, titolo: string, esito: string, chi: string, quando: string}>
     */
    public function storia(array $p): array
    {
        $passaggi = [Costanti::FASE_PRIMO_OK => Costanti::PRIMO_OK] + Costanti::PASSAGGI;
        $ids = [];
        foreach ($passaggi as [, , $colonnaDa]) {
            if (!empty($p[$colonnaDa])) {
                $ids[] = (int) $p[$colonnaDa];
            }
        }
        $nomi = $this->nomi($ids);
        $out = [];
        foreach (self::esiti($p) as $e) {
            $colonnaDa = $passaggi[$e['passo']][2];
            $out[] = [
                'passo' => $e['passo'], 'titolo' => $e['titolo'], 'esito' => $e['esito'],
                'chi' => $e['esito'] === 'fatto' ? ($nomi[(int) ($p[$colonnaDa] ?? 0)] ?? 'un approvatore') : '', 'quando' => $e['quando'],
            ];
        }

        return $out;
    }

    /**
     * Le ultime richieste decise (approvate dal Direttore o respinte), dalla più recente, con CHI ha deciso e QUANDO: è così che chi arriva dopo vede cosa è già stato fatto.
     * Solo quelle che la persona può leggere (PersonePubblicazioni::nelFlusso): chi è informato all'invio non vede le decisioni sulle voci degli altri.
     * Le richieste di prima dell'approvazione (nessuna decisione registrata) non ci sono.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     * @return list<array{id: int, titolo: string, richiedente: string, approvata: bool, chi: string, quando: string, motivo: string}>
     */
    public function decise(?array $utente, int $quante = 10): array
    {
        $righe = $this->db->righe(
            "SELECT p.*, TRIM(CONCAT(COALESCE(u.nome, ''), ' ', COALESCE(u.cognome, ''))) AS chi
             FROM pubblicazioni p LEFT JOIN utenti u ON u.id = p.decisa_da WHERE p.decisa_il IS NOT NULL ORDER BY p.decisa_il DESC, p.id DESC LIMIT 200"
        );
        $ruoli = $this->persone->ruoliDi($utente);   // una volta sola, non per ogni riga
        $out = [];
        foreach ($righe as $r) {
            if (!PersonePubblicazioni::leggibileCon($ruoli, $r)) {
                continue;
            }
            $out[] = [
                'id' => (int) $r['id'], 'titolo' => (string) $r['titolo'], 'richiedente' => (string) $r['richiedente'], 'approvata' => (string) $r['stato'] !== 'respinta',
                'chi' => (string) $r['chi'] !== '' ? (string) $r['chi'] : 'un approvatore', 'quando' => (string) $r['decisa_il'], 'motivo' => (string) $r['respinta_motivo'],
            ];
            if (count($out) >= max(1, min(50, $quante))) {
                break;
            }
        }

        return $out;
    }

    /**
     * Chi ha deciso in modo definitivo (il Direttore, o chiunque abbia respinto) e quando, per mostrarlo.
     *
     * @return array{chi: string, quando: string, approvata: bool, motivo: string}|null null se la richiesta non è ancora decisa (o è di prima dell'approvazione)
     */
    public function decisione(int $id): ?array
    {
        $r = $this->db->riga(
            "SELECT p.stato, p.decisa_il, p.respinta_motivo, TRIM(CONCAT(COALESCE(u.nome, ''), ' ', COALESCE(u.cognome, ''))) AS chi
             FROM pubblicazioni p LEFT JOIN utenti u ON u.id = p.decisa_da WHERE p.id = ? AND p.decisa_il IS NOT NULL",
            [$id]
        );

        return $r === null ? null : ['chi' => (string) $r['chi'] !== '' ? (string) $r['chi'] : 'un approvatore', 'quando' => (string) $r['decisa_il'], 'approvata' => $r['stato'] !== 'respinta', 'motivo' => (string) $r['respinta_motivo']];
    }

    /**
     * Chi ha inoltrato, quando e con che nota: solo per le richieste di prima (v159), che hanno ancora inoltrata_*.
     *
     * @return array{chi: string, quando: string, nota: string}|null null se la richiesta non è stata inoltrata
     */
    public function inoltro(int $id): ?array
    {
        $r = $this->db->riga(
            "SELECT p.inoltrata_il, p.inoltro_nota, TRIM(CONCAT(COALESCE(u.nome, ''), ' ', COALESCE(u.cognome, ''))) AS chi
             FROM pubblicazioni p LEFT JOIN utenti u ON u.id = p.inoltrata_da WHERE p.id = ? AND p.inoltrata_il IS NOT NULL",
            [$id]
        );

        return $r === null ? null : ['chi' => (string) $r['chi'] !== '' ? (string) $r['chi'] : 'un operatore', 'quando' => (string) $r['inoltrata_il'], 'nota' => (string) $r['inoltro_nota']];
    }

    // ───────────────────────────── Decidere ─────────────────────────────

    /**
     * Approva il passaggio in cui sta la richiesta.
     *
     * @param array<string, mixed> $utente la riga di utenti di chi approva
     * @param string $fase lo stato che la persona ha visto (il passaggio che sta approvando): se nel frattempo è cambiato non si decide niente
     */
    public function approva(int $id, array $utente, string $fase): Esito
    {
        return $this->decidi($id, $utente, $fase, true, '');
    }

    /**
     * Respinge la richiesta, in qualunque passaggio, con il motivo (obbligatorio).
     *
     * @param array<string, mixed> $utente la riga di utenti di chi respinge
     * @param string $fase lo stato che la persona ha visto
     */
    public function respingi(int $id, array $utente, string $motivo, string $fase): Esito
    {
        $motivo = trim(str_replace("\r\n", "\n", $motivo));
        if (($errore = self::erroreMotivo($motivo)) !== null) {
            return Esito::errore($errore);
        }

        return $this->decidi($id, $utente, $fase, false, $motivo);
    }

    /** Il motivo del rifiuto è obbligatorio e al massimo di MAX_MOTIVO caratteri. Ritorna l'errore da mostrare, null se va bene. */
    public static function erroreMotivo(string $motivo): ?string
    {
        $motivo = trim($motivo);
        if ($motivo === '') {
            return 'Scrivi il motivo per cui respingi la richiesta: lo leggerà chi l\'ha inviata.';
        }

        return mb_strlen($motivo) > Costanti::MAX_MOTIVO ? 'Il motivo è troppo lungo (massimo ' . Costanti::MAX_MOTIVO . ' caratteri).' : null;
    }

    /** @param array<string, mixed> $utente */
    private function decidi(int $id, array $utente, string $fase, bool $approva, string $motivo): Esito
    {
        if (!isset(Costanti::PASSAGGI[$fase])) {
            return Esito::errore('Non so quale passaggio stai decidendo: riapri la richiesta e riprova.');
        }
        if (!$this->puoApprovare($utente)) {
            return Esito::errore('Non sei tra le persone che approvano le richieste di pubblicazione.');
        }
        $p = $this->db->riga('SELECT * FROM pubblicazioni WHERE id = ?', [$id]);
        if ($p === null) {
            return Esito::errore('La richiesta non esiste più.');
        }
        // la persona ha visto un passaggio, la richiesta è già in un altro: non si decide quello dopo per sbaglio
        if ((string) $p['stato'] !== $fase) {
            return Esito::errore($this->giaDecisa($id, $fase));
        }
        if (!$this->puoDecidere($utente, $p)) {
            return Esito::errore('Non sei tra le persone che decidono ' . ($fase === 'da_rivedere' ? 'questo controllo' : 'questa approvazione finale') . '.');
        }
        $uid = (int) $utente['id'];
        $adesso = $this->orologio->adesso()->format('Y-m-d H:i:s');
        [$titolo, , $colonnaDa, $colonnaIl] = Costanti::PASSAGGI[$fase];

        try {
            if (!$approva) {
                // il rifiuto sta in decisa_*, di qualunque passaggio
                $n = $this->db->esegui(
                    "UPDATE pubblicazioni SET stato = 'respinta', decisa_da = ?, decisa_il = ?, respinta_motivo = ?, respinta_fase = ? WHERE id = ? AND stato = ?",
                    [$uid, $adesso, $motivo, $fase, $id, $fase]
                );
                $dopo = 'respinta';
            } elseif ($fase === 'da_decidere') {
                $n = $this->approvaIlDirettore($id, $uid, $adesso, $p);
                $dopo = 'ricevuta';
            } else {
                $dopo = $this->prossimoStato($fase);
                $n = $this->db->esegui(
                    "UPDATE pubblicazioni SET stato = ?, {$colonnaDa} = ?, {$colonnaIl} = ? WHERE id = ? AND stato = ?",
                    [$dopo, $uid, $adesso, $id, $fase]
                );
            }
        } catch (Throwable $e) {
            error_log('[Pubblicazioni] decisione non salvata: ' . $e->getMessage());
            $n = -1;
        }
        if ($n < 0) {
            return Esito::errore('Non è stato possibile salvare la decisione: riprova tra qualche minuto.');
        }
        if ($n === 0) {
            return Esito::errore($this->giaDecisa($id, $fase));
        }
        $this->audit->registra(
            $uid,
            'Richieste di pubblicazione: ' . ($approva ? 'approvata' : 'respinta'),
            ['id' => $id, 'titolo' => (string) $p['titolo'], 'passaggio' => $titolo] + ($approva ? [] : ['motivo' => $motivo]),
            $this->client->ip() ?? 'Sconosciuto'
        );

        return Esito::ok($approva ? match ($dopo) {
            'da_decidere' => 'Controllo fatto: la richiesta passa al Direttore.',
            default => 'Richiesta approvata: è nel file Excel e passa all\'ufficio comunicazione.',
        } : 'Richiesta respinta: il motivo arriverà a chi l\'ha inviata.');
    }

    /**
     * L'approvazione finale, tutta insieme: stato, entrata nel file Excel e colonne precompilate. Un solo UPDATE (con lo stato di partenza nella condizione) e le colonne vuote
     * riempite nella stessa transazione: se una cosa non riesce non si salva niente. Ritorna le righe toccate (0: l'ha già fatta un altro; -1: non riuscita).
     *
     * @param array<string, mixed> $p la riga letta prima
     */
    private function approvaIlDirettore(int $id, int $uid, string $adesso, array $p): int
    {
        return (int) $this->db->transazione(function () use ($id, $uid, $adesso, $p): int {
            $n = $this->db->esegui(
                "UPDATE pubblicazioni SET stato = 'ricevuta', decisa_da = ?, decisa_il = ?, respinta_motivo = '', nel_monitoraggio = 1, monitoraggio_dal = ?, monitoraggio_da = ?
                 WHERE id = ? AND stato = 'da_decidere'",
                [$uid, $adesso, $adesso, $uid, $id]
            );
            if ($n === 1 && !$this->repo->precompila($id, ServizioPubblicazioni::daPrecompilare($p))) {
                throw new RuntimeException('colonne precompilate non scritte');
            }

            return $n;
        });
    }

    /**
     * Cosa dire a chi ha provato a decidere (o a correggere) un passaggio che non è più quello della richiesta (o che un altro ha già deciso): chi ha fatto il passaggio e quando, o chi ha deciso la fine.
     * Si rilegge la riga dopo l'aggiornamento a vuoto. Pubblica perché la usa anche CorrezionePubblicazione.
     */
    public function giaDecisa(int $id, string $fase): string
    {
        $p = $this->db->riga('SELECT * FROM pubblicazioni WHERE id = ?', [$id]);
        if ($p === null) {
            return 'La richiesta non esiste più.';
        }
        $stato = (string) $p['stato'];
        $quando = static fn (string $d): string => date('d/m/Y \a\l\l\e H:i', (int) strtotime($d));
        if (!in_array($stato, Costanti::STATI_DI_ATTESA, true)) {
            $d = $this->decisione($id);
            if ($d !== null) {
                return 'Questa richiesta è già stata ' . ($d['approvata'] ? 'approvata' : 'respinta') . ' da ' . $d['chi'] . ' il ' . $quando($d['quando']) . '.';
            }

            return 'Questa richiesta non è più in attesa di approvazione (è ' . mb_strtolower(Costanti::STATI[$stato] ?? $stato) . ').';
        }
        // è ancora in attesa, ma in un altro passaggio: qualcuno ha fatto quello che la persona stava per fare
        if (isset(Costanti::PASSAGGI[$fase]) && $fase !== $stato) {
            [, $chi, $colonnaDa, $colonnaIl] = Costanti::PASSAGGI[$fase];
            if (!empty($p[$colonnaIl])) {
                $nome = $this->nomi([(int) $p[$colonnaDa]])[(int) $p[$colonnaDa]] ?? 'un altro';

                return 'Questo passaggio l\'ha già fatto ' . $nome . ' il ' . $quando((string) $p[$colonnaIl]) . ': ora la richiesta è «' . (Costanti::STATI[$stato] ?? $stato) . '». Ricarica la pagina.';
            }
        }

        return 'La richiesta è cambiata nel frattempo (ora è «' . (Costanti::STATI[$stato] ?? $stato) . '»). Ricarica la pagina.';
    }

    /**
     * I nomi («Nome Cognome») di alcuni account.
     *
     * @param list<int> $ids
     * @return array<int, string> id => nome
     */
    private function nomi(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->righe('SELECT id, nome, cognome FROM utenti WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids) as $u) {
            $n = trim(trim((string) ($u['nome'] ?? '')) . ' ' . trim((string) ($u['cognome'] ?? '')));
            $out[(int) $u['id']] = $n !== '' ? $n : 'un approvatore';
        }

        return $out;
    }
}
