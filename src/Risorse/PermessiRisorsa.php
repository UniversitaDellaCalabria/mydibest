<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Auth\Abilitazioni\IdsGestori;
use App\Auth\Abilitazioni\ServizioAbilitazioni;
use App\Auth\Permessi;

/**
 * Chi gestisce una risorsa: UNA sola regola, usata da ogni pagina che lascia modificare una risorsa a chi non è l'amministratore del portale
 * (oggi «Gestisci la risorsa», risorsa_gestisci.php).
 *
 * Gestisce la risorsa:
 *  - l'amministratore;
 *  - chi gestisce l'AREA della risorsa (gestore dell'area, o abilitato al modulo intero «Calendari e risorse»: le stesse due strade del pannello,
 *    Permessi::gestoreArea), su tutte le risorse di quell'area;
 *  - un referente della risorsa (persona dell'anagrafe, o membro di un ufficio referente, con l'email verificata), anche se non è abilitato ad
 *    approvare: approvare è un permesso in più dei referenti, gestire la risorsa no.
 * Il gestore può quindi tutto quello che può il referente. Aggiungere o togliere i referenti ed eliminare la risorsa NON sono di questa classe:
 * restano del gestore e dell'amministratore, nel pannello.
 *
 * Non duplica le regole: chiama IdsGestori e ServizioAbilitazioni (area), Permessi::eAmministratoreDa (amministratore) e
 * ServizioResponsabiliRisorse (referenti).
 */
final class PermessiRisorsa
{
    public function __construct(
        private readonly RisorsaRepository $risorse,
        private readonly ServizioResponsabiliRisorse $responsabili,
        private readonly ServizioAbilitazioni $abilitazioni,
    ) {
    }

    /**
     * @param array<string, mixed>|null $utente riga di utenti (null = non collegato)
     * @param array<string, mixed> $risorsa con almeno 'id' e 'pagina_id'
     */
    public function puoGestire(?array $utente, array $risorsa): bool
    {
        $uid = (int) ($utente['id'] ?? 0);
        $id = (int) ($risorsa['id'] ?? 0);
        if ($utente === null || $uid <= 0 || $id <= 0) {
            return false;
        }
        if (Permessi::eAmministratoreDa($utente)) {
            return true;
        }
        if ($this->gestoreDellArea($uid, $this->risorse->area((int) ($risorsa['pagina_id'] ?? 0)))) {
            return true;
        }

        return $this->responsabili->responsabileDi($utente, $id);
    }

    /**
     * Le risorse che la persona può gestire (unione di amministratore, gestore dell'area e referente, senza doppioni), in ordine di area e di risorsa,
     * ognuna con il titolo dell'area, le prenotazioni da approvare e in programma e «come»: i motivi per cui la gestisce
     * (['amministratore'], ['gestore'], ['referente'] o più insieme).
     *
     * @param array<string, mixed>|null $utente
     * @return list<array<string, mixed>>
     */
    public function risorseGestibili(?array $utente): array
    {
        $uid = (int) ($utente['id'] ?? 0);
        if ($utente === null || $uid <= 0) {
            return [];
        }
        /** @var array<int, list<string>> $come id risorsa => motivi */
        $come = [];
        $referente = [];
        foreach ($this->responsabili->risorseDi($utente) as $r) {
            $come[(int) $r['id']][] = 'referente';
            $referente[(int) $r['id']] = $r;
        }
        $admin = Permessi::eAmministratoreDa($utente);
        if ($admin) {
            $righe = $this->risorse->conConteggi();
            foreach ($righe as $r) {
                $come[(int) $r['id']][] = 'amministratore';
            }
        } else {
            foreach ($this->risorse->areeConRisorse() as $area) {
                if (!$this->gestoreDellArea($uid, $area)) {
                    continue;
                }
                foreach ($this->risorse->dellArea((int) $area['id']) as $r) {
                    $come[(int) $r['id']][] = 'gestore';
                }
            }
            $righe = $this->risorse->conConteggi(array_keys($come));
        }
        $out = [];
        foreach ($righe as $r) {
            $id = (int) $r['id'];
            $r['come'] = array_values(array_unique($come[$id] ?? []));
            $r['puo_approvare'] = isset($referente[$id]) ? (string) $referente[$id]['puo_approvare'] : '0';
            $out[] = $r;
        }

        return $out;
    }

    /**
     * La persona gestisce almeno una risorsa? (è la domanda della voce di menu e della tessera «Le mie risorse»: più leggera di risorseGestibili(),
     * non conta le prenotazioni). Stesse tre strade: referente, amministratore, gestore di un'area che ha risorse.
     *
     * @param array<string, mixed>|null $utente
     */
    public function gestisceAlmenoUna(?array $utente): bool
    {
        $uid = (int) ($utente['id'] ?? 0);
        if ($utente === null || $uid <= 0) {
            return false;
        }
        if ($this->responsabili->risorseDi($utente) !== []) {
            return true;
        }
        foreach ($this->risorse->areeConRisorse() as $area) {
            if (Permessi::eAmministratoreDa($utente) || $this->gestoreDellArea($uid, $area)) {
                return true;
            }
        }

        return false;
    }

    /**
     * La regola di chi vede i NOMI nel calendario: chi gestisce la risorsa (amministratore, gestore dell'area, anche il solo referente). Restituisce una
     * funzione fn(array $risorsa): bool da dare alla vista a calendario (opzione `vede_nomi`), che la chiede per ogni risorsa; la risposta si ricorda
     * per risorsa, così un calendario con tante righe non rifà le stesse domande. Non collegato = nessuno.
     *
     * @param array<string, mixed>|null $utente
     */
    public function vedeNomi(?array $utente): \Closure
    {
        $ricordate = [];

        return function (array $risorsa) use ($utente, &$ricordate): bool {
            $id = (int) ($risorsa['id'] ?? 0);

            return $ricordate[$id] ??= $this->puoGestire($utente, $risorsa);
        };
    }

    /**
     * La persona gestisce l'AREA della risorsa (amministratore o gestore dell'area, non il solo referente)? Decide dove si approva: chi gestisce
     * l'area ha l'elenco delle prenotazioni nel pannello, il solo referente le ha in «Le mie risorse».
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $risorsa con almeno 'pagina_id'
     */
    public function gestisceLArea(?array $utente, array $risorsa): bool
    {
        $uid = (int) ($utente['id'] ?? 0);
        if ($utente === null || $uid <= 0) {
            return false;
        }

        return Permessi::eAmministratoreDa($utente) || $this->gestoreDellArea($uid, $this->risorse->area((int) ($risorsa['pagina_id'] ?? 0)));
    }

    /** @param array<string, mixed>|null $area riga di pagine_eventi */
    private function gestoreDellArea(int $uid, ?array $area): bool
    {
        if ($area === null) {
            return false;
        }

        return in_array($uid, IdsGestori::daCampi($area['gestore_utente_id'] ?? 0, $area['gestori_utenti_ids'] ?? '', $area['permessi_gestori_json'] ?? ''), true)
            || $this->abilitazioni->areaNelModuloUtente($uid, $area);
    }
}
