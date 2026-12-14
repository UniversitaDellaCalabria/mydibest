<?php

declare(strict_types=1);

namespace App\Iscrizioni;

use App\Core\Orologio;
use App\Fsl\DocumentiClasse;
use App\Fsl\RegoleClasse;

/**
 * L'attestato scaricabile adesso per una prenotazione (una riga di AreaPersonaleRepository::dellUtente): lo usano «I miei eventi» (miei_eventi.php) e
 * l'app (api/app/v1/eventi). Eventi: dopo il check-in. Progetti: a progetto concluso. Prenotazioni di classe: quelli degli studenti, dopo l'invio.
 */
final class AttestatoPrenotazione
{
    public const CONFERMATE = ['confermata', 'confermato', 'confirmed'];

    public function __construct(private readonly DocumentiClasse $documenti, private readonly RegoleClasse $classe, private readonly Orologio $orologio)
    {
    }

    /**
     * @param array<string, mixed> $pr
     * @return array{di_classe: bool, link: string}|null null se non c'è niente da scaricare
     */
    public function disponibile(array $pr): ?array
    {
        $confermata = in_array($pr['stato'] ?? 'confermata', self::CONFERMATE, true);
        $codice = urlencode((string) $pr['codice_prenotazione']);
        $persona = ['di_classe' => false, 'link' => 'stampa_attestato.php?code=' . $codice];
        $gruppo = (int) ($pr['attestati'] ?? 0) === 1 && !empty($pr['attestato_inviato']) ? ['di_classe' => true, 'link' => 'attestati_gruppo.php?code=' . $codice] : null;

        // Attività FSL con la consegna dei documenti aperta: contano solo gli attestati degli studenti già inviati
        if ($this->documenti->consegnaAperta($pr)) {
            return $gruppo;
        }
        $diClasse = $this->classe->attestatiDiClasse($pr);
        if (($pr['evento_tipo'] ?? '') !== 'progetto' && !$diClasse) {
            // un evento che non rilascia attestati (interruttore spento) non ne ha
            return (int) $pr['presente'] === 1 && $confermata && (int) ($pr['rilascia_attestato'] ?? 1) === 1 ? $persona : null;
        }
        if ((int) ($pr['attestati'] ?? 0) !== 1 || !$confermata) {
            return null;
        }
        if ($diClasse) {
            return $gruppo;
        }
        $concluso = empty($pr['progetto_fine']) || $pr['progetto_fine'] < $this->orologio->adesso()->format('Y-m-d');

        return (int) $pr['presente'] === 1 && $concluso ? $persona : null;
    }
}
