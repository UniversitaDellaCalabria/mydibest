<?php

declare(strict_types=1);

namespace App\Tutorato\Vista;

use App\Tutorato\Costanti;

/** Etichette dello stato della lettera di incarico per le pagine. */
final class StatiIncarico
{
    public static function badge(string $stato): string
    {
        [$n, $col, $ico] = Costanti::STATI_INCARICO[$stato] ?? [$stato, '#64748b', 'fa-circle'];

        if (function_exists('ui_stato_colore')) {
            return ui_stato_colore($stato === 'annullata' ? '#64748b' : $col, $n, $ico);
        }

        return '<span class="badge" style="background:' . $col . ';"><i class="fa ' . $ico . ' me-1" aria-hidden="true"></i>' . htmlspecialchars($n) . '</span>';
    }

    /**
     * La chiave dell'etichetta di una lettera: lo stato, tranne «firmata dal docente» senza il link del Direttore (aspetta di andare al protocollo con l'iter).
     *
     * @param array<string, mixed> $i
     */
    public static function chiave(array $i): string
    {
        $stato = (string) ($i['stato'] ?? '');

        return $stato === 'firmata_docente' && array_key_exists('token_direttore', $i) && (string) $i['token_direttore'] === '' ? 'da_inviare' : $stato;
    }

    /**
     * Passi della lettera per le pagine: [nome, fatto?, attuale?]. Con l'iter «approva e firma» il Direttore firma in Titulus e la lettera esce già repertoriata.
     * Con più docenti ($i['docenti'], come da IncaricoRepository::perId) il passo è la «Firma dei docenti».
     *
     * @param array<string, mixed> $i
     * @return list<array{0: string, 1: bool, 2: bool}>
     */
    public static function passi(array $i): array
    {
        $chiave = self::chiave($i);
        $iter = $chiave === 'da_inviare' || $chiave === 'in_titulus' || (!empty($i['iter_il']) && (string) ($i['iter_riserva'] ?? '') === '');
        $docente = count((array) ($i['docenti'] ?? [])) > 1 ? 'Firma dei docenti (PAdES)' : 'Firma del docente (PAdES)';
        if ($iter) {
            $ordine = ['bozza', 'inviata', 'confermata', 'in_titulus', 'protocollata'];
            $nomi = ['Preparata', 'Conferma dello studente (SPID/CIE)', $docente,$chiave === 'da_inviare' ? 'Da inviare al protocollo' : 'In firma in Titulus', 'Firmata e repertoriata'];
            $pos = array_search(['da_inviare' => 'in_titulus', 'firmata' => 'protocollata'][$chiave] ?? $chiave, $ordine, true);
        } else {
            $ordine = ['bozza', 'inviata', 'confermata', 'firmata_docente', 'firmata', 'protocollata'];
            $nomi = ['Preparata', 'Conferma dello studente (SPID/CIE)', $docente, 'Firma del direttore (PAdES)', 'Protocollo', 'Protocollata'];
            $pos = array_search($chiave, $ordine, true);
        }
        $out = [];
        foreach ($nomi as $k => $n) {
            $out[] = [$n, $pos !== false && $k < $pos, $pos !== false && $k === $pos];
        }

        return $out;
    }
}
