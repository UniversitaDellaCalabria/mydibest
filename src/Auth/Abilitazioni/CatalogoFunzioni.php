<?php

declare(strict_types=1);

namespace App\Auth\Abilitazioni;

/**
 * Cosa si può assegnare a una persona: i moduli del pannello e, dentro, le funzionalità che il codice fa già rispettare da sole.
 * Una funzionalità entra qui solo quando una spunta cambia davvero ciò che la persona può fare. Nome, icona e colore dei moduli
 * sono quelli di MODULI_PORTALE (inc/sezioni.php): qui non si ricopiano.
 *
 * Per ogni modulo: 'tipo' = perimetro del modulo intero (abilitazioni_ambito, pagina_id 0); 'anche' = altri perimetri già scritti
 * che valgono come il modulo intero; 'aree' = si può assegnare anche una sola area; 'funzioni' = chiave => nome, descrizione e
 * 'ufficio'. Senza ufficio la chiave è il perimetro stesso; con l'ufficio la spunta mette o toglie la persona da quell'ufficio.
 */
final class CatalogoFunzioni
{
    /** @var array<string, array{tipo: string, anche: list<string>, aree: bool, funzioni: array<string, array{nome: string, descrizione: string, ufficio: ?string}>}> nell'ordine di MODULI_PORTALE */
    private const MODULI = [
        'orientamento' => ['tipo' => 'modulo_orientamento', 'anche' => [], 'aree' => true, 'funzioni' => []],
        'fsl' => ['tipo' => 'fsl', 'anche' => ['modulo_fsl'], 'aree' => true, 'funzioni' => [
            'fsl_convenzioni' => ['nome' => 'Scuole e convenzioni', 'descrizione' => 'Il registro delle convenzioni di Formazione Scuola Lavoro con le scuole.', 'ufficio' => null],
            'fsl_scuole' => ['nome' => 'Anagrafe delle scuole', 'descrizione' => 'L\'elenco delle scuole del portale.', 'ufficio' => null],
        ]],
        'calendari' => ['tipo' => 'modulo_calendari', 'anche' => [], 'aree' => true, 'funzioni' => []],
        'didattica' => ['tipo' => 'modulo_didattica', 'anche' => [], 'aree' => false, 'funzioni' => [
            'did_pratiche' => ['nome' => 'Pratiche, moduli e statistiche', 'descrizione' => 'Le pratiche degli studenti, i moduli da compilare e le statistiche. Non le sedute dei consigli.', 'ufficio' => null],
            'did_sedute' => ['nome' => 'Sedute e verbali', 'descrizione' => 'Le sedute e i verbali di tutti i consigli dei corsi di studio, come ne fosse referente. Non gli altri organi.', 'ufficio' => null],
            'did_tutorato' => ['nome' => 'Tutorato', 'descrizione' => 'I bandi, gli incarichi e i documenti del tutorato.', 'ufficio' => null],
            'did_tirocini' => ['nome' => 'Tirocini', 'descrizione' => 'La pagina dei tirocini della Didattica.', 'ufficio' => null],
            'did_conv_tesi' => ['nome' => 'Convenzioni di tesi', 'descrizione' => 'Il registro delle convenzioni di tesi, senza entrare nel loro ufficio.', 'ufficio' => null],
            'did_motorie' => ['nome' => 'Tirocini Scienze motorie', 'descrizione' => 'I tirocini di Scienze motorie, senza entrare nel loro ufficio.', 'ufficio' => null],
            'assistenza' => ['nome' => 'Assistenza e Didacticus', 'descrizione' => 'Risponde alle richieste di assistenza: entra nell\'ufficio «Assistenza» e ne riceve le email.', 'ufficio' => \App\Assistenza\Costanti::UFFICIO],
        ]],
        'forms' => ['tipo' => 'modulo_forms', 'anche' => [], 'aree' => false, 'funzioni' => []],
        'amministrazione' => ['tipo' => 'modulo_amministrazione', 'anche' => [], 'aree' => false, 'funzioni' => [
            'modulo_pubblicazioni' => ['nome' => 'Richieste di pubblicazione', 'descrizione' => 'Solo le richieste di pubblicazione su sito e social, non il resto dell\'Amministrazione.', 'ufficio' => null],
            'amm_modulistica' => ['nome' => 'Modulistica', 'descrizione' => 'I documenti da scaricare, i link e le procedure del personale. Non le richieste di pubblicazione né le loro impostazioni.', 'ufficio' => null],
            'amm_sos' => ['nome' => 'SOS aule', 'descrizione' => 'Aule e cartelli, referenti, studenti part-time, form, impostazioni e registro delle segnalazioni.', 'ufficio' => null],
        ]],
        'sito' => ['tipo' => 'modulo_sito', 'anche' => [], 'aree' => false, 'funzioni' => [
            'sito_notizie' => ['nome' => 'Notizie e pagine', 'descrizione' => 'Le notizie e le pagine informative del sito, con i loro allegati.', 'ufficio' => null],
            'sito_contatti' => ['nome' => 'Contatti per gli studenti', 'descrizione' => 'La pagina «Chi contattare per cosa».', 'ufficio' => null],
            'sito_menu' => ['nome' => 'Menu, testata e home', 'descrizione' => 'Le voci del menu, nome, logo e colori della testata, il piè di pagina, la home e le slide. Non il backup.', 'ufficio' => null],
            'sito_area' => ['nome' => 'Area personale (riquadri)', 'descrizione' => 'I riquadri che ogni profilo trova nella sua area personale.', 'ufficio' => null],
        ]],
    ];

    /** @return array<string, array{tipo: string, anche: list<string>, aree: bool, funzioni: array<string, array{nome: string, descrizione: string, ufficio: ?string}>}> */
    public static function moduli(): array
    {
        return self::MODULI;
    }

    /** @return array<string, array{nome: string, descrizione: string, ufficio: ?string}> le funzionalità di tutti i moduli, per chiave */
    public static function funzioni(): array
    {
        $out = [];
        foreach (self::MODULI as $m) {
            $out += $m['funzioni'];
        }

        return $out;
    }

    /**
     * I perimetri che non appartengono a un'area (abilitazioni_ambito con pagina_id 0): moduli interi e funzionalità senza ufficio.
     *
     * @return list<string>
     */
    public static function tipiSenzaArea(): array
    {
        $out = [];
        foreach (self::MODULI as $m) {
            $out = array_merge($out, [$m['tipo']], $m['anche']);
        }
        foreach (self::funzioni() as $chiave => $f) {
            if ($f['ufficio'] === null) {
                $out[] = $chiave;
            }
        }

        return $out;
    }
}
