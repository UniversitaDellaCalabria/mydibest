<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Anagrafi\Anagrafe;
use App\Anagrafi\ServizioPersone;
use App\Assistenza\OperatoriAssistenza;
use App\Assistenza\Push\ServizioPush;
use App\Assistenza\Push\SottoscrizioniRepository;
use App\Auth\EmailNonVerificata;
use App\Auth\Passkey\TelefoniCollegati;
use App\Auth\Permessi;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\CategorieAvvisi;
use App\Portale\ConfigurazioneRepository;
use App\SosAule\CodaInterventi;

/**
 * API dell'app per la schermata «Profilo».
 *  - GET api/app/v1/profilo → {ok, nome, dati, modifica, notifiche, telefoni, pagine}: i dati di profilo.php (in sola lettura), le categorie di notifica,
 *    per gli operatori dell'assistenza «silenzia» e «solo le mie», i telefoni con «Resta collegato» e i collegamenti in fondo;
 *  - POST azione=categoria (categoria, attiva) | operatore (silenzia in minuti e/o solo_mie) | scollega (id) → {ok, messaggio?}. Il token CSRF lo
 *    controlla il Nucleo. Si cambia solo ciò che è di chi è collegato.
 * Stessi Servizi e stesse regole del profilo, di push_persona_ajax.php, di admin/push_ajax.php e di «Telefoni collegati». In «Entra come…» notifiche
 * e telefoni non ci sono (come sul sito) e la guardia ferma ogni POST.
 */
final class PaginaAppProfilo implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly ServizioPersone $persone,
        private readonly ServizioPush $push,
        private readonly CodaInterventi $sos,
        private readonly OperatoriAssistenza $operatori,
        private readonly TelefoniCollegati $telefoni,
        private readonly ConfigurazioneRepository $configurazione,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if ($r->metodo() !== 'GET' && !$r->eUnPost()) {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 405);
        }
        $uid = (int) $this->sessione->leggi('utente_id');
        $utente = $uid > 0 ? $this->utenti->perId($uid) : null;
        if (!$utente) {
            return Risposta::json(['ok' => false, 'errore' => 'Non sei collegato.'], 401);
        }

        return $r->eUnPost() ? $this->cambia($r, $utente) : $this->mostra($utente);
    }

    /** @param array<string, mixed> $utente */
    private function cambia(Richiesta $r, array $utente): Risposta
    {
        $uid = (int) $utente['id'];
        switch ((string) $r->post('azione', '')) {
            case 'categoria':
                $errore = $this->push->scegliCategoria($uid, (string) $r->post('categoria', ''), $r->post('attiva', '') === '1');

                return $errore === null ? Risposta::json(['ok' => true]) : Risposta::json(['ok' => false, 'errore' => $errore], 400);
            case 'operatore':
                if (!$this->operatori->eOperatore($utente)) {
                    return Risposta::json(['ok' => false, 'errore' => 'Accesso negato.'], 403);
                }
                $solo = $r->post('solo_mie', null);
                $minuti = $r->post('silenzia', null);
                $solo = $solo === null ? $this->push->leggiPreferenze($uid)['solo_mie'] : $solo === '1';
                // senza «silenzia» si cambia solo «solo le mie»: il silenzio in corso resta
                $minuti === null ? $this->push->soloMie($uid, $solo) : $this->push->preferenze($uid, max(0, (int) $minuti), $solo);

                return Risposta::json(['ok' => true]);
            case 'scollega':
                return $this->telefoni->scollega($uid, (int) $r->post('id', 0))
                    ? Risposta::json(['ok' => true, 'messaggio' => 'Telefono scollegato.'])
                    : Risposta::json(['ok' => false, 'errore' => 'Non è stato possibile scollegare.'], 404);
            default:
                return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 400);
        }
    }

    /** @param array<string, mixed> $utente */
    private function mostra(array $utente): Risposta
    {
        $visione = $this->telefoni->inSimulazione();
        $persona = empty($utente['persona_id']) ? null : $this->persone->persona((string) $utente['persona_id']);

        return Risposta::json([
            'ok' => true,
            'nome' => trim(($utente['nome'] ?? '') . ' ' . ($utente['cognome'] ?? '')),
            'dati' => self::dati($utente, $persona),
            'modifica' => $persona !== null ? 'profilo.php#scheda-ateneo' : 'profilo.php#email',
            'notifiche' => $visione || !$this->push->attivo() ? null : $this->notifiche($utente),
            'telefoni' => $visione ? [] : array_map(static fn (array $t): array => [
                'id' => $t['id'], 'modello' => $t['modello'], 'questo' => $t['questo'],
                'attivato' => self::giorno($t['attivato']), 'ultimo' => self::giorno($t['ultimo']), 'scade' => self::giorno($t['scade']),
            ], $this->telefoni->elenco((int) $utente['id'])),
            'pagine' => $this->pagine(),
        ]);
    }

    /**
     * @param array<string, mixed>      $utente
     * @param array<string, mixed>|null $persona la scheda dell'anagrafe di Ateneo
     * @return list<array{etichetta: string, valore: string}>
     */
    private static function dati(array $utente, ?array $persona): array
    {
        $ruoli = [UtenteRepository::NOMI_RUOLI[(int) ($utente['ruolo_id'] ?? 0)] ?? 'Sconosciuto'];
        foreach (explode(',', (string) ($utente['ruoli_secondari'] ?? '')) as $altro) {
            $ruoli[] = UtenteRepository::NOMI_RUOLI[(int) trim($altro)] ?? '';
        }
        $email = trim((string) ($utente['email'] ?? ''));
        $diAteneo = [];
        if ($persona !== null) {
            $voci = [];
            foreach ([Anagrafe::GRUPPI_PERSONALE[$persona['gruppo'] ?? ''] ?? '', $persona['ruolo'] ?? ''] as $v) {
                if (trim((string) $v) !== '') {
                    $voci[mb_strtolower(trim((string) $v))] = trim((string) $v);
                }
            }
            $diAteneo = [
                'Ruolo di Ateneo' => implode(' · ', $voci),
                'Struttura' => (string) ($persona['struttura'] ?? ''),
                'Settore' => trim((string) ($persona['ssd'] ?? '')) !== '' ? $persona['ssd_cod'] . ' – ' . $persona['ssd'] : '',
            ];
        }
        $tutti = [
            'Email' => $email === '' ? 'non impostata' : $email . (EmailNonVerificata::indirizzo($utente) !== null ? ' (non confermata)' : ''),
            'Ruolo' => implode(', ', array_unique(array_filter($ruoli))),
            'Matricola studente' => (string) ($utente['matricola_studente'] ?? ''),
            'Matricola dipendente' => (string) ($utente['matricola_dipendente'] ?? ''),
        ] + $diAteneo;
        $out = [];
        foreach ($tutti as $etichetta => $valore) {
            if (trim($valore) !== '') {
                $out[] = ['etichetta' => $etichetta, 'valore' => trim($valore)];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $utente
     * @return array<string, mixed>
     */
    private function notifiche(array $utente): array
    {
        $uid = (int) $utente['id'];
        $spente = $this->push->categorieSpente($uid);
        $categorie = [];
        foreach (CategorieAvvisi::daScegliere(Permessi::eAmministratoreDa($utente)) as $chiave => $etichetta) {
            $categorie[] = ['chiave' => $chiave, 'etichetta' => $etichetta, 'accesa' => !in_array($chiave, $spente, true)];
        }
        $operatore = $this->operatori->eOperatore($utente);
        $sempre = [];
        if ($this->sos->ammesso($utente)) {
            $sempre[] = CategorieAvvisi::CATEGORIE[CategorieAvvisi::SOS]['etichetta'];
        }
        if ($operatore) {
            $sempre[] = CategorieAvvisi::CATEGORIE[CategorieAvvisi::ASSISTENZA]['etichetta'];
        }
        $chat = null;
        if ($operatore) {
            $preferenze = $this->push->leggiPreferenze($uid);
            $chat = [
                // senza un dispositivo iscritto alle chat non c'è niente da silenziare: si accendono dalla pagina Assistenza
                'attive' => $this->push->haDispositivo($uid, SottoscrizioniRepository::OPERATORE),
                'silenzia_fino' => $preferenze['silenzia_fino'] === null ? '' : date('H:i \d\e\l d/m', (int) strtotime($preferenze['silenzia_fino'])),
                'solo_mie' => $preferenze['solo_mie'],
            ];
        }

        return ['categorie' => $categorie, 'sempre' => $sempre, 'chat' => $chat];
    }

    /** I collegamenti in fondo alla schermata. @return list<array{testo: string, link: string}> */
    private function pagine(): array
    {
        $pagine = [['testo' => 'Informativa privacy', 'link' => 'privacy.php']];
        // come nel piè di pagina: la dichiarazione c'è solo se è impostata come indirizzo http(s)
        $accessibilita = trim((string) ($this->configurazione->riga()['url_accessibilita'] ?? ''));
        if (preg_match('#^https?://#i', $accessibilita) === 1) {
            $pagine[] = ['testo' => 'Dichiarazione di accessibilità', 'link' => $accessibilita];
        }
        $pagine[] = ['testo' => 'Assistenza', 'link' => 'assistenza.php'];

        return $pagine;
    }

    private static function giorno(string $quando): string
    {
        return $quando !== '' ? date('d/m/Y', (int) strtotime($quando)) : 'mai';
    }
}
