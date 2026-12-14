<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\Orologio;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\SosAule\AuleRepository;
use App\SosAule\CodaInterventi;
use App\SosAule\Costanti;
use App\SosAule\ImpostazioniSos;
use App\SosAule\ServizioSos;

/**
 * API dell'app Android: GET api/app/v1/sos[?aula=<codice del cartello>] → quello che serve al form «SOS aula»: se è attivo, chi guarda può
 * inviare o interviene, le aule, i tipi di problema, le urgenze, i campi com'è impostati nel pannello e le sue segnalazioni. Le stesse cose che
 * mostra sos.php (ServizioSos::campiDelForm). Se il pannello chiede campi che l'app non ha, `sul_sito` dice perché e l'invio si fa dalla pagina.
 */
final class PaginaAppSos implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly ServizioSos $servizio,
        private readonly ImpostazioniSos $impostazioni,
        private readonly CodaInterventi $coda,
        private readonly AuleRepository $aule,
        private readonly PaginaSos $pagina,
        private readonly Orologio $orologio,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if ($r->metodo() !== 'GET') {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 405);
        }
        $utente = $this->utente();
        if (!$utente) {
            return Risposta::json(['ok' => false, 'errore' => 'Non sei collegato.'], 401);
        }
        $aperto = $this->impostazioni->aperto();
        $puo = $aperto && $this->servizio->puoInviare($utente);
        $impostazioni = $this->impostazioni->tutte();
        $risposta = [
            'ok' => true,
            'aperto' => $aperto,
            'puo_inviare' => $puo,
            'interviene' => $this->coda->ammesso($utente),
            'telefono_riserva' => trim((string) $impostazioni['telefono_riserva']),
            'mie' => array_map(static fn (array $m): array => ['titolo' => $m['titolo'], 'sotto' => $m['sotto'], 'stato' => $m['stato'], 'link' => $m['href']], $this->pagina->mie($utente)),
        ];
        if (!$puo) {
            return Risposta::json($risposta + ['messaggio' => $aperto ? 'Il tuo profilo non può inviare segnalazioni SOS.' : 'Il servizio SOS aule non è attivo.']);
        }

        $campi = $this->servizio->campiDelForm();
        $fissi = $campi['fissi'];
        $sulSito = '';
        foreach ($campi['aggiunti'] as $c) {
            if ($c['visibile'] && $c['obbligatorio']) {
                $sulSito = 'La segnalazione chiede altri dati.';
            }
        }
        if ($fissi['insegnamento']['visibile'] && $fissi['insegnamento']['obbligatorio']) {
            $sulSito = "La segnalazione chiede l'insegnamento.";
        }
        $codice = (string) $r->query('aula', '');
        $trovata = $codice === '' ? null : $this->aule->perCodice($codice);
        $campo = static fn (string $k): array => [
            'etichetta' => (string) $fissi[$k]['etichetta'], 'aiuto' => (string) $fissi[$k]['aiuto'],
            'visibile' => (bool) $fissi[$k]['visibile'], 'obbligatorio' => (bool) $fissi[$k]['obbligatorio'],
        ];

        return Risposta::json($risposta + [
            'sul_sito' => $sulSito,
            'link_sito' => PaginaSos::url($codice),
            'introduzione' => trim((string) $impostazioni['testo_introduttivo']),
            'fuori_orario' => $this->impostazioni->fuoriOrario($this->orologio->adesso()),
            'aule' => array_values(array_map(static fn (array $a): array => ['id' => (int) $a['id'], 'nome' => (string) $a['nome'], 'edificio' => (string) $a['edificio']], $campi['aule'])),
            'aula_scelta' => $trovata !== null && !$trovata['vecchio'] ? (int) $trovata['aula']['id'] : 0,
            'cartello_vecchio' => $trovata !== null && $trovata['vecchio'],
            'tipi' => array_values(array_map(static fn (array $t): array => [
                'id' => (int) $t['id'], 'nome' => (string) $t['nome'], 'aiuto' => (string) ($t['aiuto'] ?? ''), 'chiede_testo' => !empty($t['chiede_testo']),
            ], $campi['tipi'])),
            'urgenze' => array_map(static fn (string $k, string $t): array => ['id' => $k, 'testo' => $t], array_keys(Costanti::URGENZE), Costanti::URGENZE),
            'descrizione' => $campo('descrizione') + ['massimo' => Costanti::MAX_DESCRIZIONE],
            'telefono' => $campo('telefono') + ['valore' => $this->pagina->telefonoDalProfilo($utente), 'massimo' => Costanti::MAX_TELEFONO],
            'foto' => $campo('foto'),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function utente(): ?array
    {
        $id = (int) $this->sessione->leggi('utente_id');

        return $id > 0 ? $this->utenti->perId($id) : null;
    }
}
