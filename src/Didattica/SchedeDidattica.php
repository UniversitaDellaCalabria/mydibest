<?php

declare(strict_types=1);

namespace App\Didattica;

/**
 * Cosa può fare in didattica.php chi ha solo alcune schede. L'elenco delle schede consentite (App\Auth\Permessi::schedeDidattica) è l'unica
 * fonte: decide la scheda aperta, le azioni inviate e le esportazioni. Qui non si leggono né richieste né permessi.
 */
final class SchedeDidattica
{
    /** Le azioni che può inviare chi non ha le pratiche (referenti e «Sedute e verbali»): ognuna controlla anche il consiglio. */
    public const AZIONI_SEDUTE = ['salva_seduta', 'elimina_seduta', 'assegna_seduta', 'salva_presenze', 'salva_punti', 'importa_verbali', 'salva_verbale_importato',
        'elimina_verbale_importato', 'salva_decisioni', 'applica_esiti', 'aggiungi_persona_consiglio', 'togli_persona_consiglio', 'salva_qualifiche', 'importa_componenti',
        'invia_convocazione', 'invia_verbale_firma', 'carica_verbale_firmato', 'sollecita_verbale'];

    /** @param list<string> $consentite mai vuoto: chi non ha schede non apre la pagina */
    public function __construct(private readonly array $consentite)
    {
    }

    public function ha(string $scheda): bool
    {
        return in_array($scheda, $this->consentite, true);
    }

    /** La scheda da mostrare: quella chiesta se è consentita, altrimenti la prima. */
    public function scheda(string $chiesta): string
    {
        return $this->ha($chiesta) ? $chiesta : $this->consentite[0];
    }

    /** @return list<string> le schede di cui si caricano le azioni inviate */
    public function conAzioni(): array
    {
        return $this->consentite;
    }

    /**
     * Chi non ha le pratiche manda solo le azioni delle sedute; il resto si rifiuta.
     *
     * @param list<int|string> $campi i nomi dei campi inviati
     */
    public function invioAmmesso(array $campi): bool
    {
        return $this->ha('pratiche') || (bool) array_intersect($campi, self::AZIONI_SEDUTE);
    }

    /**
     * Excel, Word, PDF, CSV e allegati. Una scheda chiesta e non consentita non esporta niente (neppure un'altra cosa al suo posto);
     * dalla scheda «sedute» serve una seduta che la persona vede, dalle altre servono le pratiche.
     *
     * @param string $chiesta       il ?tab= della richiesta ('' se manca)
     * @param bool   $sedutaVisibile la persona vede la seduta chiesta (chi ha tutta la Didattica: sempre)
     */
    public function esportazioneAmmessa(string $chiesta, bool $sedutaVisibile): bool
    {
        if ($chiesta !== '' && !$this->ha($chiesta)) {
            return false;
        }

        return $this->scheda($chiesta) === 'sedute' ? $sedutaVisibile : $this->ha('pratiche');
    }
}
