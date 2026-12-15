<?php

declare(strict_types=1);

namespace App\Portale\Revisione;

use App\Auth\Abilitazioni\IdsGestori;
use App\Auth\UtenteRepository;
use App\Core\Database;
use App\Core\Orologio;
use App\Pubblicazioni\PersonePubblicazioni;
use App\SosAule\PersoneSos;

/**
 * Tutti i permessi «in più di un utente normale», una riga per persona e permesso (pagina Revisione dei permessi).
 * Ogni riga ha una chiave (es. «ruolo|1|12», «ambito|12|fsl|0») che RimozionePermessi usa per toglierlo: qui si legge soltanto.
 *
 * Non ci sono, perché non sono permessi: gli elenchi di sola notifica delle pubblicazioni e gli incarichi di tutorato.
 * «togli» a falso: per quel tipo non c'è un'operazione che lo tolga (il proprietario di un modulo MyForms). «persona_vera» a falso: la riga non è
 * di una persona (una password dei verbali).
 */
final class RaccoltaPermessi
{
    /** Chi non accede da più di tanti mesi è evidenziato. */
    public const MESI_FERMO = 12;

    /** @var array<int, array<string, mixed>> */
    private array $utenti = [];
    /** @var array<string, int> */
    private array $perEmail = [];
    /** @var array<string, int> */
    private array $perPersona = [];
    /** @var list<array<string, mixed>> */
    private array $righe = [];

    public function __construct(private readonly Database $db, private readonly Orologio $orologio)
    {
    }

    /** @return list<array{chiave: string, utente_id: int, persona: string, email: string, permesso: string, dal: string, ultimo_accesso: string, fermo: bool, togli: bool, persona_vera: bool}> in ordine di persona */
    public function tutti(): array
    {
        $this->caricaUtenti();
        $this->righe = [];

        $this->ruoli();
        $this->aree();
        $this->attivita();
        $this->perimetri();
        $this->inAttesa();
        $this->uffici();
        $this->consigli();
        $this->risorse();
        $this->sos();
        $this->pubblicazioni();
        $this->forms();
        $this->referenti();
        $this->verbali();
        $this->sostituzioni();

        usort($this->righe, static fn (array $a, array $b): int => [mb_strtolower($a['persona']), $a['permesso']] <=> [mb_strtolower($b['persona']), $b['permesso']]);

        return $this->righe;
    }

    /** @return array<string, mixed>|null la riga con quella chiave, tra i permessi di adesso */
    public function riga(string $chiave): ?array
    {
        foreach ($this->tutti() as $r) {
            if ($r['chiave'] === $chiave) {
                return $r;
            }
        }

        return null;
    }

    private function caricaUtenti(): void
    {
        $this->utenti = $this->perEmail = $this->perPersona = [];
        foreach ($this->db->righe('SELECT * FROM utenti ORDER BY id') as $u) {
            $id = (int) $u['id'];
            $this->utenti[$id] = $u;
            $email = mb_strtolower(trim((string) ($u['email'] ?? '')));
            if ($email !== '') {
                $this->perEmail[$email] ??= $id;
            }
            $pid = trim((string) ($u['persona_id'] ?? ''));
            if ($pid !== '') {
                $this->perPersona[$pid] ??= $id;
            }
        }
        // ultimo accesso: il più recente tra quello salvato sull'utente e il registro degli accessi
        foreach ($this->db->righe('SELECT utente_id, MAX(created_at) AS ultimo FROM log_accessi GROUP BY utente_id') as $r) {
            $id = (int) $r['utente_id'];
            if (isset($this->utenti[$id]) && (string) $r['ultimo'] > (string) ($this->utenti[$id]['ultimo_accesso'] ?? '')) {
                $this->utenti[$id]['ultimo_accesso'] = $r['ultimo'];
            }
        }
    }

    /** Una riga: per l'account $uid, oppure (0) per una persona della lista che non ha ancora un account. */
    private function aggiungi(string $chiave, int $uid, string $permesso, string $dal = '', string $nome = '', string $email = '', bool $togli = true): void
    {
        $u = $this->utenti[$uid] ?? null;
        if ($u !== null) {
            $nome = trim((string) ($u['cognome'] ?? '') . ' ' . (string) ($u['nome'] ?? '')) ?: $nome;
            $email = trim((string) ($u['email'] ?? '')) ?: $email;
        }
        $ultimo = (string) ($u['ultimo_accesso'] ?? '');
        $this->righe[] = [
            'chiave' => $chiave,
            'utente_id' => $u !== null ? $uid : 0,
            'persona' => trim($nome) !== '' ? trim($nome) : ($email !== '' ? $email : 'utente ' . $uid),
            'email' => $email,
            'permesso' => $permesso,
            'dal' => $dal,
            'ultimo_accesso' => $ultimo,
            'fermo' => $this->fermo($ultimo),
            'togli' => $togli,
            'persona_vera' => true,
        ];
    }

    private function fermo(string $ultimo): bool
    {
        return $ultimo === '' || $ultimo < $this->orologio->adesso()->modify('-' . self::MESI_FERMO . ' months')->format('Y-m-d H:i:s');
    }

    private function accountDi(mixed $personaId, mixed $email = ''): int
    {
        $pid = trim((string) $personaId);
        $email = mb_strtolower(trim((string) $email));

        return ($pid !== '' ? ($this->perPersona[$pid] ?? 0) : 0) ?: ($email !== '' ? ($this->perEmail[$email] ?? 0) : 0);
    }

    // ───────────────────────── Le fonti ─────────────────────────

    private function ruoli(): void
    {
        $gruppo = (string) ($this->db->valore('SELECT nome FROM ruoli WHERE id = 2') ?? 'Gestore');
        foreach ($this->utenti as $id => $u) {
            $secondari = array_map('trim', explode(',', (string) ($u['ruoli_secondari'] ?? '')));
            foreach ([1 => 'Amministratore del portale', 2 => 'Gruppo «' . $gruppo . '»'] as $ruolo => $nome) {
                if ((int) ($u['ruolo_id'] ?? 0) === $ruolo || in_array((string) $ruolo, $secondari, true)) {
                    $this->aggiungi("ruolo|$ruolo|$id", $id, $nome);
                }
            }
        }
    }

    private function aree(): void
    {
        foreach ($this->db->righe('SELECT id, titolo, gestore_utente_id, gestori_utenti_ids, permessi_gestori_json FROM pagine_eventi') as $a) {
            foreach (IdsGestori::daCampi($a['gestore_utente_id'], $a['gestori_utenti_ids'], $a['permessi_gestori_json']) as $uid) {
                if (isset($this->utenti[$uid])) {
                    $this->aggiungi('area|' . (int) $a['id'] . "|$uid", $uid, 'Gestore dell\'area «' . $a['titolo'] . '»' . self::cosaPuo($a['permessi_gestori_json'], $uid));
                }
            }
        }
    }

    private function attivita(): void
    {
        $righe = $this->db->righe('SELECT e.id, e.pagina_id, e.titolo, e.archiviato, e.gestori_utenti_ids, e.permessi_gestori_json, p.titolo AS area
            FROM eventi e LEFT JOIN pagine_eventi p ON p.id = e.pagina_id');
        foreach ($righe as $e) {
            foreach (IdsGestori::daCampi(0, $e['gestori_utenti_ids'], $e['permessi_gestori_json']) as $uid) {
                if (isset($this->utenti[$uid])) {
                    $this->aggiungi('attivita|' . (int) $e['id'] . '|' . (int) $e['pagina_id'] . "|$uid", $uid,
                        'Gestore dell\'attività «' . $e['titolo'] . '»' . ($e['area'] !== null ? ' (area ' . $e['area'] . ')' : '')
                        . ((int) $e['archiviato'] === 1 ? ' [archiviata]' : '') . self::cosaPuo($e['permessi_gestori_json'], $uid));
                }
            }
        }
    }

    /** « — iscritti, sondaggi»: i permessi scritti nel JSON del gestore (niente se è «full» o non c'è). */
    private static function cosaPuo(mixed $json, int $uid): string
    {
        $perm = json_decode((string) $json ?: '{}', true);
        $suoi = is_array($perm) && is_array($perm[$uid] ?? null) ? array_map('strval', $perm[$uid]) : [];

        return !$suoi || in_array('full', $suoi, true) ? '' : ' — solo ' . implode(', ', $suoi);
    }

    private function perimetri(): void
    {
        $tipi = defined('TIPI_AMBITO') ? TIPI_AMBITO : [];
        $righe = $this->db->righe('SELECT a.utente_id, a.tipo, a.pagina_id, a.created_at, p.titolo AS area
            FROM abilitazioni_ambito a LEFT JOIN pagine_eventi p ON p.id = a.pagina_id');
        foreach ($righe as $r) {
            $uid = (int) $r['utente_id'];
            if (isset($this->utenti[$uid])) {
                $tipo = (string) $r['tipo'];
                $this->aggiungi("ambito|$uid|$tipo|" . (int) $r['pagina_id'], $uid,
                    ($tipi[$tipo] ?? $tipo) . ((int) $r['pagina_id'] > 0 && $r['area'] !== null ? ' — area «' . $r['area'] . '»' : ''), (string) $r['created_at']);
            }
        }
    }

    private function inAttesa(): void
    {
        $righe = $this->db->righe('SELECT a.id, a.email, a.persona_id, a.nominativo, a.created_at, p.titolo AS area
            FROM abilitazioni_attesa a LEFT JOIN pagine_eventi p ON p.id = a.pagina_id');
        foreach ($righe as $r) {
            $this->aggiungi('attesa|' . (int) $r['id'], $this->accountDi($r['persona_id'], $r['email']),
                'Abilitazione in attesa del primo accesso' . ($r['area'] !== null ? ' — area «' . $r['area'] . '»' : ''),
                (string) $r['created_at'], (string) $r['nominativo'], (string) $r['email']);
        }
    }

    private function uffici(): void
    {
        $risorse = [];
        foreach ($this->db->righe('SELECT ru.ufficio_id, r.nome FROM risorse_uffici ru JOIN risorse r ON r.id = ru.risorsa_id ORDER BY r.nome') as $r) {
            $risorse[(int) $r['ufficio_id']][] = (string) $r['nome'];
        }
        $righe = $this->db->righe('SELECT up.id, up.ufficio_id, up.persona_id, up.email, up.nominativo, up.creato_il, u.nome AS ufficio
            FROM uffici_persone up JOIN uffici u ON u.id = up.ufficio_id');
        foreach ($righe as $r) {
            $sue = $risorse[(int) $r['ufficio_id']] ?? [];
            $this->aggiungi('ufficio|' . (int) $r['id'], $this->accountDi($r['persona_id'], $r['email']),
                'Ufficio «' . $r['ufficio'] . '»' . ($sue ? ' (gestisce: ' . implode(', ', $sue) . ')' : ''),
                (string) $r['creato_il'], (string) $r['nominativo'], (string) $r['email']);
        }
    }

    private function consigli(): void
    {
        $righe = $this->db->righe("SELECT cp.id, cp.persona_id, cp.email, cp.nominativo, cp.creato_il, c.nome AS consiglio
            FROM didattica_consigli_persone cp JOIN didattica_consigli c ON c.id = cp.consiglio_id WHERE cp.ruolo = 'referente'");
        foreach ($righe as $r) {
            $this->aggiungi('consiglio|' . (int) $r['id'], $this->accountDi($r['persona_id'], $r['email']),
                'Referente del consiglio «' . $r['consiglio'] . '»', (string) $r['creato_il'], (string) $r['nominativo'], (string) $r['email']);
        }
    }

    private function risorse(): void
    {
        $righe = $this->db->righe('SELECT rr.id, rr.persona_id, rr.email, rr.nominativo, rr.creato_il, r.nome AS risorsa
            FROM risorse_responsabili rr JOIN risorse r ON r.id = rr.risorsa_id');
        foreach ($righe as $r) {
            $this->aggiungi('risorsa|' . (int) $r['id'], $this->accountDi($r['persona_id'], $r['email']),
                'Responsabile della risorsa «' . $r['risorsa'] . '»', (string) $r['creato_il'], (string) $r['nominativo'], (string) $r['email']);
        }
    }

    private function sos(): void
    {
        $righe = $this->db->righe('SELECT s.ambito, s.aula_id, s.persona_id, s.nominativo, s.aggiunto_il, a.nome AS aula
            FROM sos_referenti s LEFT JOIN sos_aule a ON a.id = s.aula_id');
        foreach ($righe as $r) {
            $pid = (string) $r['persona_id'];
            $this->aggiungi('sosref|' . $r['ambito'] . '|' . (int) $r['aula_id'] . "|$pid", $this->accountDi($pid),
                $r['ambito'] === PersoneSos::AULA ? 'SOS aule: referente dell\'aula «' . $r['aula'] . '»' : 'SOS aule: responsabile di riserva (tutte le aule)',
                (string) $r['aggiunto_il'], (string) $r['nominativo']);
        }

        // studenti part-time: l'account è quello con la stessa matricola da studente, oppure con l'email verificata
        $perMatricola = $perVerificata = [];
        foreach ($this->utenti as $id => $u) {
            $m = PersoneSos::matricolaPulita((string) ($u['matricola_studente'] ?? ''));
            if ($m !== '') {
                $perMatricola[$m] ??= $id;
            }
            $e = UtenteRepository::emailVerificata($u);
            if ($e !== null) {
                $perVerificata[$e] ??= $id;
            }
        }
        $oggi = $this->orologio->adesso()->format('Y-m-d');
        foreach ($this->db->righe('SELECT * FROM sos_studenti WHERE attivo = 1 AND (al IS NULL OR al >= ?)', [$oggi]) as $s) {
            $uid = $perMatricola[PersoneSos::matricolaPulita((string) ($s['matricola'] ?? ''))]
                ?? $perVerificata[mb_strtolower(trim((string) ($s['email'] ?? '')))] ?? 0;
            $this->aggiungi('sosstud|' . (int) $s['id'], $uid, 'SOS aule: studente part-time', (string) $s['aggiunto_il'],
                trim($s['cognome'] . ' ' . $s['nome']), (string) ($s['email'] ?? ''));
        }
    }

    private function pubblicazioni(): void
    {
        // solo le liste che danno la possibilità di fare qualcosa: chi lavora e chi è informato alla fine ricevono soltanto email (gli informati all'invio possono aprire le richieste)
        $liste = [
            'approvatore' => 'Legge per conoscenza le richieste di pubblicazione',
            'revisore' => 'Controlla e corregge le richieste di pubblicazione',
            'direttore' => 'Approvazione finale (Direttore) delle richieste di pubblicazione',
        ];
        foreach ($this->db->righe("SELECT ruolo, persona_id, nominativo, destinatari, aggiunta_il FROM pubblicazioni_persone WHERE ruolo IN ('approvatore', 'revisore', 'direttore')") as $r) {
            $pid = (string) $r['persona_id'];
            $ruolo = (string) $r['ruolo'];
            $descrizione = $liste[$ruolo];
            if ($ruolo === 'approvatore' && ($voci = PersonePubblicazioni::nomiVoci(PersonePubblicazioni::voci((string) $r['destinatari']))) !== []) {
                $descrizione .= ' (' . implode(', ', $voci) . ')'; // chi è informato all'invio lo è solo per alcune voci: la revisione le mostra
            }
            $this->aggiungi("pubbl|$ruolo|$pid", $this->accountDi($pid), $descrizione, (string) $r['aggiunta_il'], (string) $r['nominativo']);
        }
    }

    private function forms(): void
    {
        foreach ($this->db->righe('SELECT id, titolo, proprietario_id, creato_il FROM forms') as $f) {
            $uid = (int) $f['proprietario_id'];
            if (isset($this->utenti[$uid])) {
                $this->aggiungi('formprop|' . (int) $f['id'] . "|$uid", $uid, 'Proprietario del modulo MyForms «' . $f['titolo'] . '»', (string) $f['creato_il'], togli: false);
            }
        }
        foreach ($this->db->righe('SELECT g.form_id, g.utente_id, f.titolo FROM forms_gestori g JOIN forms f ON f.id = g.form_id') as $r) {
            $uid = (int) $r['utente_id'];
            if (isset($this->utenti[$uid])) {
                $this->aggiungi('form|' . (int) $r['form_id'] . "|$uid", $uid, 'Co-gestore del modulo MyForms «' . $r['titolo'] . '»');
            }
        }
    }

    /** I referenti scritti nelle schede di eventi e progetti (progetti_dettagli.referenti_json): una riga per persona, ruolo e attività. */
    private function referenti(): void
    {
        $righe = $this->db->righe('SELECT e.id, e.titolo, e.tipo, e.archiviato, d.referenti_json FROM progetti_dettagli d JOIN eventi e ON e.id = d.evento_id
            WHERE d.referenti_json IS NOT NULL');
        foreach ($righe as $e) {
            $visti = [];
            foreach (json_decode((string) $e['referenti_json'], true) ?: [] as $rf) {
                if (!is_array($rf)) {
                    continue;
                }
                $impronta = self::improntaReferente($rf);
                if (isset($visti[$impronta])) {
                    continue;
                }
                $visti[$impronta] = true;
                $ruolo = trim((string) ($rf['ruolo'] ?? '')) ?: 'Referente';
                $this->aggiungi('referente|' . (int) $e['id'] . "|$impronta", $this->accountDi($rf['persona_id'] ?? '', $rf['email'] ?? ''),
                    $ruolo . ($e['tipo'] === 'progetto' ? ' del progetto «' : ' dell\'evento «') . $e['titolo'] . '»' . ((int) $e['archiviato'] === 1 ? ' [archiviato]' : ''),
                    '', (string) ($rf['nome'] ?? ''), (string) ($rf['email'] ?? ''));
            }
        }
    }

    /** Il JSON dei referenti di un'attività, '' se non ne ha. */
    public function referentiDi(int $eventoId): string
    {
        return (string) $this->db->valore('SELECT referenti_json FROM progetti_dettagli WHERE evento_id = ?', [$eventoId]);
    }

    /** @param array<string, mixed> $r una voce di referenti_json: la stessa persona con lo stesso ruolo ha la stessa impronta */
    public static function improntaReferente(array $r): string
    {
        return substr(sha1((string) json_encode(array_map(static fn (string $k): string => mb_strtolower(trim((string) ($r[$k] ?? ''))), ['persona_id', 'email', 'nome', 'ruolo']))), 0, 16);
    }

    /** Le password ancora valide per leggere i verbali (verbali_accessi): non sono di una persona, l'ultimo accesso è quello fatto con la password. */
    private function verbali(): void
    {
        $oggi = $this->orologio->adesso()->format('Y-m-d');
        foreach ($this->db->righe('SELECT * FROM verbali_accessi WHERE attivo = 1 AND (scade_il IS NULL OR scade_il >= ?)', [$oggi]) as $a) {
            $ultimo = (string) ($a['ultimo_accesso_il'] ?? '');
            $this->righe[] = [
                'chiave' => 'verbali|' . (int) $a['id'],
                'utente_id' => 0,
                'persona' => 'Password dei verbali «' . $a['etichetta'] . '»',
                'email' => '',
                'permesso' => 'Legge i verbali con la password — ' . ($a['scade_il'] !== null ? 'scade il ' . date('d/m/Y', (int) strtotime((string) $a['scade_il'])) : 'senza scadenza'),
                'dal' => (string) $a['creato_il'],
                'ultimo_accesso' => $ultimo,
                'fermo' => $this->fermo($ultimo),
                'togli' => true,
                'persona_vera' => false,
            ];
        }
    }

    /** Sostituzioni degli operatori non ancora finite: il permesso è di chi sostituisce. */
    private function sostituzioni(): void
    {
        $operatori = [];
        foreach ($this->db->righe('SELECT op_id, persona_id, email, nominativo FROM uffici_persone WHERE op_id IS NOT NULL ORDER BY id') as $o) {
            $operatori[(int) $o['op_id']] ??= $o;
        }
        foreach ($this->db->righe('SELECT * FROM operatori_sostituzioni WHERE al >= ?', [$this->orologio->adesso()->format('Y-m-d')]) as $s) {
            $chi = $operatori[(int) $s['sostituto_op_id']] ?? ['persona_id' => '', 'email' => '', 'nominativo' => '(operatore tolto)'];
            $assente = (string) ($operatori[(int) $s['op_id']]['nominativo'] ?? '(operatore tolto)');
            $this->aggiungi('sostituzione|' . (int) $s['id'], $this->accountDi($chi['persona_id'], $chi['email']),
                'Sostituisce ' . $assente . ' nella Didattica dal ' . date('d/m/Y', (int) strtotime((string) $s['dal'])) . ' al ' . date('d/m/Y', (int) strtotime((string) $s['al'])),
                (string) $s['creata_il'], (string) $chi['nominativo'], (string) $chi['email']);
        }
    }
}
