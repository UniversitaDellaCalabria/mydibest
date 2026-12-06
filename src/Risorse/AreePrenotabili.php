<?php

declare(strict_types=1);

namespace App\Risorse;

/**
 * Le aree di tipo «calendario» (aule, laboratori, sportelli, mezzi) divise per TIPO DI RISORSA, per la pagina «Prenotazioni» (prenotazioni.php, R11).
 *
 * Quattro gruppi, nell'ordine in cui si mostrano: Laboratori, Aule, Parco auto, Altro (sportelli e altre risorse). Un'area che ha risorse di più tipi compare in ogni gruppo,
 * ogni volta con il numero delle SOLE risorse di quel tipo. Un gruppo senza aree non c'è. Contano le risorse attive.
 * Un'area nascosta (`visibile` = 0) la vede solo chi la gestisce (PermessiRisorsa::gestisceLArea: amministratore o gestore dell'area), con l'etichetta «Nascosta»: così prova le
 * risorse prima di pubblicarle. Chi non è collegato vede le aree visibili e basta.
 */
final class AreePrenotabili
{
    /** chiave del gruppo => [titolo, icona, colore, tipi di risorsa che ci stanno] */
    public const GRUPPI = [
        'laboratori' => ['Laboratori', 'fa-flask', '#7c3aed', ['laboratorio']],
        'aule' => ['Aule', 'fa-chalkboard', '#0056B3', ['aula']],
        'auto' => ['Parco auto', 'fa-car', '#0f766e', ['veicolo']],
        'altro' => ['Altro', 'fa-cube', '#64748b', ['sportello', 'altro']],
    ];

    public function __construct(private readonly RisorsaRepository $risorse, private readonly PermessiRisorsa $permessi)
    {
    }

    /**
     * @param array<string, mixed>|null $utente la persona che guarda (null = non collegato)
     * @return list<array{chiave: string, titolo: string, icona: string, colore: string, aree: list<array{id: int, titolo: string, sottotitolo: string, slug: string, n: int, nascosta: bool}>}>
     */
    public function perTipo(?array $utente): array
    {
        $gestisce = [];   // id area => la persona la gestisce? (una domanda sola per area)
        $perGruppo = array_fill_keys(array_keys(self::GRUPPI), []);
        foreach ($this->risorse->areeCalendarioPerTipo() as $a) {
            $nascosta = $a['visibile'] !== 1;
            if ($nascosta && !($gestisce[$a['id']] ??= $this->permessi->gestisceLArea($utente, ['pagina_id' => $a['id']]))) {
                continue;
            }
            $chiave = self::gruppoDi($a['tipo']);
            $presente = $perGruppo[$chiave][$a['id']] ?? null;
            $perGruppo[$chiave][$a['id']] = ['id' => $a['id'], 'titolo' => $a['titolo'], 'sottotitolo' => $a['sottotitolo'], 'slug' => $a['slug'],
                'n' => ($presente['n'] ?? 0) + $a['n'], 'nascosta' => $nascosta];
        }
        $out = [];
        foreach (self::GRUPPI as $chiave => [$titolo, $icona, $colore]) {
            if ($perGruppo[$chiave] !== []) {
                $out[] = ['chiave' => $chiave, 'titolo' => $titolo, 'icona' => $icona, 'colore' => $colore, 'aree' => array_values($perGruppo[$chiave])];
            }
        }

        return $out;
    }

    /** Il gruppo di un tipo di risorsa; un tipo che non conosciamo va in «Altro». */
    public static function gruppoDi(string $tipo): string
    {
        foreach (self::GRUPPI as $chiave => $gruppo) {
            if (in_array($tipo, $gruppo[3], true)) {
                return $chiave;
            }
        }

        return 'altro';
    }
}
