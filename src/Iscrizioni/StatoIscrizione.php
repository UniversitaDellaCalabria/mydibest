<?php

declare(strict_types=1);

namespace App\Iscrizioni;

/** Come si dice lo stato di un'iscrizione a un evento: le stesse parole in «I miei eventi» e nell'app. */
final class StatoIscrizione
{
    /** Stati di chi non è (più) iscritto. */
    public const CHIUSI = ['annullata', 'rifiutata', 'scaduta'];

    /**
     * @param array<string, mixed> $pr
     * @return array{tono: string, testo: string, icona: string} il tono è quello di ui_stato()
     */
    public static function di(array $pr): array
    {
        [$tono, $testo, $icona] = match ((string) ($pr['stato'] ?? '')) {
            'in_attesa' => ['attesa', 'Lista d\'Attesa', 'fa-clock'],
            'richiesta_conferma' => ['azione', 'Posto disponibile', 'fa-bell'],
            'da_approvare' => ($pr['convenzione'] ?? '') === 'no' ? ['attesa', 'In attesa della convenzione', 'fa-file-signature'] : ['attesa', 'In Valutazione', 'fa-hourglass-half'],
            'rifiutata' => ['neutro', 'Rifiutata', 'fa-times'],
            'annullata' => ['neutro', 'Annullata', 'fa-ban'],
            default => ['ok', 'Confermata', 'fa-check-circle'],
        };

        return ['tono' => $tono, 'testo' => $testo, 'icona' => $icona];
    }
}
