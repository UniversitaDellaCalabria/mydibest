<?php

declare(strict_types=1);

namespace App\Risorse;

/**
 * Tipi di risorsa, chi può prenotare, giorni e colori della vista a calendario. Restano costanti globali
 * (TIPI_RISORSA, ACCESSI_RISORSA, GIORNI_SETTIMANA, LEGENDA_CALENDARIO_RISORSE, definite in inc/) perché le usano anche le pagine.
 */
final class Costanti
{
    public const TIPI = [
        'aula' => ['Aula', 'fa-chalkboard'], 'laboratorio' => ['Laboratorio', 'fa-flask'],
        'sportello' => ['Sportello / appuntamento', 'fa-user-clock'], 'veicolo' => ['Auto o mezzo', 'fa-car'], 'altro' => ['Altra risorsa', 'fa-cube'],
    ];
    /** Come si prenota una risorsa: a slot di un giorno (orario), con una richiesta di lavorazione (richiesta, laboratori a campioni) o «dal… al…» su più giorni (periodo, i mezzi). */
    public const MODALITA = ['orario', 'richiesta', 'periodo'];
    public const ACCESSI = [
        'tutti' => 'Chiunque abbia fatto l\'accesso', 'studenti' => 'Studenti', 'docenti' => 'Docenti',
        'personale' => 'Docenti e personale di Ateneo',
    ];
    /** Ogni quanto si può ripetere una prenotazione (se la risorsa lo consente). «mese» = lo stesso giorno della settimana di ogni mese (es. il secondo martedì). */
    public const FREQUENZE = ['settimana' => 'ogni settimana', 'quindici' => 'ogni due settimane', 'mese' => 'ogni mese, lo stesso giorno della settimana'];
    public const GIORNI = [1 => 'Lunedì', 2 => 'Martedì', 3 => 'Mercoledì', 4 => 'Giovedì', 5 => 'Venerdì', 6 => 'Sabato', 7 => 'Domenica'];
    public const LEGENDA_CALENDARIO = [
        'libero' => ['Prenotabile', '#ffffff', '#334155'],
        'chiuso' => ['Non prenotabile', '#dc2626', '#ffffff'],
        'occupato' => ['Prenotato', '#b07d3e', '#ffffff'],
        'mia' => ['Mie prenotazioni', '#16a34a', '#ffffff'],
        'sospesa' => ['In sospeso', '#f97316', '#ffffff'],
        'passato' => ['Passato', '#cbd5e1', '#334155'],
    ];
}
