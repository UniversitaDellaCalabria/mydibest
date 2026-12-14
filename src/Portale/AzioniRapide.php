<?php

declare(strict_types=1);

namespace App\Portale;

use App\Assistenza\OrariAssistenza;
use App\Auth\GruppiUtente;
use App\Auth\Pubblico;
use App\Didattica\ModuloRepository;
use App\Pubblicazioni\ApprovazionePubblicazioni;
use App\Pubblicazioni\ImpostazioniPubblicazioni;
use App\Pubblicazioni\PubblicazioniRepository;
use App\Pubblicazioni\ServizioPubblicazioni;
use App\Risorse\AreePrenotabili;
use App\Risorse\RisorsaRepository;
use App\Risorse\ServizioRisorse;
use App\SosAule\CodaInterventi;
use App\SosAule\ImpostazioniSos;
use App\SosAule\ServizioSos;

/**
 * I pulsanti «Cosa vuoi fare?» della Home dell'app: quali ci sono, per chi e dove portano. Li decide il portale.
 *
 * Ogni pulsante compare solo se il suo servizio è acceso, con lo stesso interruttore che usa la pagina di arrivo (aree visibili, risorse attive,
 * moduli pubblicati, pubblicazioni aperte, SOS aperto, assistenza attiva); a chi è entrato, solo se quella pagina lo lascia fare (stesse regole:
 * puoPrenotare, puoInviare). Chi non è entrato vede le azioni pubbliche oppure, se dice chi è, quelle del suo profilo (con «serve l'accesso»
 * dove serve): la scelta cambia solo l'elenco, non dà nessun permesso.
 */
final class AzioniRapide
{
    /** La scelta «Sono:» di chi non è entrato => i profili di App\Auth\Pubblico che ne seguono. */
    private const SCELTE = [
        'studente' => ['nome' => 'Studente', 'profili' => [Pubblico::STUDENTI, Pubblico::REGISTRATI]],
        'personale' => ['nome' => 'Docente o personale', 'profili' => [Pubblico::DOCENTI, Pubblico::PTA, Pubblico::PERSONALE, Pubblico::REGISTRATI]],
        'scuola' => ['nome' => 'Scuola', 'profili' => [Pubblico::SCUOLE, Pubblico::ESTERNI, Pubblico::REGISTRATI]],
        'azienda' => ['nome' => 'Azienda o ente', 'profili' => [Pubblico::AZIENDE, Pubblico::ESTERNI, Pubblico::REGISTRATI]],
    ];

    /** Gruppo di AreePrenotabili => [chiave, titolo, icona] */
    private const PRENOTAZIONI = [
        'laboratori' => ['laboratorio', 'Prenota un laboratorio', 'laboratorio'],
        'aule' => ['aula', "Prenota un'aula", 'aula'],
        'auto' => ['auto', "Prenota un'auto", 'auto'],
        'altro' => ['altro', 'Sportelli e altre prenotazioni', 'altro'],
    ];

    public function __construct(
        private readonly FonteAree $aree,
        private readonly AreePrenotabili $prenotabili,
        private readonly RisorsaRepository $risorse,
        private readonly ServizioRisorse $servizioRisorse,
        private readonly GruppiUtente $gruppi,
        private readonly ImpostazioniPubblicazioni $pubblicazioni,
        private readonly ServizioPubblicazioni $servizioPubblicazioni,
        private readonly ApprovazionePubblicazioni $approvazione,
        private readonly PubblicazioniRepository $richieste,
        private readonly ImpostazioniSos $sos,
        private readonly ServizioSos $servizioSos,
        private readonly ModuloRepository $moduli,
        private readonly OrariAssistenza $assistenza,
        private readonly CodaInterventi $interventi,
    ) {
    }

    /** @return list<array{chiave: string, nome: string}> le scelte di «Sono:» */
    public static function scelte(): array
    {
        return array_map(static fn (string $k, array $s): array => ['chiave' => $k, 'nome' => $s['nome']], array_keys(self::SCELTE), self::SCELTE);
    }

    public static function sceltaValida(string $sono): bool
    {
        return isset(self::SCELTE[$sono]);
    }

    /**
     * @param array<string, mixed>|null $utente la riga di utenti, null = non entrato
     * @param string $sono la scelta di chi non è entrato ('' = nessuna); per chi è entrato non conta
     * @return list<array{chiave: string, titolo: string, icona: string, link: string, accesso: bool}>
     */
    public function per(?array $utente, string $sono = ''): array
    {
        $entrato = $utente !== null;
        if ($entrato) {
            $profili = Pubblico::profiliUtente($utente, $this->gruppi->nomi($utente));
        } else {
            $profili = self::SCELTE[$sono]['profili'] ?? [];
        }
        $senzaScelta = !$entrato && $profili === [];
        $e = static fn (string ...$p): bool => (bool) array_intersect($p, $profili);
        $out = [];
        $metti = static function (string $chiave, string $titolo, string $link, bool $serveAccesso = false, ?string $icona = null) use (&$out, $entrato): void {
            $out[] = ['chiave' => $chiave, 'titolo' => $titolo, 'icona' => $icona ?? $chiave, 'link' => $link, 'accesso' => $serveAccesso && !$entrato];
        };

        $fsl = [];
        $conEventi = false;
        foreach ($this->aree->areeVisibili() as $a) {
            match (Sezioni::tipoArea($a)) {
                'fsl' => $fsl[] = $a,
                'calendario' => null,
                default => $conEventi = true,
            };
        }
        if ($conEventi) {
            $metti('evento', 'Prenota un evento', 'agenda.php');
        }
        // «esterni» da solo non dice se è una scuola o un'azienda: vede tutte e due; chi è l'una non vede la cosa dell'altra
        if ($fsl && ($senzaScelta || $e(Pubblico::SCUOLE) || ($e(Pubblico::ESTERNI) && !$e(Pubblico::AZIENDE)))) {
            $metti('scuola', 'Formazione Scuola Lavoro', count($fsl) === 1 ? rawurlencode((string) $fsl[0]['slug']) . '.php' : 'orientamento.php');
        }

        foreach ($this->prenotabili->perTipo($utente) as $g) {
            if (!$senzaScelta && !$this->puoPrenotareQualcosa($g, $utente, $profili)) {
                continue;
            }
            [$chiave, $titolo, $icona] = self::PRENOTAZIONI[$g['chiave']];
            $metti($chiave, $titolo, 'prenotazioni.php#gruppo-' . $g['chiave'], true, $icona);
        }

        if ($this->pubblicazioni->aperta()
            && ($entrato ? $this->servizioPubblicazioni->puoInviare($utente) : (bool) array_intersect($profili, $this->pubblicazioni->chiPuoInviare()))) {
            $metti('pubblicazione', 'Richiedi una pubblicazione', 'richiesta_pubblicazione.php', true);
        }
        // le schermate dell'app: quello che si è chiesto e, per chi approva, quello che aspetta una decisione. A procedura chiusa restano solo se c'è qualcosa da vedere
        if ($entrato && ($this->richieste->delUtente((int) $utente['id']) !== [] || ($this->pubblicazioni->aperta() && $this->servizioPubblicazioni->puoInviare($utente)))) {
            $metti('mie_pubblicazioni', 'Le mie pubblicazioni', 'area_personale.php?vista=pubblicazioni', false, 'pubblicazione');
        }
        if ($entrato && $this->approvazione->puoApprovare($utente)) {
            $quante = $this->approvazione->contaDaFare($utente);
            $metti('pubblicazioni_approva', 'Pubblicazioni da approvare' . ($quante > 0 ? ' (' . $quante . ')' : ''), 'approva_pubblicazioni.php', false, 'pubblicazione');
        }
        if ($this->sos->aperto()
            && ($entrato ? $this->servizioSos->puoInviare($utente) : (bool) array_intersect($profili, $this->sos->chi()))) {
            $metti('sos', 'Aiuto in aula (SOS)', 'sos.php', true);
        }
        // chi interviene (referenti, riserva, studenti in servizio): a servizio spento il pulsante resta solo se ha ancora qualcosa in mano
        if ($entrato && $this->interventi->ammesso($utente)) {
            $schede = $this->sos->aperto() ? null : $this->interventi->schede($utente);
            if ($schede === null || $schede['da_fare'] !== [] || $schede['in_corso'] !== []) {
                $metti('sos_interventi', 'Richieste SOS', 'sos_interventi.php', false, 'sos');
            }
        }
        if (($senzaScelta || $e(Pubblico::STUDENTI)) && $this->moduli->pubblicatiPerCategoria()) {
            $metti('modulistica', 'Modulistica e pratiche', 'modulistica.php');
        }
        if ($e(Pubblico::PERSONALE, Pubblico::DOCENTI, Pubblico::PTA) && $this->moduli->pubblicatiPerCategoria(ModuloRepository::AMBITO_AMMINISTRAZIONE)) {
            $metti('modulistica_amministrativa', 'Modulistica amministrativa', 'modulistica_amministrativa.php', false, 'modulistica');
        }
        if ($senzaScelta || $e(Pubblico::AZIENDE) || ($e(Pubblico::ESTERNI) && !$e(Pubblico::SCUOLE))) {
            $metti('convenzione', 'Convenzione per una tesi', 'richiedi_convenzione_tesi.php');
        }
        if ($this->assistenza->attiva()) {
            $metti('assistenza', 'Chiedi assistenza', 'assistenza.php');
        }

        return $out;
    }

    /**
     * Nel gruppo c'è almeno una risorsa che questa persona (o questo profilo) può prenotare?
     *
     * @param array{chiave: string, aree: list<array{id: int}>} $gruppo
     * @param array<string, mixed>|null $utente
     * @param list<string> $profili
     */
    private function puoPrenotareQualcosa(array $gruppo, ?array $utente, array $profili): bool
    {
        foreach ($gruppo['aree'] as $area) {
            foreach ($this->risorse->attiveDellArea($area['id']) as $r) {
                if (AreePrenotabili::gruppoDi((string) $r['tipo']) !== $gruppo['chiave']) {
                    continue;
                }
                if ($utente !== null) {
                    if ($this->servizioRisorse->puoPrenotare($r, $utente)) {
                        return true;
                    }
                } elseif (array_intersect($profili, Pubblico::daVecchio((string) $r['accesso'])['profili'])) {
                    return true;
                }
            }
        }

        return false;
    }
}
