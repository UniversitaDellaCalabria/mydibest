<?php

declare(strict_types=1);

namespace App\Portale;

use App\Core\Orologio;
use App\Uffici\Direzione;

/**
 * La Home del sito sul telefono, come quella dell'app Android: «Cosa vuoi fare?» con i pulsanti (App\Portale\AzioniRapide, gli stessi dell'app) e, per chi è
 * entrato, il prossimo passo e le prime cose da fare. La stampa index.php (widget «telefono», spento finché non lo si accende in Testata › Widget).
 * Gli stessi pulsanti, da soli, stanno anche nella Home da computer (widget «percorsi», pulsanti()).
 * Si prepara solo per un telefono e fuori dall'app, che ha già la sua Home: da computer non si legge niente in più e la pagina resta com'era.
 */
final class HomeTelefono
{
    /** Le cose da fare elencate sotto «Il prossimo passo». */
    public const COSE_DA_FARE = 3;

    public function __construct(
        private readonly AzioniRapide $azioni,
        private readonly DaFarePersona $daFare,
        private readonly Direzione $direzione,
        private readonly Orologio $orologio,
        private readonly ContatoreDaFare $contatore,
    ) {
    }

    /** Un telefono col suo browser: non un computer, non un tablet Android, non l'app. */
    public static function serve(?string $userAgent): bool
    {
        return preg_match('/\bMobile\b|iPhone|iPod/', (string) $userAgent) === 1 && !str_contains((string) $userAgent, 'iPad') && !AppAndroid::eLaApp($userAgent);
    }

    /**
     * «Sono:» e i pulsanti, i dati del modello viste/pubblico/cosa_vuoi_fare.php.
     *
     * @param array<string, mixed>|null $utente la riga di utenti, null = non entrato
     * @param string $sono la scelta «Sono:» di chi non è entrato (cambia solo l'elenco dei pulsanti, non dà permessi)
     * @return array{scelte: list<array<string, mixed>>, azioni: list<array<string, mixed>>}
     */
    public function pulsanti(?array $utente, string $sono = ''): array
    {
        $sono = $utente === null && AzioniRapide::sceltaValida($sono) ? $sono : '';

        return [
            'scelte' => $utente !== null ? [] : array_map(static fn (array $s): array => [
                'nome' => $s['nome'],
                'attiva' => (int) ($s['chiave'] === $sono),
                // un altro tocco sulla scelta attiva la toglie
                'url' => 'index.php' . ($s['chiave'] === $sono ? '' : '?sono=' . $s['chiave']) . '#cosa-vuoi-fare',
            ], AzioniRapide::scelte()),
            'azioni' => array_map(static fn (array $a): array => [
                'chiave' => $a['chiave'], 'titolo' => $a['titolo'], 'link' => $a['link'], 'accesso' => (int) $a['accesso'], 'icona' => PulsantiTelefono::ICONE[$a['icona']][1] ?? 'fa-arrow-right',
            ], $this->azioni->per($utente, $sono)),
        ];
    }

    /**
     * I dati del modello viste/pubblico/home_telefono.php.
     *
     * @param array<string, mixed>|null $utente la riga di utenti, null = non entrato
     * @param string $sono vedi pulsanti()
     * @return array<string, mixed>
     */
    public function dati(?array $utente, string $sono = ''): array
    {
        $dati = ['entrato' => (int) ($utente !== null), 'nome' => trim((string) ($utente['nome'] ?? '')), 'passo' => null, 'cose' => [], 'totale' => 0] + $this->pulsanti($utente, $sono);
        if ($utente === null) {
            return $dati;
        }

        $adesso = $this->orologio->adesso();
        $oggi = $adesso->format('Y-m-d');
        $this->direzione->memorizzaLetture();
        $gruppi = $this->daFare->gruppi($utente);
        $totale = DaFarePersona::totale($gruppi);
        $this->contatore->ricorda((int) $utente['id'], $totale, $adesso->getTimestamp()); // la barra in basso mostra lo stesso numero
        $cose = array_map(static fn (array $x): array => [
            'titolo' => (string) $x['testo'], 'sottotitolo' => (string) $x['dettaglio'], 'link' => (string) $x['link'], 'gruppo' => (string) $x['_gruppo'],
            'scadenza' => (string) (DaFarePersona::scadenzaDi($x, $oggi)['testo'] ?? ''),
        ], array_slice(ProssimaCosa::inOrdine($gruppi), 0, self::COSE_DA_FARE + 1));

        return ['passo' => array_shift($cose), 'cose' => $cose, 'totale' => $totale] + $dati;
    }
}
