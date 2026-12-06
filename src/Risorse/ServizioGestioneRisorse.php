<?php

declare(strict_types=1);

namespace App\Risorse;

/**
 * Gestione delle risorse di un'area: lettura e controllo del modulo (datiDaModulo), salvataggio con orari, salvataggio di una sola sezione
 * (salvaSezione), eliminazione, indisponibilità (a giorni o a ore) e annullamento delle prenotazioni che un'indisponibilità copre. La usano il
 * pannello (admin/risorse.php) e la pagina «Gestisci la risorsa» (risorsa_gestisci.php): le regole stanno qui, una volta sola; chi può farlo lo
 * decide la pagina (il pannello con l'area, l'altra con PermessiRisorsa).
 */
final class ServizioGestioneRisorse
{
    public function __construct(private RisorsaRepository $risorse, private ServizioRisorse $prenotazioni)
    {
    }

    /**
     * Aggiunge un'indisponibilità della risorsa (o di tutta l'area con $risorsaId null) da $dal a $al (Y-m-d; $al vuoto = solo $dal), a giorni interi
     * ($dalle e $alle vuote) o solo dalle … alle … ('HH:MM', tutte e due) di ogni giorno. Nessuna prenotazione si cancella: le già fatte che la
     * indisponibilità copre si contano (e la pagina le elenca, per annullarle una a una con la loro nota).
     *
     * @return array{errore: ?string, id: int, coperte: int} errore = cosa non va (nulla salvato); coperte = prenotazioni attive già dentro l'indisponibilità
     */
    public function aggiungiChiusura(int $paginaId, ?int $risorsaId, string $dal, string $al, string $dalle, string $alle, string $motivo, string $creataDa, bool $motivoObbligatorio = false): array
    {
        $no = static fn (string $e): array => ['errore' => $e, 'id' => 0, 'coperte' => 0];
        $dal = trim($dal);
        $al = trim($al) !== '' ? trim($al) : $dal;
        $data = static fn (string $d): bool => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        if (!$data($dal) || !$data($al) || $al < $dal) {
            return $no('Date non valide: indica il primo giorno e, se dura più giorni, quello dell\'ultimo (non prima del primo).');
        }
        [$da, $a, $erroreOre] = Chiusure::controllaOre($dalle, $alle);
        if ($erroreOre !== null) {
            return $no($erroreOre);
        }
        $motivo = mb_substr(trim($motivo), 0, 255);
        if ($motivoObbligatorio && $motivo === '') {
            return $no('Scrivi il motivo: chi prenota lo vedrà.');
        }
        $id = $this->risorse->aggiungiChiusura($paginaId, $risorsaId, $dal, $al, $motivo, $da, $a, $creataDa);

        return ['errore' => null, 'id' => $id, 'coperte' => $this->risorse->prenotazioniNeiGiorni($paginaId, $risorsaId, $dal, $al, $da, $a)];
    }

    /** Toglie un'indisponibilità della risorsa (non quelle di tutta l'area, che sono del gestore). Ritorna false se non è di questa risorsa. */
    public function togliChiusura(int $risorsaId, int $chiusuraId): bool
    {
        $c = $this->risorse->chiusuraPerId($chiusuraId);
        if (!$c || (int) $c['risorsa_id'] !== $risorsaId) {
            return false;
        }
        $this->risorse->eliminaChiusuraDellaRisorsa($chiusuraId, $risorsaId);

        return true;
    }

    /**
     * Annulla una prenotazione della risorsa dopo un'indisponibilità, con una nota: è l'annullamento del gestore di sempre (ServizioRisorse::cambiaStato),
     * che salva la nota in nota_gestore SOLO se l'annullamento riesce e la riporta nell'email a chi aveva prenotato. Ritorna l'errore, null se annullata.
     */
    public function annullaPrenotazione(int $risorsaId, int $prenotazioneId, string $nota): ?string
    {
        $p = $this->prenotazioni->prenotazione($prenotazioneId);
        if (!$p || (int) $p['risorsa_id'] !== $risorsaId) {
            return 'Prenotazione non trovata per questa risorsa.';
        }

        return $this->prenotazioni->cambiaStato($prenotazioneId, 'annullata', true, $nota) ? null : 'La prenotazione era già stata annullata o gestita.';
    }

    /** Durate di uno slot ammesse, in minuti. */
    public const DURATE = [10, 15, 20, 30, 45, 60, 90, 120, 180, 240];

    /** Le sezioni che chi gestisce la risorsa (non l'amministratore) può salvare da «Gestisci la risorsa» attraverso salvaSezione(). */
    public const SEZIONI = ['scheda' => 'Scheda', 'orari' => 'Orari', 'regole' => 'Regole'];

    /**
     * Legge e controlla il modulo di una risorsa (quello del pannello): è la validazione che stava in admin/risorse.php, spostata qui perché la usano
     * il pannello e «Gestisci la risorsa». I valori fuori misura si riportano ai limiti, un testo si taglia, una scelta non ammessa torna quella di
     * partenza; le fasce orarie incomplete o al contrario non si salvano e finiscono negli avvisi. Solo il nome è obbligatorio.
     *
     * @param array<string, mixed> $post
     * @return array{errore: ?string, dati: array<string, mixed>, colore: ?string, fasce: list<array{0: int, 1: string, 2: string}>, avvisi: list<string>}
     *         dati = quello che si dà a salva() (vedi RisorsaRepository::aggiorna()); colore = #RRGGBB o null; avvisi = «Lunedì, fascia 2», …
     */
    public static function datiDaModulo(array $post): array
    {
        $scheda = self::leggiScheda($post);
        [$fasce, $avvisi] = self::leggiOrari($post);

        return [
            'errore' => $scheda['errore'],
            'dati' => $scheda['dati'] + self::leggiRegole($post) + self::leggiRiservati($post),
            'colore' => $scheda['colore'],
            'fasce' => $fasce,
            'avvisi' => $avvisi,
        ];
    }

    /** «Orari ignorati perché incompleti o al contrario: Lunedì, fascia 2.» (vuoto se non c'è nessun avviso) */
    public static function testoAvvisiOrari(array $avvisi): string
    {
        return $avvisi ? ' Orari ignorati perché incompleti o al contrario: ' . implode('; ', $avvisi) . '.' : '';
    }

    /**
     * Salva UNA sezione della risorsa dal modulo di «Gestisci la risorsa»: 'scheda' (nome, descrizione, luogo, capienza, colore, prenotabile),
     * 'orari' (le fasce di ogni giorno) o 'regole' (slot, anticipo, giorni, chi può prenotare, approvazione, ripetizione, motivo). Non tocca MAI
     * area, tipo, referente (persone, uffici, testo), email di notifica, docente dello sportello: un POST fatto a mano con quei campi non li cambia.
     * Il permesso lo decide la pagina (PermessiRisorsa).
     *
     * @param array<string, string|null> $risorsa la riga della risorsa (RisorsaRepository::perId)
     * @param array<string, mixed> $post
     * @return array{errore: ?string, avvisi: list<string>} errore = cosa non va (nulla salvato); avvisi = fasce non salvate
     */
    public function salvaSezione(array $risorsa, string $sezione, array $post): array
    {
        $id = (int) $risorsa['id'];
        $attuali = [
            'nome' => (string) $risorsa['nome'], 'tipo' => (string) $risorsa['tipo'], 'descr' => (string) ($risorsa['descrizione'] ?? ''), 'luogo' => (string) ($risorsa['luogo'] ?? ''),
            'capienza' => ($risorsa['capienza'] ?? null) !== null ? (int) $risorsa['capienza'] : null, 'referente' => (string) ($risorsa['referente'] ?? ''), 'emails' => (string) ($risorsa['email_notifiche'] ?? ''),
            'durata' => (int) $risorsa['durata_slot'], 'max_slot' => (int) $risorsa['max_slot'], 'anticipo' => (int) $risorsa['anticipo_ore'], 'max_giorni' => (int) $risorsa['max_giorni'],
            'accesso' => (string) $risorsa['accesso'], 'appr' => (int) $risorsa['approvazione'], 'rip' => (int) $risorsa['ripetizione'], 'motivo' => (int) $risorsa['chiede_motivo'], 'attiva' => (int) $risorsa['attiva'],
        ];
        if ($sezione === 'scheda') {
            $s = self::leggiScheda($post);
            if ($s['errore'] !== null) {
                return ['errore' => $s['errore'], 'avvisi' => []];
            }
            $this->risorse->aggiorna($id, (int) $risorsa['pagina_id'], $s['dati'] + $attuali);
            $this->risorse->impostaColore($id, $s['colore']);

            return ['errore' => null, 'avvisi' => []];
        }
        if ($sezione === 'regole') {
            $this->risorse->aggiorna($id, (int) $risorsa['pagina_id'], self::leggiRegole($post) + $attuali);

            return ['errore' => null, 'avvisi' => []];
        }
        if ($sezione === 'orari') {
            [$fasce, $avvisi] = self::leggiOrari($post);
            $this->risorse->sostituisciOrari($id, $fasce);

            return ['errore' => null, 'avvisi' => $avvisi];
        }

        return ['errore' => 'Sezione non riconosciuta.', 'avvisi' => []];
    }

    /**
     * @param array<string, mixed> $post
     * @return array{errore: ?string, dati: array<string, mixed>, colore: ?string}
     */
    private static function leggiScheda(array $post): array
    {
        $nome = mb_substr(trim(self::testo($post, 'nome')), 0, 150);
        // Colore della riga nella vista a calendario (vuoto = grigio)
        $colore = preg_match('/^#[0-9a-fA-F]{6}$/', self::testo($post, 'colore')) === 1 && empty($post['colore_nessuno']) ? strtoupper(self::testo($post, 'colore')) : null;

        return [
            'errore' => $nome === '' ? 'Il nome è obbligatorio.' : null,
            'dati' => [
                'nome' => $nome,
                'descr' => mb_substr(trim(strip_tags(self::testo($post, 'descrizione'))), 0, 3000),
                'luogo' => mb_substr(trim(self::testo($post, 'luogo')), 0, 255),
                'capienza' => self::testo($post, 'capienza') !== '' ? max(0, (int) $post['capienza']) : null,
                'attiva' => isset($post['attiva']) ? 1 : 0,
            ],
            'colore' => $colore,
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private static function leggiRegole(array $post): array
    {
        $durata = (int) self::testo($post, 'durata_slot', '60');

        return [
            'durata' => in_array($durata, self::DURATE, true) ? $durata : 60,
            'max_slot' => max(1, min(12, (int) self::testo($post, 'max_slot', '1'))),
            'anticipo' => max(0, min(720, (int) self::testo($post, 'anticipo_ore', '0'))),
            'max_giorni' => max(1, min(365, (int) self::testo($post, 'max_giorni', '60'))),
            'accesso' => isset(Costanti::ACCESSI[self::testo($post, 'accesso')]) ? self::testo($post, 'accesso') : 'tutti',
            'appr' => isset($post['approvazione']) ? 1 : 0,
            'rip' => isset($post['ripetizione']) ? 1 : 0,
            'motivo' => isset($post['chiede_motivo']) ? 1 : 0,
        ];
    }

    /**
     * Quello che solo il pannello cambia: tipo, referente (testo), email di notifica.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private static function leggiRiservati(array $post): array
    {
        $emails = array_filter(array_map('trim', preg_split('/[,;\s]+/', self::testo($post, 'email_notifiche')) ?: []), static fn (string $e): bool => filter_var($e, FILTER_VALIDATE_EMAIL) !== false);

        return [
            'tipo' => isset(Costanti::TIPI[self::testo($post, 'tipo')]) ? self::testo($post, 'tipo') : 'aula',
            'referente' => mb_substr(trim(self::testo($post, 'referente')), 0, 150),
            'emails' => implode(', ', $emails),
        ];
    }

    /**
     * Le fasce orarie del modulo (dalle_G_F, alle_G_F: giorno 1-7, fascia 1-2). Una fascia con una sola ora o con la fine prima dell'inizio non si salva.
     *
     * @param array<string, mixed> $post
     * @return array{0: list<array{0: int, 1: string, 2: string}>, 1: list<string>} [fasce, avvisi]
     */
    private static function leggiOrari(array $post): array
    {
        $ora = static fn (string $t): ?string => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) === 1 ? $t . ':00' : null;
        $fasce = [];
        $avvisi = [];
        foreach (Costanti::GIORNI as $g => $nomeGiorno) {
            foreach ([1, 2] as $f) {
                $da = $ora(self::testo($post, "dalle_{$g}_{$f}"));
                $a = $ora(self::testo($post, "alle_{$g}_{$f}"));
                if (!$da && !$a) {
                    continue;
                }
                if (!$da || !$a || $a <= $da) {
                    $avvisi[] = "$nomeGiorno, fascia $f";
                    continue;
                }
                $fasce[] = [$g, $da, $a];
            }
        }

        return [$fasce, $avvisi];
    }

    /**
     * Gli orari di una risorsa (RisorsaRepository::orari: giorno => fasce [dalle, alle]) come le righe della griglia del modulo, una per giorno, con
     * le due fasce già in «HH:MM» (vuote se non ci sono): è quello che si dà al modello viste/pannello/_risorse_orari.
     *
     * @param array<int, list<array{0: string, 1: string}>> $orari
     * @return list<array<string, string>>
     */
    public static function righeOrari(array $orari): array
    {
        $righe = [];
        foreach (Costanti::GIORNI as $g => $nome) {
            $f = $orari[$g] ?? [];
            $hhmm = static fn (?array $fascia, int $i): string => $fascia !== null ? substr((string) $fascia[$i], 0, 5) : '';
            $righe[] = ['giorno' => (string) $g, 'nome' => $nome, 'dalle1' => $hhmm($f[0] ?? null, 0), 'alle1' => $hhmm($f[0] ?? null, 1), 'dalle2' => $hhmm($f[1] ?? null, 0), 'alle2' => $hhmm($f[1] ?? null, 1)];
        }

        return $righe;
    }

    /** @param array<string, mixed> $post */
    private static function testo(array $post, string $campo, string $predefinito = ''): string
    {
        $v = $post[$campo] ?? $predefinito;

        return is_scalar($v) ? (string) $v : $predefinito;
    }

    /**
     * Salva la risorsa (nuova se $id è 0) con colore, docente dell'anagrafe e orari; ritorna l'id.
     * Con un docente le email di notifica e il referente, se vuoti, diventano i suoi. Il docente ($persona) è la sua scheda
     * dell'anagrafe (id, email), $nomeDocente il nome da mostrare come referente.
     *
     * @param array<string, mixed> $v dati validati dal modulo (vedi RisorsaRepository::aggiorna())
     * @param array<string, mixed>|null $persona
     * @param list<array{0: int, 1: string, 2: string}> $fasce [giorno, dalle, alle]
     */
    public function salva(int $paginaId, int $id, array $v, ?string $colore, ?array $persona, ?string $nomeDocente, array $fasce): int
    {
        if ($id) {
            $this->risorse->aggiorna($id, $paginaId, $v);
        } else {
            $id = $this->risorse->crea($paginaId, $v);
        }
        // Colore della riga nella vista a calendario (vuoto = grigio)
        $this->risorse->impostaColore($id, $colore);
        // Sportello di ricevimento di un docente dell'anagrafe: il docente ne gestisce orari e appuntamenti da ricevimento.php
        $this->risorse->impostaPersona($id, $persona['id'] ?? null);
        if ($persona) {
            // Notifiche al docente e referente, se non indicati
            if ($v['emails'] === '' && !empty($persona['email'])) {
                $this->risorse->impostaEmailNotifiche($id, (string) $persona['email']);
            }
            if ($v['referente'] === '') {
                $this->risorse->impostaReferente($id, (string) $nomeDocente);
            }
        }
        $this->risorse->sostituisciOrari($id, $fasce);

        return $id;
    }

    /**
     * Elimina la risorsa solo se non ha prenotazioni future; altrimenti la rende non prenotabile.
     *
     * @return int numero di prenotazioni future (0 = eliminata, altrimenti disattivata)
     */
    public function eliminaODisattiva(int $id): int
    {
        $future = $this->risorse->prenotazioniFuture($id);
        if ($future > 0) {
            $this->risorse->disattiva($id);

            return $future;
        }
        $this->risorse->elimina($id);

        return 0;
    }
}
