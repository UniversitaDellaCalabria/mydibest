<?php

declare(strict_types=1);

namespace App\ConvenzioniTesi;

use Unical\Titulus\AllegatoTitulus;
use App\Protocollo\InvioProtocollo;
use App\Protocollo\RichiestaProtocollo;
use App\Protocollo\Stampigliatura;
use InvalidArgumentException;

/**
 * «Protocolla in Titulus» per il protocollo definitivo della convenzione di tesi: il PDF firmato dal Direttore sul portale va a Titulus
 * secondo la regola «convenzione_tesi_definitivo» (o «convenzione_tesi», o la generale); il numero ricevuto è il protocollo della
 * convenzione, che si registra come stipulata con le date di validità indicate.
 */
final class ProtocollaDefinitivaTesiInTitulus
{
    public const RIF = 'convenzione_tesi_definitivo';
    public const CONTESTO = 'convenzione_tesi_definitivo';

    public function __construct(
        private ServizioConvenzioniTesi $convenzioni,
        private InvioProtocollo $invio,
        private ?OriginaleDaTitulus $originale = null,
    ) {
    }

    public function disponibile(): bool
    {
        return $this->invio->disponibile(self::CONTESTO);
    }

    /**
     * L'azienda come mittente del documento, dai dati che ha compilato.
     *
     * @param array<string, mixed> $c
     * @param array<string, string> $d
     * @return array<string, string>
     */
    public static function mittente(array $c, array $d): array
    {
        return [
            'nome' => trim((string) $c['azienda']), 'codice_fiscale' => (string) (($d['cf'] ?? '') ?: ($d['piva'] ?? '')),
            'email' => (string) (($d['pec'] ?? '') ?: $c['email']), 'telefono' => (string) ($d['telefono'] ?? ''),
            'indirizzo' => trim(implode(', ', array_filter([trim($d['indirizzo'] ?? ''), trim($d['comune'] ?? '')]))),
        ];
    }

    /**
     * @param array<string, mixed> $dati valida_dal e valida_al (vuote: si propongono dalla data del protocollo); il protocollo lo dà Titulus
     * @param string $pdf PDF con la segnatura caricato a mano (facoltativo: se vuoto vale quello firmato dal Direttore)
     * @return array{errore: string|null, numero: string}
     */
    public function protocolla(int $id, array $dati, string $pdf, ?int $utenteId = null): array
    {
        $ko = static fn (string $m, string $numero = ''): array => ['errore' => $m, 'numero' => $numero];
        $c = $this->convenzioni->perId($id);
        if (!$c) {
            return $ko('Convenzione non trovata.');
        }
        if ((string) $c['stato'] === Costanti::PROTOCOLLATA) {
            return $ko('Questa convenzione è già stata protocollata e registrata.');
        }
        if ((string) $c['stato'] !== Costanti::FIRMATA) {
            return $ko('La convenzione deve prima essere firmata dal Direttore.');
        }
        // Controlli prima di protocollare: così non si assegna un numero a una convenzione che poi non si può registrare
        $ok = static fn ($x): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $x) ? (string) $x : null;
        $dal = $ok($dati['valida_dal'] ?? null);
        $al = $ok($dati['valida_al'] ?? null);
        [$daProporre, $aProporre] = Costanti::validita($dal, $al, date('Y-m-d'));
        if ($aProporre < $daProporre) {
            return $ko('Controlla le date di validità: «valida fino al» non può precedere «valida dal».');
        }
        $f = $this->convenzioni->fileDaScaricare($id, 'direttore');
        $contenuto = $f !== null ? @file_get_contents($f['percorso']) : false;
        if ($f === null || $contenuto === false || $contenuto === '') {
            return $ko('Il PDF firmato dal Direttore non si legge: scrivi a mano il protocollo e carica il file.');
        }
        try {
            $principale = AllegatoTitulus::crea($f['nome'], $contenuto);
        } catch (InvalidArgumentException $e) {
            return $ko($e->getMessage());
        }

        $azienda = trim((string) $c['azienda']);
        $richiesta = new RichiestaProtocollo(
            applicaA: self::CONTESTO,
            oggetto: 'Convenzione per lo svolgimento di tesi firmata dal Direttore - ' . ($azienda !== '' ? $azienda : 'azienda'),
            principale: $principale,
            esterno: self::mittente($c, $this->convenzioni->dati($c)),
            rifTipo: InvioProtocollo::rifPerFile(self::RIF, $principale->contenuto),
            rifId: $id,
            utenteId: $utenteId,
            // il PDF è già firmato dal Direttore: con la regola in azione «iter» si protocolla in modo normale, con il suo repertorio e la sua classificazione
            senzaIter: true,
        );
        $n = $this->invio->numero($richiesta, self::RIF, (string) ($c['firmata_direttore_il'] ?? ''));
        if ($n['errore'] !== null) {
            return $ko($n['errore']);
        }
        // la data di protocollo è quella dell'invio riuscito: se il numero era già stato dato (e la registrazione era fallita) non è oggi
        $dataProtocollo = (string) ($n['data'] ?? date('Y-m-d'));

        // Senza un PDF caricato a mano (né ora né prima dall'ufficio), il PDF registrato è una COPIA di quello firmato con la stampigliatura di protocollo e la
        // scritta «copia per consultazione» (se il PDF lo permette): il PDF firmato non si modifica mai
        $origine = 'mano';
        if ($pdf === '' && !$this->convenzioni->haProtocollatoAMano($c)) {
            $pdf = Stampigliatura::sulPdf($contenuto, $n['numero'], $dataProtocollo, 'copia per consultazione') ?? '';
            $origine = 'copia';
        }
        $err = $this->convenzioni->completa($id, ['protocollo' => $n['numero'], 'protocollo_data' => $dataProtocollo, 'valida_dal' => $dal, 'valida_al' => $al], $pdf, hash('sha256', $contenuto), $origine);
        if ($err !== null) {
            return $ko('Protocollata in Titulus (' . $n['numero'] . ') ma non registrata nel portale: ' . $err . ' Scrivi a mano il numero ' . $n['numero'] . '.', $n['numero']);
        }

        // Registrata: il file originale si riprende da Titulus (non blocca niente; se non arriva lo riprova il cron e l'ufficio lo vede)
        $this->originale?->scarica($id);

        return ['errore' => null, 'numero' => $n['numero']];
    }

    /**
     * «Registra il numero a mano» per il protocollo definitivo: come completa(), ma con la prenotazione dell'invio in mano, così non si scrive un numero mentre
     * Titulus (o il protocollo automatico) sta protocollando lo stesso documento, né un secondo numero dopo il primo.
     *
     * @param array<string, mixed> $dati protocollo, protocollo_data, valida_dal, valida_al
     * @return array{errore: string|null}
     */
    public function completaAMano(int $id, array $dati, string $pdf = ''): array
    {
        $c = $this->convenzioni->perId($id);
        if (!$c) {
            return ['errore' => 'Convenzione non trovata.'];
        }
        // In firma in Titulus il PDF è quello firmato dal Direttore (obbligatorio); il riferimento è quello del file partito
        $inTitulus = (string) $c['stato'] === Costanti::IN_TITULUS;
        $r = $this->invio->aMano($inTitulus ? $this->convenzioni->rifIter($c) : $this->convenzioni->rifDefinitivo($c), $id, trim((string) ($dati['protocollo'] ?? '')), fn (): array => ['errore' => $inTitulus ? $this->convenzioni->completaFirmataInTitulus($id, $dati, $pdf) : $this->convenzioni->completa($id, $dati, $pdf)], self::RIF, (string) ($c['firmata_direttore_il'] ?? ''));

        return $r['errore'] !== null ? ['errore' => $r['errore']] : $r['valore'];
    }
}
