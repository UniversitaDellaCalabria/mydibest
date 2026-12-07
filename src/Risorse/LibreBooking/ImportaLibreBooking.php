<?php

declare(strict_types=1);

namespace App\Risorse\LibreBooking;

use App\Anagrafi\PersonaRepository;
use App\Anagrafi\Testi;
use App\Core\Database;
use App\Core\File;
use App\Core\Orologio;
use App\Eventi\AreaRepository;
use App\Risorse\AllegatiRichieste;
use App\Risorse\DiarioBordoRepository;
use App\Risorse\ResponsabileRisorsaRepository;
use App\Risorse\RichiestaRisorsaRepository;
use App\Risorse\RisorsaRepository;
use App\Risorse\ServizioDiarioBordo;
use DateTimeImmutable;
use DateTimeZone;
use mysqli_result;
use RuntimeException;
use Throwable;

/**
 * Importazione da LibreBooking 4.3 (PrenotaDiBEST) nel modulo Risorse (passo R6). LibreBooking sta sullo stesso server: si legge il suo database con
 * la stessa connessione del portale, con il nome del database davanti alle tabelle (`prenotazioni`.resources). Lo lancia strumenti/importa_librebooking.php.
 *
 * Cosa fa, un calendario di LibreBooking alla volta (ognuno in una transazione sua: se qualcosa va storto quell'area non resta a metà):
 * - calendario → AREA di tipo «calendario» (creata come admin/nuova_area.php: nascosta, con la voce di menu nascosta; se esiste già un'area con quel titolo
 *   si riusa). Laboratori a costo orario → «Laboratori a ore», Laboratori a Campioni → «Laboratori a campioni», AULE → «Aule», Parco Auto → «Parco auto».
 *   OPENLAB e Welcome Week non si importano.
 * - risorsa → RISORSA (nome, descrizione, luogo, colore, approvazione, attiva, email di contatto, orari dal layout del calendario, modalità dell'area, chi può
 *   prenotare dai gruppi), REFERENTI (i membri del gruppo amministratore, abbinati all'anagrafe per email: chi non c'è va nel rapporto), CAMPI del modulo (gli
 *   attributi delle prenotazioni validi per quella risorsa).
 * - prenotazioni NON ANCORA FINITE (per le auto anche lo storico dal giorno indicato): laboratori a ore e aule → prenotazioni; laboratori a campioni → RICHIESTE
 *   («inviata» se in attesa, «presa in carico» con la consegna alla data di fine se approvata) con i loro file; auto → prenotazioni «dal… al…» con check-in e check-out
 *   e il diario (una tratta, più le segnalazioni nella testata). Le indisponibilità (blackout) non finite diventano indisponibilità della risorsa.
 * - Una prenotazione che in MyDiBEST si accavallerebbe o finirebbe fuori dalle regole si importa LO STESSO (sono dati veri) e va nel rapporto.
 *
 * Ripetibile: librebooking_corrispondenze ricorda l'id di LibreBooking di ogni calendario, risorsa e prenotazione importati; una seconda esecuzione salta quello
 * che c'è già e importa solo il nuovo. La prova a secco (senza esegui) fa tutto davvero dentro la transazione e poi la annulla: i numeri sono quelli veri e non resta
 * niente (file allegati: si controlla che si trovino, non si copiano). NESSUNA EMAIL parte: l'importazione non usa mai le notifiche. Per non far partire dopo, dal
 * cron, i promemoria su prenotazioni già finite, quelle importate come passate hanno già il promemoria «dato» (promemoria_inviato, diario_promemoria_il con diario_promemoria_n al massimo, D3, e, per i
 * mezzi non riconsegnati, riconsegna_avviso_il con una data lontana).
 *
 * Gli utenti si abbinano per email SOLO se l'email dell'account è quella di Ateneo o è stata verificata: un'email scritta a mano e mai confermata non basta (chi si
 * scrive l'email di un collega non è il collega). Senza account la prenotazione tiene nome, cognome ed email. Le date di LibreBooking sono in UTC (Valori::daUtc).
 */
final class ImportaLibreBooking
{
    /** Calendario di LibreBooking (schedule_id) => area di MyDiBEST. L'ordine è quello dell'importazione. */
    public const CALENDARI = [
        5 => ['titolo' => 'Laboratori a ore', 'slug' => 'laboratori_a_ore', 'modalita' => 'orario', 'tipo' => 'laboratorio'],
        4 => ['titolo' => 'Laboratori a campioni', 'slug' => 'laboratori_a_campioni', 'modalita' => 'richiesta', 'tipo' => 'laboratorio'],
        7 => ['titolo' => 'Aule', 'slug' => 'aule', 'modalita' => 'orario', 'tipo' => 'aula'],
        3 => ['titolo' => 'Parco auto', 'slug' => 'parco_auto', 'modalita' => 'periodo', 'tipo' => 'veicolo'],
    ];

    /** Chi ha scritto le tratte, le indisponibilità e i messaggi importati. */
    public const MARCA = 'PrenotaDiBEST';

    /** Una data lontana: un mezzo importato come già finito e mai riconsegnato in LibreBooking non fa partire le email «da riconsegnare». */
    private const NESSUN_AVVISO = '2099-12-31';

    private const SLOT_MINUTI = 60;
    private const SLOT_DI_FILA = 12;

    private Rapporto $rapporto;
    private string $lb = '';
    private bool $provaASecco = true;
    private ?string $cartellaFile = null;
    private string $storicoAuto = '';
    private DateTimeImmutable $adesso;

    /** @var list<string> file copiati nell'area in corso (si tolgono se l'area si annulla) */
    private array $copiati = [];

    /** @var array<int, array<string, mixed>> utenti di LibreBooking per id */
    private array $utentiLb = [];

    /** @var array<string, ?array<string, mixed>> account di MyDiBEST per email */
    private array $accountPerEmail = [];

    /** @var list<array<string, mixed>> attributi delle prenotazioni di LibreBooking */
    private array $attributi = [];

    public function __construct(
        private readonly Database $db,
        private readonly Orologio $orologio,
        private readonly AreaRepository $aree,
        private readonly RisorsaRepository $risorse,
        private readonly ResponsabileRisorsaRepository $responsabili,
        private readonly PersonaRepository $persone,
        private readonly DiarioBordoRepository $diario,
        private readonly RichiestaRisorsaRepository $richieste,
        private readonly AllegatiRichieste $allegati,
        private readonly string $radiceSito
    ) {
        $this->rapporto = new Rapporto();
        $this->adesso = $orologio->adesso();
    }

    /**
     * @param array{db: string, esegui?: bool, storico_auto_dal?: string, file_lb?: ?string, anonimo?: bool} $opzioni
     * @throws RuntimeException se il database di LibreBooking non si legge
     */
    public function importa(array $opzioni): Rapporto
    {
        $this->rapporto = new Rapporto((bool) ($opzioni['anonimo'] ?? false));
        $this->provaASecco = !($opzioni['esegui'] ?? false);
        $this->adesso = $this->orologio->adesso();
        $nome = (string) ($opzioni['db'] ?? '');
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $nome) !== 1) {
            throw new RuntimeException('Il nome del database di LibreBooking non è valido (solo lettere, numeri e trattino basso).');
        }
        $this->lb = '`' . $nome . '`.';
        $file = isset($opzioni['file_lb']) ? rtrim((string) $opzioni['file_lb'], '/\\') : '';
        $this->cartellaFile = $file !== '' ? $file : null;
        $this->storicoAuto = (string) ($opzioni['storico_auto_dal'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->storicoAuto) !== 1) {
            $this->storicoAuto = ((int) $this->locale()->format('Y') - 1) . '-01-01';
        }
        $this->utentiLb = [];
        $this->accountPerEmail = [];
        $this->controllaLibreBooking($nome);

        $this->rapporto->titolo('Importazione da LibreBooking (' . $nome . ')');
        $this->rapporto->riga($this->provaASecco ? 'PROVA A SECCO: non si scrive niente (tutto si fa e poi si annulla).' : 'ESECUZIONE VERA.');
        $this->rapporto->riga('Adesso: ' . $this->locale()->format('d/m/Y H:i') . ' (ora d\'Italia). Storico delle auto dal ' . date('d/m/Y', (int) strtotime($this->storicoAuto)) . '.');
        $this->rapporto->riga('Nessuna email parte durante l\'importazione.');
        $this->attributi = $this->leggi('SELECT * FROM ' . $this->lb . 'custom_attributes WHERE attribute_category = 1 ORDER BY sort_order, custom_attribute_id');

        foreach (self::CALENDARI as $sid => $conf) {
            $this->area($sid, $conf);
        }
        $this->amministratori();
        $this->rapporto->titolo('Fine');
        $this->rapporto->riga($this->provaASecco ? 'Prova a secco finita: non è stato scritto niente.' : 'Importazione finita.');

        return $this->rapporto;
    }

    // ───────────────────────────── Un calendario, una transazione ─────────────────────────────

    /** @param array<string, string> $conf */
    private function area(int $sid, array $conf): void
    {
        $prima = clone $this->rapporto;
        $this->copiati = [];
        $conn = $this->db->mysqli();
        $conn->begin_transaction();
        try {
            $this->importaArea($sid, $conf);
            if ($this->provaASecco) {
                $conn->rollback();
                $this->togliCopiati();
            } else {
                $conn->commit();
            }
        } catch (Throwable $e) {
            $conn->rollback();
            $this->togliCopiati();
            $this->rapporto = $prima;
            $this->rapporto->titolo('Area «' . $conf['titolo'] . '» NON importata');
            $this->rapporto->riga('Errore: ' . $e->getMessage() . ' — l\'area non è stata toccata.');
            $this->rapporto->conta('aree non importate (errore)');
            $this->rapporto->problema('Area non importata', $conf['titolo'] . ': ' . $e->getMessage());
        }
    }

    private function togliCopiati(): void
    {
        foreach ($this->copiati as $percorso) {
            File::togli($this->radiceSito . '/' . $percorso);
        }
        $this->copiati = [];
    }

    /** @param array<string, string> $conf */
    private function importaArea(int $sid, array $conf): void
    {
        $this->rapporto->titolo('Area «' . $conf['titolo'] . '» (calendario ' . $sid . ' di LibreBooking)');
        $calendario = $this->leggi('SELECT * FROM ' . $this->lb . 'schedules WHERE schedule_id = ?', [$sid])[0] ?? null;
        if ($calendario === null) {
            $this->rapporto->riga('Il calendario ' . $sid . ' non c\'è in LibreBooking: salto.');
            $this->rapporto->problema('Calendario mancante', 'schedule_id ' . $sid . ' (' . $conf['titolo'] . ')');

            return;
        }
        $areaId = $this->areaPer($sid, $conf);
        $risorseLb = $this->leggi('SELECT * FROM ' . $this->lb . 'resources WHERE schedule_id = ? ORDER BY COALESCE(sort_order, 0), resource_id', [$sid]);
        $this->rapporto->riga(count($risorseLb) . ' risorse in LibreBooking.');

        // Gli orari: dal layout del calendario (solo per le risorse a ore)
        $orari = [];
        $troppe = 0;
        if ($conf['modalita'] === 'orario') {
            $blocchi = $this->leggi('SELECT day_of_week, availability_code, start_time, end_time FROM ' . $this->lb . 'time_blocks WHERE layout_id = ? ORDER BY start_time', [(int) ($calendario['layout_id'] ?? 0)]);
            $orari = Valori::fasce($blocchi, $troppe);
            if ($troppe > 0) {
                $this->rapporto->problema('Orari', 'Il layout del calendario ' . $sid . ' ha ' . $troppe . ' fasce oltre la seconda in qualche giorno: il portale ne ha al massimo due al giorno, le altre non sono state riportate.');
            }
            if ($orari === []) {
                $this->rapporto->problema('Orari', 'Il layout del calendario ' . $sid . ' non ha fasce prenotabili: le risorse a ore non hanno orari (il referente li scrive da «Gestisci la risorsa»).');
            }
        }

        $idRisorse = [];     // id LibreBooking => id MyDiBEST (solo risorse presenti)
        $campiDi = [];       // id MyDiBEST => ['campi' => …, 'attributi' => …]
        foreach ($risorseLb as $r) {
            $idLb = (int) $r['resource_id'];
            $info = $this->risorsa($r, $areaId, $conf, $orari);
            if ($info === null) {
                continue;
            }
            $idRisorse[$idLb] = $info['id'];
            $campiDi[$info['id']] = $info['campi'];
        }

        $this->indisponibilita($areaId, $idRisorse);
        if ($conf['modalita'] === 'richiesta') {
            $this->richiesteDaPrenotazioni($sid, $idRisorse, $campiDi);
        } else {
            $this->prenotazioni($sid, $conf, $idRisorse, $campiDi);
        }
    }

    // ───────────────────────────── Area ─────────────────────────────

    /** @param array<string, string> $conf */
    private function areaPer(int $sid, array $conf): int
    {
        $gia = $this->corrispondenza('calendario', $sid);
        if ($gia !== null) {
            if ($this->db->riga('SELECT id FROM pagine_eventi WHERE id = ?', [$gia]) !== null) {
                $this->rapporto->riga('Area già importata (id ' . $gia . '): la riuso.');
                $this->rapporto->conta('aree riusate');

                return $gia;
            }
            throw new RuntimeException('l\'area importata prima (id ' . $gia . ') non c\'è più: tolgila dalle corrispondenze o rimettila');
        }
        $id = (int) $this->db->valore("SELECT id FROM pagine_eventi WHERE LOWER(titolo) = LOWER(?) AND tipo_area = 'calendario' ORDER BY id LIMIT 1", [$conf['titolo']]);
        if ($id > 0) {
            $this->segnaCorrispondenza('calendario', $sid, $id);
            $this->rapporto->riga('Esiste già un\'area con questo titolo (id ' . $id . '): la riuso.');
            $this->rapporto->conta('aree riusate');

            return $id;
        }
        // Come admin/nuova_area.php: l'area nasce NASCOSTA, con la voce di menu nascosta; si pubblicano quando sono pronte
        $slug = $this->slugLibero($conf['slug']);
        $hero = '<strong style="color: #0056B3;">Benvenuto/a a ' . htmlspecialchars($conf['titolo']) . ':</strong> scegli la risorsa e prenota uno slot libero.';
        $id = $this->aree->crea([
            'titolo' => $conf['titolo'], 'slug' => $slug, 'sottotitolo' => '', 'colore_primario' => '#0056B3', 'colore_secondario' => '#0056B3', 'layout_template' => 'grid',
            'num_colonne' => 2, 'larghezza_contenitore' => '85%', 'spazio_card' => 30, 'limite_iscrizioni' => 'nessuno', 'chiedi_matricola' => 1, 'mostra_in_home' => 1,
        ], $hero);
        $this->aree->impostaTipo($id, 'calendario');
        $this->aree->creaVoceMenu(0, $conf['titolo'], $slug . '.php');
        $this->segnaCorrispondenza('calendario', $sid, $id);
        $this->rapporto->riga('Area creata (id ' . $id . ', indirizzo «' . $slug . '.php»): nascosta al pubblico, con la voce di menu nascosta.');
        $this->rapporto->conta('aree create');

        return $id;
    }

    /** Un indirizzo che non coincide con un file, una cartella o un'altra area del sito (le stesse regole di nuova_area.php). */
    private function slugLibero(string $base): string
    {
        for ($n = 1; $n <= 20; ++$n) {
            $slug = $n === 1 ? $base : $base . '_' . $n;
            $occupato = str_ends_with($slug, '_archivio') || $this->fileOccupato($slug . '.php') || $this->fileOccupato($slug . '_archivio.php')
                || is_dir($this->radiceSito . '/' . $slug) || $this->aree->esisteSlug($slug);
            if (!$occupato) {
                if ($n > 1) {
                    $this->rapporto->problema('Indirizzo dell\'area', '«' . $base . '» era occupato: l\'area usa «' . $slug . '».');
                }

                return $slug;
            }
        }
        throw new RuntimeException('non trovo un indirizzo libero per l\'area «' . $base . '»');
    }

    /** Un file con questo nome esiste nella radice o in pagine/ (le pagine servite da ingresso.php prima di area.php). */
    private function fileOccupato(string $nome): bool
    {
        return file_exists($this->radiceSito . '/' . $nome) || file_exists($this->radiceSito . '/pagine/' . $nome);
    }

    // ───────────────────────────── Risorse ─────────────────────────────

    /**
     * @param array<string, mixed> $r riga di resources
     * @param array<string, string> $conf
     * @param array<int, list<array{0: string, 1: string}>> $orari
     * @return array{id: int, campi: array{campi: list<array<string, mixed>>, attributi: array<int, array<string, mixed>>}}|null
     */
    private function risorsa(array $r, int $areaId, array $conf, array $orari): ?array
    {
        $idLb = (int) $r['resource_id'];
        $mezzo = $conf['modalita'] === 'periodo';
        $nome = mb_substr(Valori::testo((string) $r['name']), 0, 150);
        $campi = $this->campiDi($r, $mezzo);
        $gia = $this->corrispondenza('risorsa', $idLb);
        if ($gia !== null) {
            if ($this->db->riga('SELECT id FROM risorse WHERE id = ?', [$gia]) === null) {
                $this->rapporto->riga('  · «' . $nome . '»: importata prima e tolta a mano: non la rimetto.');
                $this->rapporto->conta('risorse tolte a mano (non rimesse)');

                return null;
            }
            $this->rapporto->conta('risorse già importate');

            return ['id' => $gia, 'campi' => $campi];
        }

        $anticipoOre = max(0, min(720, (int) ceil(((int) ($r['min_notice_time_add'] ?? 0)) / 3600)));
        $giorni = (int) ($r['max_notice_time'] ?? 0) > 0 ? max(1, min(365, (int) ceil(((int) $r['max_notice_time']) / 86400))) : 365;
        $gruppi = array_column($this->leggi(
            'SELECT g.name FROM ' . $this->lb . 'group_resource_permissions p JOIN ' . $this->lb . '`groups` g ON g.group_id = p.group_id WHERE p.resource_id = ?',
            [$idLb]
        ), 'name');
        $accesso = Valori::accessoDaGruppi(array_map('strval', $gruppi));
        $emails = Valori::emails((string) ($r['contact_info'] ?? ''));
        $v = [
            'nome' => $nome !== '' ? $nome : 'Risorsa ' . $idLb, 'tipo' => $conf['tipo'], 'descr' => Valori::testoLungo((string) ($r['description'] ?? '')),
            'luogo' => mb_substr(Valori::testo((string) ($r['location'] ?? '')), 0, 255), 'capienza' => (int) ($r['max_participants'] ?? 0) > 0 ? (int) $r['max_participants'] : null,
            'referente' => '', 'emails' => mb_substr(implode(', ', $emails), 0, 500), 'durata' => self::SLOT_MINUTI, 'max_slot' => self::SLOT_DI_FILA, 'anticipo' => $anticipoOre,
            'max_giorni' => $giorni, 'accesso' => $accesso, 'appr' => (int) ($r['requires_approval'] ?? 0) === 1 ? 1 : 0, 'rip' => 0, 'motivo' => 1,
            'attiva' => (int) ($r['status_id'] ?? 1) === 1 ? 1 : 0,
        ];
        $id = $this->risorse->crea($areaId, $v);
        if ($id <= 0) {
            throw new RuntimeException('non riesco a creare la risorsa «' . $nome . '»: ' . $this->db->ultimoErrore());
        }
        $colore = strtoupper(trim((string) ($r['color'] ?? '')));
        $this->risorse->impostaColore($id, preg_match('/^#[0-9A-F]{6}$/', $colore) === 1 ? $colore : null);
        $this->risorse->impostaModalita($id, $conf['modalita']);
        $this->risorse->impostaCampi($id, $campi['campi'] === [] ? null : (string) json_encode($campi['campi'], JSON_UNESCAPED_UNICODE));
        if ($mezzo) {
            // il diario di bordo è acceso (e, da crea(), anche il ritiro e la riconsegna: il mezzo è di tipo «Auto o mezzo»); i campi della testata sono quelli di partenza («Segnalazioni e osservazioni»)
            $this->risorse->impostaDiario($id, true, null);
        }
        if ($conf['modalita'] === 'orario') {
            $fasce = [];
            foreach ($orari as $giorno => $lista) {
                foreach ($lista as [$da, $a]) {
                    $fasce[] = [$giorno, $da, $a];
                }
            }
            $this->risorse->sostituisciOrari($id, $fasce);
        }
        $this->segnaCorrispondenza('risorsa', $idLb, $id);
        $this->rapporto->conta('risorse create');
        $this->rapporto->riga(sprintf('  · «%s» (id %d): %s, %s%s, %d campi del modulo', $v['nome'], $id, $conf['modalita'], $accesso === 'tutti' ? 'prenota chi ha fatto l\'accesso' : 'prenotano docenti e personale',
            $v['appr'] === 1 ? ', con approvazione' : '', count($campi['campi'])));
        if ($v['attiva'] === 0) {
            $this->rapporto->riga('      (non prenotabile, come in LibreBooking)');
        }
        $this->referenti($r, $id, $nome);
        $this->permessiPerUtente($idLb, $nome);

        return ['id' => $id, 'campi' => $campi];
    }

    /** I membri del gruppo amministratore della risorsa diventano referenti, se sono in anagrafe (per email). */
    private function referenti(array $r, int $risorsaId, string $nome): void
    {
        $gruppo = (int) ($r['admin_group_id'] ?? 0);
        if ($gruppo <= 0) {
            $this->rapporto->problema('Risorse senza referenti', '«' . $nome . '»: in LibreBooking non ha un gruppo amministratore.');
            $this->rapporto->conta('risorse senza referenti');

            return;
        }
        $primo = true;
        $aggiunti = 0;
        foreach ($this->membri($gruppo) as $u) {
            $email = strtolower(trim((string) $u['email']));
            $p = $email !== '' ? $this->persone->perEmail($email) : null;
            $scheda = $p !== null ? $this->persone->perId((string) $p['id']) : null;
            if ($scheda === null) {
                $this->rapporto->persona('referenti non in anagrafe', $email, trim($u['fname'] . ' ' . $u['lname']));
                $this->rapporto->rigaPersona('      referente non trovato in anagrafe: ' . trim($u['fname'] . ' ' . $u['lname']) . ' <' . $email . '>');
                continue;
            }
            $nominativo = trim((string) $scheda['cognome'] . ' ' . (string) $scheda['nome']);
            if ($this->responsabili->aggiungi($risorsaId, (string) $scheda['id'], $nominativo, strtolower((string) ($scheda['email'] ?? $email)), true, true)) {
                ++$aggiunti;
                $this->rapporto->conta('referenti aggiunti');
                if ($primo) {
                    $this->risorse->impostaReferente($risorsaId, Testi::nomePersona($scheda));
                    $primo = false;
                }
            }
        }
        if ($aggiunti === 0) {
            $this->rapporto->problema('Risorse senza referenti', '«' . $nome . '»: nessun membro del gruppo amministratore è in anagrafe.');
            $this->rapporto->conta('risorse senza referenti');
        }
    }

    /** I permessi dati a singole persone in LibreBooking (oltre ai gruppi) non si riportano: si contano. */
    private function permessiPerUtente(int $idLb, string $nome): void
    {
        $n = (int) ($this->leggi('SELECT COUNT(*) AS n FROM ' . $this->lb . 'user_resource_permissions WHERE resource_id = ?', [$idLb])[0]['n'] ?? 0);
        if ($n > 0) {
            $this->rapporto->conta('permessi personali di LibreBooking non riportati', $n);
        }
    }

    /**
     * Gli utenti attivi di un gruppo di LibreBooking.
     *
     * @return list<array<string, mixed>>
     */
    private function membri(int $gruppo): array
    {
        return $this->leggi(
            'SELECT u.user_id, u.fname, u.lname, u.email FROM ' . $this->lb . 'user_groups ug JOIN ' . $this->lb . 'users u ON u.user_id = ug.user_id
             WHERE ug.group_id = ? AND u.status_id = 1 ORDER BY u.lname, u.fname',
            [$gruppo]
        );
    }

    // ───────────────────────────── Campi del modulo ─────────────────────────────

    /**
     * I campi del modulo di una risorsa dagli attributi di LibreBooking che le valgono (per tipo di risorsa o per risorsa). Gli attributi che hanno un altro
     * posto (Valori::ruoloAttributo) non sono campi: restano nella mappa con il loro ruolo, per leggere le prenotazioni.
     *
     * @param array<string, mixed> $r riga di resources
     * @return array{campi: list<array<string, mixed>>, attributi: array<int, array<string, mixed>>} attributi: id attributo => etichetta, tipo, ruolo (null = campo)
     */
    private function campiDi(array $r, bool $mezzo): array
    {
        $campi = [];
        $mappa = [];
        foreach ($this->attributi as $a) {
            if ((int) ($a['admin_only'] ?? 0) === 1 || !$this->vale($a, $r)) {
                continue;
            }
            $etichetta = mb_substr(Valori::testo((string) $a['display_label']), 0, 200);
            $ruolo = Valori::ruoloAttributo($etichetta, $mezzo);
            $mappa[(int) $a['custom_attribute_id']] = ['etichetta' => $etichetta, 'tipo' => Valori::tipoCampo((int) $a['display_type']), 'ruolo' => $ruolo];
            if ($ruolo !== null || $etichetta === '') {
                continue;
            }
            $tipo = Valori::tipoCampo((int) $a['display_type']);
            $opzioni = $tipo === 'select' ? implode(', ', array_filter(array_map(static fn (string $o): string => Valori::testo($o), explode(',', (string) ($a['possible_values'] ?? ''))), static fn (string $o): bool => $o !== '')) : '';
            $campi[] = ['etichetta' => $etichetta, 'tipo' => $tipo, 'opzioni' => mb_substr($opzioni, 0, 1000), 'obbligatorio' => (int) ($a['is_required'] ?? 0) === 1, 'aiuto' => ''];
            $mappa[(int) $a['custom_attribute_id']]['posizione'] = count($campi) - 1;
        }

        return ['campi' => $campi, 'attributi' => $mappa];
    }

    /** L'attributo vale per la risorsa? secondary_category 5 = tipi di risorsa, 4 = risorse; senza, vale per tutte. */
    private function vale(array $a, array $r): bool
    {
        $cat = (int) ($a['secondary_category'] ?? 0);
        $ids = array_filter(array_map('trim', explode(',', (string) ($a['secondary_entity_ids'] ?? ''))), static fn (string $x): bool => $x !== '');
        if ($cat === 0 || $ids === []) {
            return true;
        }
        if ($cat === 5) {
            return in_array((string) ($r['resource_type_id'] ?? ''), $ids, true);
        }
        if ($cat === 4) {
            return in_array((string) $r['resource_id'], $ids, true);
        }

        return false;
    }

    /**
     * Le risposte di una prenotazione ai campi della risorsa, come le salva il modulo del portale (risposte_json): una riga per campo.
     *
     * @param array{campi: list<array<string, mixed>>, attributi: array<int, array<string, mixed>>} $info
     * @param array<int, string> $valori id attributo => valore
     */
    private function risposte(array $info, array $valori): ?string
    {
        if ($info['campi'] === []) {
            return null;
        }
        $righe = array_map(static fn (array $c): array => ['etichetta' => $c['etichetta'], 'tipo' => $c['tipo'], 'valore' => '', 'file' => null, 'nome_file' => null], $info['campi']);
        foreach ($info['attributi'] as $id => $a) {
            if (!isset($a['posizione']) || !isset($valori[$id])) {
                continue;
            }
            $grezzo = (string) $valori[$id];
            $righe[$a['posizione']]['valore'] = $a['tipo'] === 'checkbox' ? (in_array(trim($grezzo), ['1', 'on', 'true'], true) ? 'Sì' : '')
                : ($a['tipo'] === 'textarea' ? mb_substr(Valori::testoLungo($grezzo), 0, 5000) : mb_substr(Valori::testo($grezzo), 0, 500));
        }

        return (string) json_encode($righe, JSON_UNESCAPED_UNICODE);
    }

    /**
     * I valori degli attributi delle prenotazioni per serie: serie => (id attributo => valore).
     *
     * @param list<int> $serie
     * @return array<int, array<int, string>>
     */
    private function valoriDelleSerie(array $serie): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($serie)), 400) as $gruppo) {
            $segnaposto = implode(',', array_fill(0, count($gruppo), '?'));
            foreach ($this->leggi('SELECT entity_id, custom_attribute_id, attribute_value FROM ' . $this->lb . 'custom_attribute_values WHERE attribute_category = 1 AND entity_id IN (' . $segnaposto . ')', $gruppo) as $x) {
                $out[(int) $x['entity_id']][(int) $x['custom_attribute_id']] = (string) $x['attribute_value'];
            }
        }

        return $out;
    }

    // ───────────────────────────── Indisponibilità ─────────────────────────────

    /** @param array<int, int> $idRisorse id LibreBooking => id MyDiBEST */
    private function indisponibilita(int $areaId, array $idRisorse): void
    {
        if ($idRisorse === []) {
            return;
        }
        $segnaposto = implode(',', array_fill(0, count($idRisorse), '?'));
        $righe = $this->leggi(
            'SELECT bi.blackout_instance_id, bi.start_date, bi.end_date, bs.title, bsr.resource_id
             FROM ' . $this->lb . 'blackout_instances bi JOIN ' . $this->lb . 'blackout_series bs ON bs.blackout_series_id = bi.blackout_series_id
             JOIN ' . $this->lb . 'blackout_series_resources bsr ON bsr.blackout_series_id = bs.blackout_series_id
             WHERE bsr.resource_id IN (' . $segnaposto . ') AND bi.end_date > ? ORDER BY bi.start_date',
            [...array_keys($idRisorse), Valori::aUtc($this->locale()->format('Y-m-d H:i:s'))]
        );
        $nuove = 0;
        foreach ($righe as $b) {
            $rid = $idRisorse[(int) $b['resource_id']] ?? null;
            if ($rid === null) {
                continue;
            }
            $motivo = mb_substr(Valori::testo((string) ($b['title'] ?? '')), 0, 255);
            foreach (Valori::chiusure(Valori::daUtc((string) $b['start_date']), Valori::daUtc((string) $b['end_date'])) as $c) {
                $uguale = $this->db->valore(
                    'SELECT id FROM risorse_chiusure WHERE risorsa_id = ? AND dal = ? AND al = ? AND dalle <=> ? AND alle <=> ? AND creata_da = ? LIMIT 1',
                    [$rid, $c['dal'], $c['al'], $c['dalle'], $c['alle'], self::MARCA]
                );
                if ($uguale !== null) {
                    continue;
                }
                if ($this->risorse->aggiungiChiusura($areaId, $rid, $c['dal'], $c['al'], $motivo, $c['dalle'], $c['alle'], self::MARCA) <= 0) {
                    throw new RuntimeException('non riesco a scrivere un\'indisponibilità: ' . $this->db->ultimoErrore());
                }
                ++$nuove;
            }
        }
        $this->rapporto->riga('Indisponibilità non finite: ' . $nuove . ' importate.');
        $this->rapporto->conta('indisponibilità importate', $nuove);
    }

    // ───────────────────────────── Prenotazioni a ore e «dal… al…» ─────────────────────────────

    /**
     * @param array<string, string> $conf
     * @param array<int, int> $idRisorse
     * @param array<int, array<string, mixed>> $campiDi
     */
    private function prenotazioni(int $sid, array $conf, array $idRisorse, array $campiDi): void
    {
        $mezzo = $conf['modalita'] === 'periodo';
        $taglio = $mezzo ? Valori::aUtc($this->storicoAuto . ' 00:00:00') : Valori::aUtc($this->locale()->format('Y-m-d H:i:s'));
        $righe = $this->istanze($sid, $taglio);
        $valori = $this->valoriDelleSerie(array_map(static fn (array $x): int => (int) $x['series_id'], $righe));
        $this->rapporto->riga(count($righe) . ' prenotazioni ' . ($mezzo ? 'dal ' . date('d/m/Y', (int) strtotime($this->storicoAuto)) . ' in poi' : 'non ancora finite') . ' in LibreBooking.');
        $this->contaPartecipanti($righe);
        $adessoLocale = $this->locale()->format('Y-m-d H:i:s');
        $importate = [];
        foreach ($righe as $x) {
            $rid = $idRisorse[(int) $x['resource_id']] ?? null;
            if ($rid === null) {
                continue;
            }
            $chiave = (int) $x['resource_level_id'] === 1 ? (int) $x['iid'] : (int) $x['iid'] * 1000 + (int) $x['resource_id'];
            if ($this->corrispondenza('prenotazione', $chiave) !== null) {
                $this->rapporto->conta('prenotazioni già importate');
                continue;
            }
            $inizio = Valori::daUtc((string) $x['start_date']);
            $fine = Valori::daUtc((string) $x['end_date']);
            $passata = $fine <= $adessoLocale;
            $stato = (int) $x['status_id'] === 3 ? 'da_approvare' : 'confermata';
            $proprietario = $this->proprietario((int) $x['owner_id']);
            $attr = $valori[(int) $x['series_id']] ?? [];
            $info = $campiDi[$rid];
            $titolo = Valori::testo((string) ($x['title'] ?? ''));
            $descrizione = Valori::testo((string) ($x['description'] ?? ''));
            $motivo = $titolo !== '' && $descrizione !== '' ? $titolo . ' — ' . $descrizione : $titolo . $descrizione;
            if (mb_strlen($motivo) > 500) {
                $motivo = mb_substr($motivo, 0, 500);
                $this->rapporto->conta('motivi accorciati a 500 caratteri');
            }
            $nota = $this->valorePerRuolo($info, $attr, 'nota_gestore');
            $ritirata = $mezzo ? Valori::daUtcONull($x['checkin_date'] ?? null) : null;
            $riconsegnata = $mezzo ? Valori::daUtcONull($x['checkout_date'] ?? null) : null;
            $fineOriginale = $mezzo ? Valori::daUtcONull($x['previous_end_date'] ?? null) : null;
            $codice = $this->nuovoCodice('RS-', 'prenotazioni_risorse');
            $serie = !in_array((string) ($x['repeat_type'] ?? 'none'), ['', 'none'], true) ? 'LB' . (int) $x['series_id'] : null;
            $id = $this->db->inserisci(
                'INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, serie, codice, nota_gestore, risposte_json, creata_il,
                                                   promemoria_inviato, diario_promemoria_il, diario_promemoria_n, ritirata_il, riconsegnata_il, fine_originale, riconsegna_avviso_il)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$rid, $proprietario['utente_id'], $proprietario['nome'], $proprietario['cognome'], $proprietario['email'], $inizio, $fine, $motivo, $stato, $serie, $codice, $nota,
                    $this->risposte($info, $attr), Valori::daUtc((string) ($x['date_created'] ?: $x['start_date'])), $passata ? 1 : 0, $passata && $mezzo ? $adessoLocale : null, $passata && $mezzo ? DiarioBordoRepository::PROMEMORIA_MASSIMI : 0, $ritirata, $riconsegnata, $fineOriginale,
                    $passata && $mezzo && $stato === 'confermata' && $riconsegnata === null ? self::NESSUN_AVVISO : null]
            );
            if ($id <= 0) {
                throw new RuntimeException('non riesco a scrivere una prenotazione: ' . $this->db->ultimoErrore());
            }
            $this->segnaCorrispondenza('prenotazione', $chiave, $id);
            $this->rapporto->conta($mezzo ? 'prenotazioni dei mezzi importate' : 'prenotazioni importate');
            $this->rapporto->conta('prenotazioni ' . ($stato === 'da_approvare' ? 'da approvare' : 'confermate'), 1);
            if ($passata) {
                $this->rapporto->conta('prenotazioni già finite (storico)');
                if ($mezzo && $stato === 'confermata' && $riconsegnata === null && $fine > date('Y-m-d H:i:s', strtotime($adessoLocale . ' -30 days'))) {
                    $this->rapporto->conta('mezzi finiti da meno di 30 giorni senza check-out (compaiono «da riconsegnare», nessuna email)');
                }
            }
            if ((int) $x['resource_level_id'] !== 1) {
                $this->rapporto->conta('prenotazioni su una risorsa aggiuntiva (una per risorsa)');
            }
            if ($proprietario['utente_id'] === null) {
                $this->rapporto->conta('prenotazioni senza account');
            }
            if ($mezzo) {
                $this->diarioDelViaggio($rid, $id, $x, $info, $attr, $proprietario, $inizio);
            }
            $importate[$rid][] = ['id' => $id, 'inizio' => $inizio, 'fine' => $fine, 'stato' => $stato];
        }
        $this->controlli($conf, $importate);
    }

    /**
     * Le istanze (una per giorno di una ripetizione) delle prenotazioni di un calendario non cancellate (stato 1 = creata, 3 = in attesa) che finiscono dopo il taglio (UTC).
     *
     * @return list<array<string, mixed>>
     */
    private function istanze(int $sid, string $tagloUtc): array
    {
        return $this->leggi(
            'SELECT ri.reservation_instance_id AS iid, ri.series_id, ri.start_date, ri.end_date, ri.checkin_date, ri.checkout_date, ri.previous_end_date,
                    rs.title, rs.description, rs.status_id, rs.date_created, rs.owner_id, rs.repeat_type, rr.resource_id, rr.resource_level_id
             FROM ' . $this->lb . 'reservation_instances ri
             JOIN ' . $this->lb . 'reservation_series rs ON rs.series_id = ri.series_id
             JOIN ' . $this->lb . 'reservation_resources rr ON rr.series_id = rs.series_id
             JOIN ' . $this->lb . 'resources r ON r.resource_id = rr.resource_id
             WHERE r.schedule_id = ? AND rs.status_id IN (1, 3) AND ri.end_date > ?
             ORDER BY ri.start_date, ri.reservation_instance_id, rr.resource_level_id',
            [$sid, $tagloUtc]
        );
    }

    /** @param list<array<string, mixed>> $righe */
    private function contaPartecipanti(array $righe): void
    {
        $istanze = array_values(array_unique(array_map(static fn (array $x): int => (int) $x['iid'], $righe)));
        $n = 0;
        foreach (array_chunk($istanze, 400) as $gruppo) {
            $segnaposto = implode(',', array_fill(0, count($gruppo), '?'));
            $n += (int) ($this->leggi('SELECT COUNT(*) AS n FROM ' . $this->lb . 'reservation_users WHERE reservation_user_level <> 1 AND reservation_instance_id IN (' . $segnaposto . ')', $gruppo)[0]['n'] ?? 0);
        }
        if ($n > 0) {
            $this->rapporto->conta('partecipanti e invitati di LibreBooking non importati', $n);
        }
    }

    /**
     * Chi ha prenotato: l'account di MyDiBEST con la stessa email (di Ateneo o verificata) se c'è, altrimenti solo nome, cognome ed email.
     *
     * @return array{utente_id: ?int, nome: string, cognome: string, email: string}
     */
    private function proprietario(int $utenteLb): array
    {
        $u = $this->utenteLb($utenteLb);
        $email = strtolower(trim((string) ($u['email'] ?? '')));
        $nomeLb = mb_substr(Valori::testo((string) ($u['fname'] ?? '')), 0, 100);
        $cognomeLb = mb_substr(Valori::testo((string) ($u['lname'] ?? '')), 0, 100);
        if ($u === null) {
            $this->rapporto->problema('Prenotazioni senza chi le ha fatte', 'l\'utente ' . $utenteLb . ' di LibreBooking non c\'è più');

            return ['utente_id' => null, 'nome' => '', 'cognome' => '', 'email' => ''];
        }
        $account = $email !== '' ? $this->account($email) : null;
        if ($account === null) {
            $this->rapporto->persona($email !== '' && $this->haAccountNonVerificato($email) ? 'email con account non verificato (nessun abbinamento)' : 'utenti senza account in MyDiBEST', $email, trim($nomeLb . ' ' . $cognomeLb));

            return ['utente_id' => null, 'nome' => $nomeLb, 'cognome' => $cognomeLb, 'email' => mb_substr($email, 0, 255)];
        }

        return ['utente_id' => (int) $account['id'], 'nome' => mb_substr((string) $account['nome'], 0, 100), 'cognome' => mb_substr((string) $account['cognome'], 0, 100), 'email' => mb_substr($email, 0, 255)];
    }

    /** @return array<string, mixed>|null */
    private function utenteLb(int $id): ?array
    {
        if (!array_key_exists($id, $this->utentiLb)) {
            $this->utentiLb[$id] = $this->leggi('SELECT user_id, fname, lname, email FROM ' . $this->lb . 'users WHERE user_id = ?', [$id])[0] ?? null;
        }

        return $this->utentiLb[$id];
    }

    /** L'account con questa email, solo se l'email è di Ateneo (non scritta a mano) o è stata verificata. @return array<string, mixed>|null */
    private function account(string $email): ?array
    {
        if (!array_key_exists($email, $this->accountPerEmail)) {
            $this->accountPerEmail[$email] = $this->db->riga(
                'SELECT id, nome, cognome FROM utenti WHERE LOWER(TRIM(email)) = ? AND (email_personalizzata = 0 OR email_verificata_il IS NOT NULL) ORDER BY id LIMIT 1',
                [$email]
            );
        }

        return $this->accountPerEmail[$email];
    }

    private function haAccountNonVerificato(string $email): bool
    {
        return $this->db->riga('SELECT id FROM utenti WHERE LOWER(TRIM(email)) = ? LIMIT 1', [$email]) !== null;
    }

    /**
     * Il valore di un attributo per ruolo (nota_gestore, testata…) tra quelli della prenotazione, ripulito; '' se non c'è.
     *
     * @param array{campi: list<array<string, mixed>>, attributi: array<int, array<string, mixed>>} $info
     * @param array<int, string> $valori
     */
    private function valorePerRuolo(array $info, array $valori, string $ruolo): string
    {
        foreach ($info['attributi'] as $id => $a) {
            if (($a['ruolo'] ?? null) === $ruolo && isset($valori[$id])) {
                return mb_substr(Valori::testoLungo($valori[$id]), 0, $ruolo === 'nota_gestore' ? 500 : 5000);
            }
        }

        return '';
    }

    // ───────────────────────────── Diario di bordo delle auto ─────────────────────────────

    /**
     * Gli attributi del diario di LibreBooking diventano UNA tratta (data, conducente, luoghi, ore, km, litri) e le segnalazioni la testata. Quello che non si
     * capisce (una data scritta in lettere, km con altre parole) resta nelle note della tratta, con le parole di chi l'ha scritto.
     *
     * @param array<string, mixed> $x riga dell'istanza
     * @param array{campi: list<array<string, mixed>>, attributi: array<int, array<string, mixed>>} $info
     * @param array<int, string> $attr
     * @param array{utente_id: ?int, nome: string, cognome: string, email: string} $proprietario
     */
    private function diarioDelViaggio(int $rid, int $prenotazioneId, array $x, array $info, array $attr, array $proprietario, string $inizio): void
    {
        $v = [];
        foreach ($info['attributi'] as $id => $a) {
            $ruolo = (string) ($a['ruolo'] ?? '');
            if (str_starts_with($ruolo, 'tratta_') && isset($attr[$id]) && trim(Valori::testo($attr[$id])) !== '') {
                $v[$ruolo] = Valori::testo($attr[$id]);
            }
        }
        $segnalazioni = $this->valorePerRuolo($info, $attr, 'testata');
        if ($v === [] && $segnalazioni === '') {
            return;
        }
        $nome = trim($proprietario['nome'] . ' ' . $proprietario['cognome']);
        $testata = $this->diario->assicuraTestata($rid, $prenotazioneId, self::MARCA);
        if ($testata === []) {
            throw new RuntimeException('non riesco a creare il diario di una prenotazione: ' . $this->db->ultimoErrore());
        }
        if ($segnalazioni !== '') {
            $etichetta = (string) ServizioDiarioBordo::PREDEFINITO['campi'][0]['etichetta'];
            $this->diario->salvaValori($rid, $prenotazioneId, (string) json_encode([['etichetta' => $etichetta, 'tipo' => 'textarea', 'valore' => $segnalazioni, 'file' => null, 'nome_file' => null]], JSON_UNESCAPED_UNICODE), self::MARCA);
            $this->rapporto->conta('diari con segnalazioni');
        }
        if ($v === []) {
            return;
        }
        $note = [];
        $data = isset($v['tratta_data']) ? Valori::data($v['tratta_data']) : null;
        if ($data === null) {
            $data = substr($inizio, 0, 10);
            if (isset($v['tratta_data'])) {
                $note[] = 'Data scritta nel diario: «' . $v['tratta_data'] . '»';
            }
        }
        $oraP = isset($v['tratta_ora_partenza']) ? Valori::ora($v['tratta_ora_partenza']) : null;
        $oraA = isset($v['tratta_ora_arrivo']) ? Valori::ora($v['tratta_ora_arrivo']) : null;
        foreach (['tratta_ora_partenza' => [$oraP, 'Ora di partenza'], 'tratta_ora_arrivo' => [$oraA, 'Ora di arrivo']] as $k => [$ora, $nomeCampo]) {
            if (isset($v[$k]) && $ora === null) {
                $note[] = $nomeCampo . ' scritta nel diario: «' . $v[$k] . '»';
            }
        }
        $kmI = isset($v['tratta_km_iniziali']) ? Valori::intero($v['tratta_km_iniziali']) : null;
        $kmF = isset($v['tratta_km_finali']) ? Valori::intero($v['tratta_km_finali']) : null;
        foreach (['tratta_km_iniziali' => [$kmI, 'Km iniziali'], 'tratta_km_finali' => [$kmF, 'Km finali']] as $k => [$km, $nomeCampo]) {
            if (isset($v[$k]) && $km === null) {
                $note[] = $nomeCampo . ' scritti nel diario: «' . $v[$k] . '»';
            }
        }
        if ($kmI !== null && $kmF !== null && $kmF < $kmI) {
            $note[] = 'Km scritti nel diario: iniziali «' . $kmI . '», finali «' . $kmF . '» (i finali sono minori degli iniziali)';
            $kmI = $kmF = null;
            $this->rapporto->conta('tratte con km finali minori degli iniziali (km nelle note)');
        }
        $litri = isset($v['tratta_litri']) ? Valori::decimale($v['tratta_litri']) : null;
        if (isset($v['tratta_litri']) && $litri === null) {
            $note[] = 'Rifornimento scritto nel diario: «' . $v['tratta_litri'] . '»';
        }
        $conducente = mb_substr($v['tratta_conducente'] ?? '', 0, 200);
        if ($conducente === '') {
            $conducente = mb_substr($nome, 0, 200);
        }
        $tratta = $this->diario->inserisciTratta([
            'diario_id' => (int) $testata['id'], 'prenotazione_id' => $prenotazioneId, 'risorsa_id' => $rid, 'data' => $data, 'conducente' => $conducente,
            'partenza_luogo' => mb_substr($v['tratta_partenza'] ?? '', 0, 200), 'partenza_ora' => $oraP, 'arrivo_luogo' => mb_substr($v['tratta_arrivo'] ?? '', 0, 200), 'arrivo_ora' => $oraA,
            'km_iniziali' => $kmI, 'km_finali' => $kmF, 'litri' => $litri, 'note' => mb_substr(implode('. ', $note), 0, 500), 'inserita_da' => self::MARCA, 'inserita_da_id' => null,
        ]);
        if ($tratta <= 0) {
            throw new RuntimeException('non riesco a scrivere la tratta di un diario: ' . $this->db->ultimoErrore());
        }
        $this->diario->ricalcola((int) $testata['id'], false);
        $this->rapporto->conta('diari importati come una tratta');
        if ($note !== []) {
            $this->rapporto->conta('tratte con testo libero tenuto nelle note');
        }
    }

    // ───────────────────────────── Laboratori a campioni: richieste ─────────────────────────────

    /**
     * @param array<int, int> $idRisorse
     * @param array<int, array<string, mixed>> $campiDi
     */
    private function richiesteDaPrenotazioni(int $sid, array $idRisorse, array $campiDi): void
    {
        $righe = $this->istanze($sid, Valori::aUtc($this->locale()->format('Y-m-d H:i:s')));
        $valori = $this->valoriDelleSerie(array_map(static fn (array $x): int => (int) $x['series_id'], $righe));
        $this->rapporto->riga(count($righe) . ' prenotazioni non ancora finite in LibreBooking: diventano richieste.');
        $adesso = $this->locale()->format('Y-m-d H:i:s');
        foreach ($righe as $x) {
            $rid = $idRisorse[(int) $x['resource_id']] ?? null;
            if ($rid === null) {
                continue;
            }
            $chiave = (int) $x['resource_level_id'] === 1 ? (int) $x['iid'] : (int) $x['iid'] * 1000 + (int) $x['resource_id'];
            if ($this->corrispondenza('richiesta', $chiave) !== null) {
                $this->rapporto->conta('richieste già importate');
                continue;
            }
            $proprietario = $this->proprietario((int) $x['owner_id']);
            $attr = $valori[(int) $x['series_id']] ?? [];
            $titolo = mb_substr(Valori::testo((string) ($x['title'] ?? '')), 0, 200);
            $creata = Valori::daUtc((string) ($x['date_created'] ?: $x['start_date']));
            $id = $this->richieste->crea([
                'risorsa_id' => $rid, 'utente_id' => $proprietario['utente_id'], 'nome' => $proprietario['nome'], 'cognome' => $proprietario['cognome'], 'email' => $proprietario['email'],
                'codice' => $this->nuovoCodice('RQ-', 'richieste_risorse'), 'titolo' => $titolo !== '' ? $titolo : 'Richiesta importata da ' . self::MARCA, 'numero_campioni' => 1,
                'descrizione' => mb_substr(Valori::testoLungo((string) ($x['description'] ?? '')), 0, 5000), 'valori_json' => $this->risposte($campiDi[$rid], $attr),
            ], $creata);
            if ($id <= 0) {
                throw new RuntimeException('non riesco a scrivere una richiesta: ' . $this->db->ultimoErrore());
            }
            $approvata = (int) $x['status_id'] === 1;
            $stato = $approvata ? 'presa_in_carico' : 'inviata';
            if ($approvata) {
                $consegna = substr(Valori::daUtc((string) $x['end_date']), 0, 10);
                $this->richieste->cambiaStato($id, 'inviata', 'presa_in_carico', $adesso, ['consegna_stimata' => $consegna, 'preso_da' => self::MARCA]);
            }
            $this->richieste->aggiungiMessaggio($id, null, 'MyDiBEST', 'sistema', 'Importata da ' . self::MARCA . '.', $stato, '', '', $creata);
            $this->allegatiDellaRichiesta($id, (int) $x['series_id'], $proprietario, $creata);
            $this->segnaCorrispondenza('richiesta', $chiave, $id);
            $this->rapporto->conta('richieste importate');
            $this->rapporto->conta('richieste ' . ($approvata ? 'in carico (consegna alla data di fine)' : 'inviate (in attesa)'));
            if ($proprietario['utente_id'] === null) {
                $this->rapporto->conta('richieste senza account');
            }
        }
        $this->contaPartecipanti($righe);
    }

    /**
     * I file della prenotazione di LibreBooking (reservation_files) diventano allegati della richiesta, se si trovano in --file-lb (uploads di LibreBooking).
     * In prova a secco si controlla soltanto che il file ci sia e sia di un tipo ammesso.
     *
     * @param array{utente_id: ?int, nome: string, cognome: string, email: string} $proprietario
     */
    private function allegatiDellaRichiesta(int $richiestaId, int $serie, array $proprietario, string $quando): void
    {
        foreach ($this->leggi('SELECT file_id, file_name, file_extension FROM ' . $this->lb . 'reservation_files WHERE series_id = ? ORDER BY file_id', [$serie]) as $f) {
            if ($this->cartellaFile === null) {
                $this->rapporto->conta('allegati non copiati (manca --file-lb)');
                continue;
            }
            $ext = strtolower(ltrim((string) ($f['file_extension'] ?? ''), '.'));
            $nome = Valori::testo((string) $f['file_name']);
            if ($ext !== '' && strtolower(pathinfo($nome, PATHINFO_EXTENSION)) !== $ext) {
                $nome .= '.' . $ext;
            }
            $percorso = $this->trovaFile((int) $f['file_id'], $ext, (string) $f['file_name']);
            if ($percorso === null) {
                $this->rapporto->conta('allegati non trovati in --file-lb');
                $this->rapporto->problema('Allegati non trovati', 'file ' . (int) $f['file_id'] . ' (.' . $ext . ') della richiesta ' . $richiestaId);
                continue;
            }
            $file = ['name' => $nome, 'tmp_name' => $percorso, 'size' => (int) filesize($percorso), 'error' => UPLOAD_ERR_OK, 'type' => ''];
            $errore = AllegatiRichieste::errore($file);
            if ($errore !== null) {
                $this->rapporto->conta('allegati rifiutati (tipo o dimensione non ammessi)');
                $this->rapporto->problema('Allegati rifiutati', 'file ' . (int) $f['file_id'] . ' (.' . $ext . '): non è un tipo ammesso o è troppo grande');
                continue;
            }
            if ($this->provaASecco) {
                $this->rapporto->conta('allegati che si possono copiare');
                continue;
            }
            $salvato = $this->allegati->salva($file);
            if ($salvato === null) {
                $this->rapporto->conta('allegati non copiati (errore)');
                $this->rapporto->problema('Allegati rifiutati', 'file ' . (int) $f['file_id'] . ' (.' . $ext . '): non sono riuscito a copiarlo');
                continue;
            }
            $this->copiati[] = $salvato;
            $this->richieste->aggiungiMessaggio($richiestaId, $proprietario['utente_id'], trim($proprietario['nome'] . ' ' . $proprietario['cognome']), 'richiedente', '', null, mb_substr($nome, 0, 255), $salvato, $quando);
            $this->rapporto->conta('allegati copiati');
        }
    }

    private function trovaFile(int $id, string $ext, string $nomeOriginale): ?string
    {
        $dir = (string) $this->cartellaFile;
        $candidati = [];
        foreach ([$dir, $dir . '/reservation'] as $d) {
            $candidati[] = $d . '/' . $id . ($ext !== '' ? '.' . $ext : '');
            $candidati[] = $d . '/' . $id;
            $candidati[] = $d . '/' . basename($nomeOriginale);
        }
        foreach ($candidati as $c) {
            if (is_file($c)) {
                return $c;
            }
        }

        return null;
    }

    // ───────────────────────────── Controlli sui dati importati ─────────────────────────────

    /**
     * Dopo l'importazione di un'area: le prenotazioni che si accavallano (tra loro o con altre già nel portale), quelle fuori dagli orari, non allineate agli
     * slot o più lunghe del massimo. Si importano lo stesso: qui si dice quante e dove. Niente nomi.
     *
     * @param array<string, string> $conf
     * @param array<int, list<array{id: int, inizio: string, fine: string, stato: string}>> $importate risorsa => prenotazioni
     */
    private function controlli(array $conf, array $importate): void
    {
        foreach ($importate as $rid => $lista) {
            $r = $this->risorse->perId($rid);
            $nome = (string) ($r['nome'] ?? 'risorsa ' . $rid);
            $ids = array_column($lista, 'id');
            $segnaposto = implode(',', array_fill(0, count($ids), '?'));
            $accavallate = (int) $this->db->valore(
                "SELECT COUNT(*) FROM prenotazioni_risorse a JOIN prenotazioni_risorse b ON b.risorsa_id = a.risorsa_id AND b.id <> a.id AND a.inizio < b.fine AND a.fine > b.inizio
                 WHERE a.risorsa_id = ? AND a.stato IN ('confermata', 'da_approvare') AND b.stato IN ('confermata', 'da_approvare') AND a.id IN ($segnaposto)",
                [$rid, ...$ids]
            );
            if ($accavallate > 0) {
                $this->rapporto->conta('prenotazioni che si accavallano con altre', $accavallate);
                $this->rapporto->problema('Prenotazioni che si accavallano', '«' . $nome . '»: ' . $accavallate . ' prenotazioni importate si accavallano con altre (si tengono tutte).');
            }
            if ($conf['modalita'] !== 'orario' || $r === null) {
                continue;
            }
            $orari = $this->risorse->orari($rid);
            $durata = max(1, (int) $r['durata_slot']);
            $massimo = (int) $r['max_slot'] * $durata;
            $fuori = $nonAllineate = $troppoLunghe = 0;
            foreach ($lista as $p) {
                $ini = strtotime($p['inizio']);
                $fin = strtotime($p['fine']);
                $giorno = (int) date('N', (int) $ini);
                $dentro = false;
                $da = null;
                foreach ($orari[$giorno] ?? [] as [$f1, $f2]) {
                    $t1 = strtotime(date('Y-m-d', (int) $ini) . ' ' . $f1);
                    $t2 = strtotime(date('Y-m-d', (int) $ini) . ' ' . ($f2 === '24:00:00' ? '23:59:59' : $f2));
                    if ($ini >= $t1 && $fin <= $t2 + 1) {
                        $dentro = true;
                        $da = $t1;
                    }
                }
                if (!$dentro || date('Y-m-d', (int) $ini) !== date('Y-m-d', (int) $fin)) {
                    ++$fuori;
                } elseif ((($ini - (int) $da) / 60) % $durata !== 0 || ((($fin - (int) $da) / 60) % $durata) !== 0) {
                    ++$nonAllineate;
                }
                if (($fin - $ini) / 60 > $massimo) {
                    ++$troppoLunghe;
                }
            }
            foreach ([['fuori dagli orari della risorsa', $fuori], ['non allineate agli slot di ' . $durata . ' minuti', $nonAllineate], ['più lunghe di ' . $massimo . ' minuti (massimo del portale)', $troppoLunghe]] as [$testo, $n]) {
                if ($n > 0) {
                    $this->rapporto->conta('prenotazioni ' . $testo, $n);
                    $this->rapporto->problema('Prenotazioni fuori dalle regole', '«' . $nome . '»: ' . $n . ' prenotazioni ' . $testo . ' (importate lo stesso).');
                }
            }
        }
    }

    // ───────────────────────────── Chi potrebbe gestire le aree ─────────────────────────────

    /** I gestori delle aree NON si assegnano: si propongono gli amministratori di LibreBooking (gruppo Administrators e amministratori dei calendari). */
    private function amministratori(): void
    {
        $this->rapporto->titolo('Gestori delle aree: da scegliere (non assegnati)');
        $gruppoAdmin = (int) ($this->leggi('SELECT group_id FROM ' . $this->lb . "`groups` WHERE LOWER(name) = 'administrators' ORDER BY group_id LIMIT 1")[0]['group_id'] ?? 0);
        $proposte = [];
        if ($gruppoAdmin > 0) {
            $proposte['Administrators di LibreBooking (tutte le aree)'] = $this->membri($gruppoAdmin);
        }
        foreach (self::CALENDARI as $sid => $conf) {
            $g = (int) ($this->leggi('SELECT admin_group_id FROM ' . $this->lb . 'schedules WHERE schedule_id = ?', [$sid])[0]['admin_group_id'] ?? 0);
            if ($g > 0) {
                $proposte['Amministratori del calendario «' . $conf['titolo'] . '»'] = $this->membri($g);
            }
        }
        if ($proposte === []) {
            $this->rapporto->riga('Nessun amministratore trovato in LibreBooking.');
        }
        foreach ($proposte as $titolo => $membri) {
            $conAccount = 0;
            foreach ($membri as $m) {
                $email = strtolower(trim((string) $m['email']));
                $conAccount += $email !== '' && $this->account($email) !== null ? 1 : 0;
            }
            $this->rapporto->riga($titolo . ': ' . count($membri) . ' persone, ' . $conAccount . ' con un account in MyDiBEST.');
            foreach ($membri as $m) {
                $email = strtolower(trim((string) $m['email']));
                $this->rapporto->rigaPersona('    · ' . trim($m['fname'] . ' ' . $m['lname']) . ' <' . $email . '> — ' . ($email !== '' && $this->account($email) !== null ? 'ha un account' : 'senza account'));
            }
        }
        $this->rapporto->riga('I gestori si scelgono da «Aree» → impostazioni dell\'area (Chi gestisce): l\'importazione non li assegna.');
    }

    // ───────────────────────────── Piccoli attrezzi ─────────────────────────────

    private function locale(): DateTimeImmutable
    {
        return $this->adesso->setTimezone(new DateTimeZone(Valori::FUSO));
    }

    /**
     * @param list<mixed> $parametri
     * @return list<array<string, mixed>>
     */
    private function leggi(string $sql, array $parametri = []): array
    {
        $r = $this->db->grezza($sql, $parametri);
        if (!$r instanceof mysqli_result) {
            throw new RuntimeException('lettura di LibreBooking non riuscita (' . $this->db->ultimoErrore() . ')');
        }

        return $r->fetch_all(MYSQLI_ASSOC);
    }

    private function controllaLibreBooking(string $nome): void
    {
        $r = $this->db->mysqli()->query('SELECT COUNT(*) FROM ' . $this->lb . 'resources');
        if (!$r instanceof mysqli_result) {
            throw new RuntimeException('non riesco a leggere il database di LibreBooking «' . $nome . '» (' . $this->db->mysqli()->error . '). Sul server serve: GRANT SELECT ON ' . $nome . '.* TO portale_dibest@localhost.');
        }
    }

    private function corrispondenza(string $tipo, int $idLb): ?int
    {
        $v = $this->db->valore('SELECT id_mydibest FROM librebooking_corrispondenze WHERE tipo = ? AND id_librebooking = ?', [$tipo, $idLb]);

        return $v === null ? null : (int) $v;
    }

    private function segnaCorrispondenza(string $tipo, int $idLb, int $idMyDiBest): void
    {
        $this->db->esegui('INSERT IGNORE INTO librebooking_corrispondenze (tipo, id_librebooking, id_mydibest) VALUES (?, ?, ?)', [$tipo, $idLb, $idMyDiBest]);
    }

    private function nuovoCodice(string $prefisso, string $tabella): string
    {
        for ($i = 0; $i < 8; ++$i) {
            $codice = $prefisso . strtoupper(bin2hex(random_bytes($i < 5 ? 4 : 6)));
            if ($this->db->valore("SELECT id FROM $tabella WHERE codice = ?", [$codice]) === null) {
                return $codice;
            }
        }
        throw new RuntimeException('non riesco a trovare un codice libero');
    }
}
