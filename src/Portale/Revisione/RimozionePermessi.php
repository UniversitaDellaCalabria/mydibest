<?php

declare(strict_types=1);

namespace App\Portale\Revisione;

use App\Anagrafi\CollegamentiRepository;
use App\Auth\Abilitazioni\AbilitazioniRepository;
use App\Auth\Abilitazioni\ServizioAbilitazioni;
use App\Auth\AvvisoAmministratori;
use App\Auth\UtenteRepository;
use App\Core\Esito;
use App\Didattica\AccessoVerbaliRepository;
use App\Didattica\ConsiglioRepository;
use App\Didattica\SostituzioniOperatori;
use App\Eventi\EventoRepository;
use App\Forms\FormRepository;
use App\Infrastructure\Audit\AuditLog;
use App\Pubblicazioni\PersonePubblicazioni;
use App\Risorse\ResponsabileRisorsaRepository;
use App\SosAule\PersoneSos;
use App\Uffici\UfficiRepository;

/**
 * Toglie un permesso della Revisione dei permessi, data la chiave della riga di RaccoltaPermessi, con le stesse operazioni delle pagine che lo assegnano,
 * e scrive la riga nel registro delle attività. Si può togliere solo un permesso che risulta adesso.
 */
final class RimozionePermessi
{
    public const AZIONE = 'Permesso tolto (revisione)';

    public function __construct(
        private readonly RaccoltaPermessi $raccolta,
        private readonly UtenteRepository $utenti,
        private readonly AvvisoAmministratori $avviso,
        private readonly AbilitazioniRepository $abilitazioniRepo,
        private readonly ServizioAbilitazioni $abilitazioni,
        private readonly CollegamentiRepository $collegamenti,
        private readonly UfficiRepository $uffici,
        private readonly ConsiglioRepository $consigli,
        private readonly ResponsabileRisorsaRepository $risorse,
        private readonly PersoneSos $sos,
        private readonly PersonePubblicazioni $pubblicazioni,
        private readonly FormRepository $forms,
        private readonly EventoRepository $eventi,
        private readonly AccessoVerbaliRepository $verbali,
        private readonly SostituzioniOperatori $sostituzioni,
        private readonly AuditLog $audit
    ) {
    }

    public function togli(string $chiave, int $chiId, string $ip): Esito
    {
        $riga = $this->raccolta->riga($chiave);
        if ($riga === null) {
            return Esito::errore('Questo permesso non risulta più: la tabella è aggiornata.');
        }
        if (!$riga['togli']) {
            return Esito::errore('Questo permesso non si può togliere da qui.');
        }
        $p = explode('|', $chiave);
        if ($p[0] === 'ruolo' && $p[1] === '1' && (int) $p[2] === $chiId) {
            return Esito::errore('Non puoi toglierti da solo il ruolo di amministratore: fallo fare a un altro amministratore.');
        }
        $esito = match ($p[0]) {
            'ruolo' => $this->ruolo((int) $p[1], (int) $p[2], $chiId, $ip),
            'area' => $this->area((int) $p[1], (int) $p[2]),
            'attivita' => $this->attivita((int) $p[1], (int) $p[2], (int) $p[3]),
            'ambito' => $this->fatto(fn () => $this->abilitazioni->revocaAmbito((int) $p[1], $p[2], (int) $p[3])),
            'attesa' => $this->fatto(fn () => $this->collegamenti->eliminaAbilitazioneInAttesa((int) $p[1])),
            'ufficio' => $this->fatto(fn () => $this->uffici->togliPersona((int) $p[1])),
            'consiglio' => $this->fatto(fn () => $this->consigli->eliminaPersona((int) $p[1])),
            'risorsa' => $this->fatto(fn () => $this->risorse->togli((int) $p[1])),
            'sosref' => $this->sos->togliReferente($p[1], (int) $p[2] ?: null, implode('|', array_slice($p, 3))),
            'sosstud' => $this->sos->togliStudente((int) $p[1]),
            'pubbl' => $this->pubblicazioni->togli($p[1], implode('|', array_slice($p, 2))),
            'form' => $this->fatto(fn () => $this->forms->togliGestore((int) $p[1], (int) $p[2])),
            'referente' => $this->referente((int) $p[1], $p[2]),
            // come nel pannello della Didattica: la password resta in elenco, ma non fa più entrare
            'verbali' => $this->fatto(fn () => $this->verbali->imposta((int) $p[1], false)),
            'sostituzione' => $this->fatto(fn () => $this->sostituzioni->elimina((int) $p[1])),
            default => Esito::errore('Permesso sconosciuto.'),
        };
        if (!$esito->riuscito) {
            return $esito;
        }
        $this->audit->registra($chiId, self::AZIONE, ['Persona' => $riga['persona'], 'Permesso' => $riga['permesso']], $ip);

        return Esito::ok('Tolto a ' . $riga['persona'] . ': ' . $riga['permesso'] . '.');
    }

    private function fatto(\Closure $operazione): Esito
    {
        $operazione();

        return Esito::ok('Permesso tolto.');
    }

    /** Toglie il ruolo (principale e secondari). Se era il principale, la persona torna al gruppo che dà la sua matricola. */
    private function ruolo(int $ruolo, int $uid, int $chiId, string $ip): Esito
    {
        $prima = $this->utenti->perId($uid);
        if ($prima === null) {
            return Esito::errore('L\'utente non esiste più.');
        }
        $destinatari = $this->avviso->destinatari();
        $secondari = array_filter(array_map('trim', explode(',', (string) ($prima['ruoli_secondari'] ?? ''))), static fn (string $r): bool => $r !== '' && $r !== (string) $ruolo);
        $principale = (int) $prima['ruolo_id'];
        if ($principale === $ruolo) {
            // 4 Docente/Dipendente, 3 Studente, 5 Ospite
            $principale = trim((string) ($prima['matricola_dipendente'] ?? '')) !== '' ? 4 : (trim((string) ($prima['matricola_studente'] ?? '')) !== '' ? 3 : 5);
        }
        $this->utenti->aggiornaDaAdmin($uid, $principale, implode(',', $secondari), null, '', null);
        $this->avviso->seCambiato($prima, $this->utenti->perId($uid), $destinatari, $chiId, $ip);

        return Esito::ok('Permesso tolto.');
    }

    private function area(int $paginaId, int $uid): Esito
    {
        $riga = $this->abilitazioniRepo->gestoriArea($paginaId);
        if ($riga !== null) {
            [$json, $csv] = self::senza($riga, $uid);
            $this->abilitazioniRepo->salvaGestoriArea($paginaId, $json, $csv);
            $this->abilitazioniRepo->togliGestorePrincipale($paginaId, $uid);
        }

        return Esito::ok('Permesso tolto.');
    }

    private function attivita(int $eventoId, int $paginaId, int $uid): Esito
    {
        foreach ($this->abilitazioniRepo->gestoriAttivitaAreaConTitolo($paginaId) as $riga) {
            if ((int) $riga['id'] === $eventoId) {
                [$json, $csv] = self::senza($riga, $uid);
                $this->abilitazioniRepo->salvaGestoriAttivita($eventoId, $json, $csv);

                return Esito::ok('Permesso tolto.');
            }
        }

        return Esito::errore('L\'attività non esiste più.');
    }

    private function referente(int $eventoId, string $impronta): Esito
    {
        $restano = array_values(array_filter(json_decode($this->raccolta->referentiDi($eventoId), true) ?: [],
            static fn (mixed $r): bool => !is_array($r) || RaccoltaPermessi::improntaReferente($r) !== $impronta));
        $this->eventi->salvaReferenti($eventoId, $restano ? (string) json_encode($restano, JSON_UNESCAPED_UNICODE) : null);

        return Esito::ok('Permesso tolto.');
    }

    /**
     * @param array<string, mixed> $riga con gestori_utenti_ids e permessi_gestori_json
     * @return array{0: string, 1: string} JSON ed elenco CSV senza quell'utente
     */
    private static function senza(array $riga, int $uid): array
    {
        $json = json_decode((string) ($riga['permessi_gestori_json'] ?? '') ?: '{}', true) ?: [];
        unset($json[$uid]);
        $csv = array_diff(array_filter(array_map('trim', explode(',', (string) ($riga['gestori_utenti_ids'] ?? '')))), [(string) $uid]);

        return [(string) json_encode($json), implode(',', $csv)];
    }
}
