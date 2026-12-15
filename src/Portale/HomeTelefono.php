<?php

declare(strict_types=1);

namespace App\Portale;

use App\Core\Orologio;
use App\Uffici\Direzione;

/**
 * La Home del sito sul telefono, come quella dell'app Android: «Cosa vuoi fare?» con i pulsanti (App\Portale\AzioniRapide, gli stessi dell'app) e, per chi è
 * entrato, il prossimo passo e le prime cose da fare. La stampa index.php (widget «telefono», spento finché non lo si accende in Testata › Widget).
 * Si prepara solo per un telefono e fuori dall'app, che ha già la sua Home: da computer non si legge niente in più e la pagina resta com'era.
 */
final class HomeTelefono
{
    /** Le cose da fare elencate sotto «Il prossimo passo». */
    public const COSE_DA_FARE = 3;

    /** Chiave dell'icona (AzioniRapide) => icona del sito */
    private const ICONE = [
        'evento' => 'fa-calendar-day', 'laboratorio' => 'fa-flask', 'aula' => 'fa-door-open', 'auto' => 'fa-car', 'altro' => 'fa-calendar-check', 'scuola' => 'fa-school',
        'pubblicazione' => 'fa-bullhorn', 'sos' => 'fa-life-ring', 'modulistica' => 'fa-file-lines', 'convenzione' => 'fa-building', 'assistenza' => 'fa-comments',
    ];

    public function __construct(
        private readonly AzioniRapide $azioni,
        private readonly DaFarePersona $daFare,
        private readonly AvvisiRicevuti $avvisi,
        private readonly Direzione $direzione,
        private readonly Orologio $orologio,
    ) {
    }

    /** Un telefono col suo browser: non un computer, non un tablet Android, non l'app. */
    public static function serve(?string $userAgent): bool
    {
        return preg_match('/\bMobile\b|iPhone|iPod/', (string) $userAgent) === 1 && !str_contains((string) $userAgent, 'iPad') && !AppAndroid::eLaApp($userAgent);
    }

    /**
     * I dati del modello viste/pubblico/home_telefono.php.
     *
     * @param array<string, mixed>|null $utente la riga di utenti, null = non entrato
     * @param string $sono la scelta «Sono:» di chi non è entrato (cambia solo l'elenco dei pulsanti, non dà permessi)
     * @return array<string, mixed>
     */
    public function dati(?array $utente, string $sono = ''): array
    {
        $sono = $utente === null && AzioniRapide::sceltaValida($sono) ? $sono : '';
        $dati = [
            'entrato' => (int) ($utente !== null),
            'nome' => trim((string) ($utente['nome'] ?? '')),
            'scelte' => $utente !== null ? [] : array_map(static fn (array $s): array => [
                'nome' => $s['nome'],
                'attiva' => (int) ($s['chiave'] === $sono),
                // un altro tocco sulla scelta attiva la toglie
                'url' => 'index.php' . ($s['chiave'] === $sono ? '' : '?sono=' . $s['chiave']) . '#cosa-vuoi-fare',
            ], AzioniRapide::scelte()),
            'azioni' => array_map(static fn (array $a): array => [
                'titolo' => $a['titolo'], 'link' => $a['link'], 'accesso' => (int) $a['accesso'], 'icona' => self::ICONE[$a['icona']] ?? 'fa-arrow-right',
            ], $this->azioni->per($utente, $sono)),
            'passo' => null, 'cose' => [], 'totale' => 0, 'nonLette' => 0,
        ];
        if ($utente === null) {
            return $dati;
        }

        $oggi = $this->orologio->adesso()->format('Y-m-d');
        $this->direzione->memorizzaLetture();
        $gruppi = $this->daFare->gruppi($utente);
        $cose = array_map(static fn (array $x): array => [
            'titolo' => (string) $x['testo'], 'sottotitolo' => (string) $x['dettaglio'], 'link' => (string) $x['link'], 'gruppo' => (string) $x['_gruppo'],
            'scadenza' => (string) (DaFarePersona::scadenzaDi($x, $oggi)['testo'] ?? ''),
        ], array_slice(ProssimaCosa::inOrdine($gruppi), 0, self::COSE_DA_FARE + 1));

        return ['passo' => array_shift($cose), 'cose' => $cose, 'totale' => DaFarePersona::totale($gruppi), 'nonLette' => $this->avvisi->nonLetti((int) $utente['id'])] + $dati;
    }
}
