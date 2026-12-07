<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Risorse\RisorsaRepository;
use App\Risorse\ServizioMezzo;
use App\Risorse\ServizioRisorse;

/**
 * Base delle prove del passo R5a (mezzi prenotati «dal… al…»): la base di «Gestisci la risorsa» (due aree, risorse, persone, Container vero con sessione, posta
 * e orologio finti, «oggi» = sabato 05/12/2026, ore 09:00) più un mezzo, il «Doblò» dell'area 1: modalità «periodo», passi di 30 minuti, nessun orario scritto
 * (si prende e si riporta a qualunque ora), nessuna approvazione, fino a 60 giorni da oggi, nessun anticipo. Persone: Ugo (4) e Dario (6) prenotano, Maria (7) pure,
 * Gino (2) gestisce l'area, Ada (1) è amministratrice, Rita (3) è referente del solo Microscopio. Le colonne della v164 sono aggiunte alle tabelle scritte a mano.
 * Il ritiro e la riconsegna sono accesi (ritiro_riconsegna = 1, come la migrazione v170 fa per i mezzi «dal… al…» di prima).
 */
abstract class MezzoBase extends GestisciRisorsaBase
{
    protected const MARIA = 7;

    protected int $doblo = 0;

    protected function tabelle(): array
    {
        return parent::tabelle() + [
            'risorse_scadenze' => self::tabellaVera('risorse_scadenze'),                    // il cron dei promemoria legge anche le scadenze…
            'prenotazioni_risorse_attesa' => self::tabellaVera('prenotazioni_risorse_attesa'),   // …e le liste d'attesa
            'personale_ateneo' => self::tabellaVera('personale_ateneo'),                    // i nominativi di «Chi guidava» nella riconsegna (D3)
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->allineaColonne();
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, ruolo_id, ruoli_secondari) VALUES (7, 'Maria', 'Autista', 'maria@x.it', 5, '')");
        $this->doblo = $this->risorsa(self::AREA1, 'Doblò', 'veicolo');
        $this->ris['Doblò'] = $this->doblo;
        $this->db->esegui('DELETE FROM risorse_orari WHERE risorsa_id = ?', [$this->doblo]);
        $this->db->esegui("UPDATE risorse SET modalita = 'periodo', ritiro_riconsegna = 1, durata_slot = 30, max_giorni = 60, anticipo_ore = 0, chiede_motivo = 0 WHERE id = ?", [$this->doblo]);
    }

    protected function servizio(): ServizioRisorse
    {
        return $this->c->get(ServizioRisorse::class);
    }

    protected function mezzo(): ServizioMezzo
    {
        return $this->c->get(ServizioMezzo::class);
    }

    protected function repo(): RisorsaRepository
    {
        return $this->c->get(RisorsaRepository::class);
    }

    /** @return array{codici: list<string>, saltate: array<string, string>, errore: ?string, stato: string, serie: ?string} */
    protected function prenota(int $utente, string $inizio, string $fine, string $motivo = 'Missione', string $mezzo = 'Doblò', array $extra = []): array
    {
        return $this->servizio()->prenotaPeriodo($this->riga($mezzo), $this->utente($utente), $inizio, $fine, $motivo, $extra);
    }

    /** Una prenotazione scritta direttamente nel database (per preparare i casi): ritorna il codice. */
    protected function inserisci(int $utente, string $inizio, string $fine, string $codice, string $stato = 'confermata', ?string $ritirata = null, ?string $riconsegnata = null, ?int $km = null): string
    {
        $u = $this->utente($utente);
        $this->db->esegui(
            'INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice, ritirata_il, riconsegnata_il, km_riconsegna) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->doblo, $utente, $u['nome'], $u['cognome'], strtolower((string) $u['email']), $inizio, $fine, 'Missione', $stato, $codice, $ritirata, $riconsegnata, $km]
        );

        return $codice;
    }

    /** @return array<string, mixed> */
    protected function prenotazioneDi(string $codice): array
    {
        return $this->db->riga('SELECT * FROM prenotazioni_risorse WHERE codice = ?', [$codice]) ?? [];
    }
}
