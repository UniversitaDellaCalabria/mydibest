<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Orologio;
use App\Core\OrologioDiSistema;
use App\Iscritti\PromemoriaRisorse;

/**
 * Promemoria delle prenotazioni di risorse (lo chiama il cron dei promemoria): il giorno prima di ogni prenotazione, il diario di bordo da compilare (uno al giorno, D3), le scadenze
 * dei mezzi, la lista d'attesa e, per i mezzi prenotati «dal… al…», un'email al giorno a chi non ha ancora segnato la riconsegna.
 */
final class PromemoriaPrenotazioni implements PromemoriaRisorse
{
    public function __construct(private RisorsaRepository $risorse, private NotificheRisorse $notifiche, private DiarioBordoRepository $diario, private ServizioScadenzeRisorsa $scadenze, private ?ListaAttesaRisorse $attesa = null, private ?Orologio $orologio = null)
    {
    }

    public function inviaPromemoria(): int
    {
        $inviati = 0;
        foreach ($this->risorse->idDaPromemoria() as $id) {
            $pr = $this->risorse->prenotazione($id);
            if ($pr && $this->notifiche->emailPrenotazione($pr, 'promemoria')) {
                $this->risorse->segnaPromemoria($id);
                ++$inviati;
            }
        }

        // Diario di bordo da compilare (D3): a chi ha prenotato e agli altri conducenti alla fine del viaggio (+2 ore), poi uno al giorno finché il viaggio non ha
        // una tratta, al massimo PROMEMORIA_MASSIMI; dal terzo anche a chi gestisce il mezzo
        $adesso = ($this->orologio ?? new OrologioDiSistema())->adesso()->format('Y-m-d H:i:s');
        foreach ($this->diario->daRicordare($adesso) as $pr) {
            $numero = (int) $pr['promemoria_fatti'] + 1;
            if ($this->notifiche->emailDiario($pr, $numero)) {
                ++$inviati;
            }
            if ($numero >= ServizioDiarioBordo::PROMEMORIA_COPIA_DAL) {
                $inviati += $this->notifiche->emailDiarioGestori($pr, $numero);
            }
            $this->diario->segnaPromemoria((int) $pr['id'], $adesso);
        }

        // Mezzi prenotati «dal… al…» e non riconsegnati (finiti da più di 2 ore): un'email al giorno a chi ha prenotato, finché non segna la riconsegna
        foreach ($this->risorse->daRiconsegnare(null, null, null, true) as $pr) {
            if ($this->notifiche->emailDaRiconsegnare($pr)) {
                ++$inviati;
            }
            $this->risorse->segnaAvvisoRiconsegna((int) $pr['id']);
        }

        // Scadenze delle risorse (bollo, assicurazione, tagliando…): un avviso prima della data e uno se è scaduta
        foreach ($this->scadenze->daAvvisare() as $s) {
            $inviati += $this->notifiche->emailScadenza($s);
            $this->scadenze->segnaAvviso((int) $s['id'], $s['scaduta'] === '1');
        }

        // Liste d'attesa: a chi è stato avvisato e non ha prenotato in tempo l'attesa scade e l'avviso passa al successivo
        $inviati += $this->attesa?->scala() ?? 0;

        return $inviati;
    }
}
