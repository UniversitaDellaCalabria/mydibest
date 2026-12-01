<?php

declare(strict_types=1);

namespace App\Tutorato;

use ZipArchive;

/**
 * «Per il ticket»: in un solo .zip la lettera di incarico repertoriata e la dichiarazione individuale firmata (SCAFIS) di una o più lettere protocollate.
 * La dichiarazione ha l'IBAN: solo chi gestisce il tutorato, e ogni apertura si registra.
 */
final class PacchettoTicket
{
    public function __construct(private IncaricoRepository $incarichi, private ArchivioIncarichi $archivio, private ServizioDichiarazione $dichiarazione)
    {
    }

    /** Senza ZipArchive la pagina offre i due collegamenti separati. */
    public static function disponibile(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /**
     * I file di una lettera: la lettera (la copia con la segnatura, se c'è) e la dichiarazione, se c'è.
     *
     * @param array<string, mixed> $i
     * @return list<array{parte: string, percorso: string, nome: string}> parte: lettera | dichiarazione
     */
    public function file(array $i): array
    {
        $persona = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '_', trim((string) $i['cognome']) . '_' . trim((string) $i['nome'])), '_');
        $rep = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) ($i['repertorio'] ?? '')), '-');
        $out = [];
        $lettera = $this->archivio->segnatoCorrente($i) ?? $this->archivio->pdfCorrente($i);
        if ($lettera !== null) {
            $out[] = ['parte' => 'lettera', 'percorso' => $lettera, 'nome' => $persona . '_lettera' . ($rep !== '' ? '_rep_' . $rep : '') . '.pdf'];
        }
        $scafis = $this->archivio->scafisCorrente($i);
        if ($scafis !== null) {
            $out[] = ['parte' => 'dichiarazione', 'percorso' => $scafis, 'nome' => $persona . '_dichiarazione.pdf'];
        }

        return $out;
    }

    /**
     * @param list<int> $ids
     * @param array<string, mixed>|null $utente chi scarica (per il registro delle aperture)
     * @return array{errore: string|null, percorso: string, nome: string, lettere: int} percorso: un file temporaneo, da togliere dopo l'invio
     */
    public function zip(array $ids, bool $gestisce, ?array $utente): array
    {
        $ko = static fn (string $m): array => ['errore' => $m, 'percorso' => '', 'nome' => '', 'lettere' => 0];
        if (!$gestisce) {
            return $ko('I file per il ticket li scarica solo chi gestisce il tutorato.');
        }
        if (!self::disponibile()) {
            return $ko('Sul server manca l\'estensione zip: scarica i due file uno alla volta dalla scheda della lettera.');
        }
        $lettere = [];
        foreach (array_unique($ids) as $id) {
            $i = $this->incarichi->perId((int) $id);
            if ($i && (string) $i['stato'] === 'protocollata' && empty($i['anonimizzata']) && $this->file($i)) {
                $lettere[] = $i;
            }
        }
        if (!$lettere) {
            return $ko('Scegli almeno una lettera protocollata con i suoi file.');
        }
        $percorso = (string) tempnam(sys_get_temp_dir(), 'tkt');
        $zip = new ZipArchive();
        if ($zip->open($percorso, ZipArchive::OVERWRITE) !== true) {
            @unlink($percorso);

            return $ko('Non riesco a preparare il file .zip: riprova.');
        }
        $nomi = [];
        foreach ($lettere as $i) {
            foreach ($this->file($i) as $f) {
                // due tutor con lo stesso nome: il codice della lettera li distingue
                $nome = isset($nomi[$f['nome']]) ? $i['codice'] . '_' . $f['nome'] : $f['nome'];
                $nomi[$nome] = true;
                // il contenuto (non il percorso): così il file si legge adesso
                $zip->addFromString($nome, (string) file_get_contents($f['percorso']));
                if ($f['parte'] === 'dichiarazione') {
                    $this->dichiarazione->registraApertura((int) $i['id'], $utente, 'ticket');
                }
            }
        }
        $zip->close();
        $nome = count($lettere) === 1
            ? 'Ticket_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', trim($lettere[0]['cognome'] . '_' . $lettere[0]['nome'])) . '.zip'
            : 'Ticket_' . count($lettere) . '_lettere.zip';

        return ['errore' => null, 'percorso' => $percorso, 'nome' => $nome, 'lettere' => count($lettere)];
    }
}
