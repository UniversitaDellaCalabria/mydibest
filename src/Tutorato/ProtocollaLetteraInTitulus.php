<?php

declare(strict_types=1);

namespace App\Tutorato;

use Unical\Titulus\AllegatoTitulus;
use App\Protocollo\FileProtocollato;
use App\Protocollo\InvioProtocollo;
use App\Protocollo\RichiestaProtocollo;
use InvalidArgumentException;

/**
 * «Protocolla in Titulus» per la lettera di incarico di tutorato firmata da tutti: il PDF con le firme (con la dichiarazione individuale
 * firmata, SCAFIS, quando c'è) va a Titulus secondo la regola «tutorato_lettera» (o «tutorato», o la generale); il numero ricevuto è il
 * protocollo della lettera, come se l'operatore l'avesse scritto a mano (stessa copia allo studente, stesso passo nell'iter).
 */
final class ProtocollaLetteraInTitulus
{
    public const RIF = 'tutorato_lettera';
    public const CONTESTO = 'tutorato_lettera';

    public function __construct(
        private IncaricoRepository $incarichi,
        private ArchivioIncarichi $archivio,
        private ServizioIncarichi $lettere,
        private InvioProtocollo $invio,
        private ?FileProtocollato $file = null,
    ) {
    }

    public function disponibile(): bool
    {
        return $this->invio->disponibile(self::CONTESTO);
    }

    /**
     * @return array{errore: string|null, numero: string}
     */
    public function protocolla(int $id, bool $inviaCopia, string $autore, ?int $utenteId = null): array
    {
        $i = $this->incarichi->perId($id);
        if (!$i || (string) $i['stato'] !== 'firmata') {
            return ['errore' => 'La lettera non è in attesa del protocollo (serve che sia firmata da tutti e non ancora protocollata).', 'numero' => ''];
        }
        // la lettera ha già la firma del Direttore: con la regola in azione «iter» si protocolla in modo normale, l'iter non riparte
        $richiesta = $this->richiesta($i, $utenteId, true);
        if (is_string($richiesta)) {
            return ['errore' => $richiesta, 'numero' => ''];
        }
        $n = $this->invio->numero($richiesta);
        if ($n['errore'] !== null) {
            return ['errore' => $n['errore'], 'numero' => ''];
        }
        // il file protocollato si riprende da Titulus con il cron (la pagina di chi legge non chiama mai Titulus)
        $this->file?->programma(self::RIF, $id, $n['numero'], 'copia');
        // la data è quella dell'invio riuscito (se il numero era già stato dato, il giorno in cui Titulus l'ha dato), non quella di oggi
        $err = $this->lettere->protocolla($id, $n['numero'], $n['data'] ?? date('Y-m-d'), $inviaCopia, $autore);
        if ($err !== null) {
            return ['errore' => 'Protocollata in Titulus (' . $n['numero'] . ') ma non registrata nel portale: ' . $err . ' Scrivi a mano il numero ' . $n['numero'] . '.', 'numero' => $n['numero']];
        }

        return ['errore' => null, 'numero' => $n['numero']];
    }

    /** Com'è l'invio a Titulus di quella lettera (libero, in_invio, incerto, in_approvazione, protocollato); senza Titulus è sempre «libero». */
    public function stato(int $id): array
    {
        try {
            return $this->invio->stato(self::RIF, $id);
        } catch (\Throwable) {
            return ['stato' => 'libero', 'numero' => '', 'il' => ''];
        }
    }

    /**
     * Il numero scritto a mano dall'operatore: passa dalla prenotazione dell'invio (InvioProtocollo::aMano) e chiude un esito incerto (o «in approvazione»)
     * solo se la registrazione riesce.
     *
     * @param string $pdf il PDF firmato dal Direttore in Titulus: serve solo per una lettera «in firma in Titulus» (nel portale c'è ancora quella del docente)
     * @return string|null l'errore, null se registrato
     */
    public function protocolloAMano(int $id, string $numero, ?string $data, bool $inviaCopia, string $autore, string $pdf = ''): ?string
    {
        $inTitulus = (string) ($this->incarichi->perId($id)['stato'] ?? '') === 'in_titulus';
        if ($inTitulus && !str_starts_with($pdf, '%PDF-')) {
            return 'La lettera è in firma in Titulus: carica anche il PDF firmato dal Direttore.';
        }
        $registra = fn (): array => ['errore' => $inTitulus
            ? $this->lettere->concludiInTitulus($id, $pdf, trim($numero), $data, '', $inviaCopia, $autore)
            : $this->lettere->protocolla($id, $numero, $data, $inviaCopia, $autore)];
        $r = $this->invio->aMano(self::RIF, $id, trim($numero), $registra);

        $errore = $r['errore'] ?? $r['valore']['errore'];
        if ($errore === null) {
            $this->programmaFile($id, trim($numero));
        }

        return $errore;
    }

    /** Il file protocollato si riprende da Titulus con il cron. */
    public function programmaFile(int $id, string $numero): void
    {
        $this->file?->programma(self::RIF, $id, $numero, 'copia');
    }

    /**
     * Quello che va a Titulus per la lettera: serve sia all'iter (dopo la firma del docente) sia al protocollo dopo le firme ($senzaIter).
     *
     * @param array<string, mixed> $i lettera con i dati del bando
     */
    public function richiesta(array $i, ?int $utenteId, bool $senzaIter): RichiestaProtocollo|string
    {
        $pdf = $this->archivio->pdfCorrente($i);
        $principale = $pdf !== null ? $this->allegato($pdf, DatiLettera::nomeFile($i, 'firmata')) : null;
        if ($principale === null) {
            return 'Il PDF della lettera firmata non si legge: controlla il file o scrivi il protocollo a mano.';
        }
        $allegati = [];
        // La dichiarazione individuale firmata (SCAFIS, con l'IBAN) va con la lettera sempre; se manca e si può, si crea adesso
        $scafis = $this->lettere->dichiarazioneFirmata($i, $utenteId);
        if ($scafis !== null && ($a = $this->allegato($scafis, 'SCAFIS_' . DatiLettera::nomeFile($i))) !== null) {
            $allegati[] = $a;
        }
        $indirizzo = trim(implode(', ', array_filter([trim((string) $i['indirizzo'] . ((string) $i['civico'] !== '' ? ' ' . $i['civico'] : '')), trim((string) $i['comune_residenza'])])));

        return new RichiestaProtocollo(
            applicaA: self::CONTESTO,
            oggetto: 'Lettera di incarico di tutorato - ' . trim($i['nome'] . ' ' . $i['cognome']) . ' - ' . (string) ($i['bando_titolo'] ?? '') . ' (' . $i['codice'] . ')',
            principale: $principale,
            allegati: $allegati,
            esterno: ['nome' => (string) $i['nome'], 'cognome' => (string) $i['cognome'], 'codice_fiscale' => (string) $i['codice_fiscale'], 'email' => (string) $i['email'], 'telefono' => (string) ($i['telefono'] ?? ''), 'indirizzo' => $indirizzo],
            rifTipo: self::RIF,
            rifId: (int) $i['id'],
            utenteId: $utenteId,
            senzaIter: $senzaIter,
        );
    }

    private function allegato(string $percorso, string $nome): ?AllegatoTitulus
    {
        $c = @file_get_contents($percorso);
        if ($c === false || $c === '') {
            return null;
        }
        try {
            return AllegatoTitulus::crea($nome, $c);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
