<?php

declare(strict_types=1);

namespace App\Portale\MieiDati;

use App\Infrastructure\Pdf\Documento;

/** Il riepilogo in PDF di «I miei dati»: le stesse sezioni di RaccoltaMieiDati, una sotto l'altra. */
final class PdfMieiDati
{
    /** @param array<string, array<string, mixed>> $sezioni il risultato di RaccoltaMieiDati::di() */
    public function genera(array $sezioni, string $persona, string $quando): string
    {
        $pdf = new Documento(['piede' => 'I miei dati – ' . $persona, 'info' => ['Title' => 'I miei dati', 'Author' => 'MyDiBEST']]);
        $pdf->paragrafo('I miei dati', ['sz' => 16, 'b' => true, 'al' => 'sinistra']);
        $pdf->paragrafo(self::pulito("$persona · generato il $quando"), ['al' => 'sinistra', 'dopo' => 12]);

        foreach ($sezioni as $s) {
            $pdf->fascia(self::pulito($s['titolo'] . ' (' . count($s['elementi']) . ')'), ['prima' => 8]);
            $pdf->paragrafo(self::pulito('Conservazione: ' . $s['conservazione']), ['sz' => 9, 'i' => true, 'al' => 'sinistra']);
            if ($s['elementi'] === []) {
                $pdf->paragrafo('Nessun dato.', ['sz' => 10, 'al' => 'sinistra']);
            }
            foreach ($s['elementi'] as $elemento) {
                foreach ($elemento as $etichetta => $valore) {
                    $testo = RaccoltaMieiDati::inParole($valore);
                    $pdf->paragrafo('**' . self::pulito((string) $etichetta) . ':** ' . (is_array($valore) ? "\n" : '') . self::pulito($testo), ['sz' => 9.5, 'al' => 'sinistra', 'dopo' => 1]);
                }
                $pdf->spazio(8);
            }
        }

        return $pdf->pdf();
    }

    /** I due asterischi nel testo di una persona non devono accendere il grassetto. */
    private static function pulito(string $testo): string
    {
        return str_replace(['**', "\r"], ['*', ''], $testo);
    }
}
