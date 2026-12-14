<?php

declare(strict_types=1);

namespace App\Portale;

/**
 * L'unico posto dove si dice di che categoria è ogni email che diventa anche notifica sul telefono: le categorie (etichetta, se la persona le può
 * spegnere, frase della notifica SENZA dati personali), la categoria di ogni modello, i modelli che restano solo email e quelli che mandano già la
 * loro notifica. Un modello nuovo senza categoria fa fallire CategorieAvvisiTest.
 */
final class CategorieAvvisi
{
    public const SOS = 'sos';
    public const ASSISTENZA = 'assistenza';
    public const EVENTI = 'eventi';
    public const PRENOTAZIONI = 'prenotazioni';
    public const PRATICHE = 'pratiche';
    public const PUBBLICAZIONI = 'pubblicazioni';
    public const DA_FARE = 'da_fare';
    public const SISTEMA = 'sistema';
    /** «Manda una prova»: non è tra le CATEGORIE, quindi non si spegne e non compare nel profilo. */
    public const PROVA = 'prova';

    public const CATEGORIE = [
        self::SOS => ['etichetta' => 'SOS aule', 'spegnibile' => false, 'frase' => 'Novità su una richiesta di aiuto in aula: tocca per aprire.'],
        self::ASSISTENZA => ['etichetta' => 'Assistenza', 'spegnibile' => false, 'frase' => 'Novità nell\'assistenza: tocca per aprire.'],
        self::EVENTI => ['etichetta' => 'Eventi', 'spegnibile' => true, 'frase' => 'Novità su un tuo evento: tocca per aprire.'],
        self::PRENOTAZIONI => ['etichetta' => 'Prenotazioni e diario di bordo', 'spegnibile' => true, 'frase' => 'Novità su una prenotazione: tocca per aprire.'],
        self::PRATICHE => ['etichetta' => 'Pratiche, convenzioni e firme', 'spegnibile' => true, 'frase' => 'Novità su una pratica o una firma: tocca per aprire.'],
        self::PUBBLICAZIONI => ['etichetta' => 'Pubblicazioni', 'spegnibile' => true, 'frase' => 'Novità su una richiesta di pubblicazione: tocca per aprire.'],
        self::DA_FARE => ['etichetta' => 'Da fare per te', 'spegnibile' => true, 'frase' => 'Hai un riepilogo delle cose da fare: tocca per aprire.'],
        self::SISTEMA => ['etichetta' => 'Sistema', 'spegnibile' => true, 'frase' => 'Avviso di sistema del portale: tocca per aprire.'],
    ];

    /** Chiave del modello, oppure prefisso (finisce con «_») => categoria. La chiave intera vince sul prefisso. */
    private const MODELLI = [
        'sos_' => self::SOS,
        'assistenza_' => self::ASSISTENZA,
        'evento_' => self::EVENTI,
        'avvisi_nuovi_eventi' => self::EVENTI,
        'risorsa_' => self::PRENOTAZIONI,
        'fsl_' => self::PRATICHE,
        'tesi_' => self::PRATICHE,
        'protocollo_' => self::PRATICHE,
        'pratica_' => self::PRATICHE,
        'verbale_' => self::PRATICHE,
        'tutorato_' => self::PRATICHE,
        'forms_' => self::PRATICHE,
        'pubblicazioni_' => self::PUBBLICAZIONI,
        'riepilogo_' => self::DA_FARE,
        'sistema_' => self::SISTEMA,
    ];

    /** Restano solo email: cambi di email, codici, password, conferma dell'iscrizione agli avvisi (chiave intera o prefisso). */
    private const ESCLUSI = ['profilo_', 'avvisi_conferma_iscrizione'];

    /** Chi le manda avvisa già da sé sul telefono (NotificheSos, NotificheAssistenza): il punto unico le salta. */
    private const DA_SE = ['sos_', 'assistenza_'];

    /** Le eccezioni a DA_SE: la chiusura di un SOS a chi l'ha inviato è solo un'email, quindi la notifica la fa il punto unico. */
    private const SENZA_PUSH_PROPRIA = ['sos_chiusa'];

    /**
     * I modelli il cui oggetto contiene il nome di una persona (studente, tutor, chi scrive) o può contenerlo (verbali, avvisi di sistema): sullo
     * schermo bloccato la notifica non mostra l'oggetto ma la categoria. CategorieAvvisiTest controlla gli oggetti del catalogo.
     */
    private const CON_NOMI = [
        'pratica_', 'tutorato_', 'verbale_', 'sistema_', 'risorsa_diario_gestori', 'risorsa_msg_prenotante', 'evento_messaggio_segreteria',
        'pubblicazioni_decisa_altro', 'assistenza_operatori_messaggio', 'sos_presa',
    ];

    /**
     * Le categorie che una persona può accendere e spegnere dal profilo (sito e app); «Sistema» si propone solo agli amministratori.
     *
     * @return array<string, string> chiave => etichetta
     */
    public static function daScegliere(bool $amministratore): array
    {
        $out = [];
        foreach (self::CATEGORIE as $chiave => $c) {
            if ($c['spegnibile'] && ($chiave !== self::SISTEMA || $amministratore)) {
                $out[$chiave] = $c['etichetta'];
            }
        }

        return $out;
    }

    /** Il titolo della notifica di un'email: l'oggetto, oppure «MyDiBEST · <categoria>» se l'oggetto ha dei nomi. */
    public static function titolo(string $chiave, string $categoria, string $oggetto): string
    {
        return self::tra($chiave, self::CON_NOMI) ? 'MyDiBEST · ' . (self::CATEGORIE[$categoria]['etichetta'] ?? 'Avviso') : $oggetto;
    }

    public static function esclusa(string $chiave): bool
    {
        // «codice» e «password» nel nome: un modello nuovo di questo tipo non deve mai finire sullo schermo del telefono, anche se il prefisso ha una categoria
        return self::tra($chiave, self::ESCLUSI) || str_contains($chiave, 'codice') || str_contains($chiave, 'password');
    }

    public static function gestitaDaSe(string $chiave): bool
    {
        return self::tra($chiave, self::DA_SE) && !in_array($chiave, self::SENZA_PUSH_PROPRIA, true);
    }

    /** La categoria del modello; null se è escluso o se non ne ha. */
    public static function di(string $chiave): ?string
    {
        if (self::esclusa($chiave)) {
            return null;
        }
        if (isset(self::MODELLI[$chiave])) {
            return self::MODELLI[$chiave];
        }
        foreach (self::MODELLI as $prefisso => $categoria) {
            if (str_ends_with($prefisso, '_') && str_starts_with($chiave, $prefisso)) {
                return $categoria;
            }
        }

        return null;
    }

    /** Una categoria che non è in elenco non si può spegnere: l'avviso parte. */
    public static function siPuoSpegnere(string $categoria): bool
    {
        return self::CATEGORIE[$categoria]['spegnibile'] ?? false;
    }

    /** @param list<string> $elenco chiavi intere, o prefissi che finiscono con «_» */
    private static function tra(string $chiave, array $elenco): bool
    {
        foreach ($elenco as $voce) {
            if ($chiave === $voce || (str_ends_with($voce, '_') && str_starts_with($chiave, $voce))) {
                return true;
            }
        }

        return false;
    }
}
