<?php

declare(strict_types=1);

namespace App\Firme;

use App\Tutorato\ArchivioIncarichi;
use App\Tutorato\IncaricoRepository;
use App\Tutorato\ProtocolloAutomaticoLettera;
use App\Tutorato\ServizioIncarichi;
use App\Tutorato\ServizioRegistroTutorato;

/** Lettere di incarico del tutorato (firma dei docenti uno dopo l'altro, poi del Direttore) e dichiarazioni di fine attività (firma del docente). */
final class FirmeTutorato implements FonteFirme
{
    public function __construct(private IncaricoRepository $incarichi, private ServizioIncarichi $lettere, private ArchivioIncarichi $archivio, private ServizioRegistroTutorato $registro, private ProtocolloAutomaticoLettera $protocollo)
    {
    }

    public function tipo(): string
    {
        return 'tutorato';
    }

    public function etichetta(): string
    {
        return 'Lettere di tutorato';
    }

    public function documenti(array $utente): array
    {
        $out = [];
        foreach ($this->incarichi->inFirma() as $i) {
            $tutor = trim((string) $i['cognome'] . ' ' . (string) $i['nome']);
            // La lettera compare solo al docente di turno, con il suo link: gli altri docenti la vedono quando tocca a loro. La chiave per U-Sign resta «tutorato:id»
            // della lettera: in ogni momento ce n'è una sola per la firma dei docenti, e il certificato di chi firma si controlla contro il docente di turno.
            $turno = (string) $i['stato'] === 'confermata' ? ServizioIncarichi::docenteDiTurno($i) : null;
            if ($turno !== null && (string) $turno['token_firma'] !== '' && $this->lettere->firmatario($i, 'docente', $utente, $turno)) {
                $docenti = ServizioIncarichi::docentiDellaLettera($i);
                $dettaglio = count($docenti) > 1 ? 'firma del docente ' . (int) $turno['ordine'] . ' di ' . count($docenti) : 'firma del docente responsabile';
                $out[] = $this->documento($i, 'lettera', 'Lettera di incarico · tutor ' . $tutor, $dettaglio, (string) $turno['token_firma'], $this->archivio->pdfCorrente($i));
            } elseif ((string) $i['stato'] === 'firmata_docente' && (string) $i['token_direttore'] !== '' && $this->lettere->firmatario($i, 'direttore', $utente)) {
                $out[] = $this->documento($i, 'direttore', 'Lettera di incarico · tutor ' . $tutor, 'firmata dal docente, aspetta il Direttore', (string) $i['token_direttore'], $this->archivio->pdfCorrente($i));
            }
            // Una dichiarazione di fine attività per docente: ognuno vede la sua, con il suo link
            if ((string) $i['fine_stato'] === 'da_firmare') {
                $docenti = ServizioIncarichi::docentiDellaLettera($i);
                foreach ($docenti as $dc) {
                    if ((string) $dc['fine_stato'] === 'da_firmare' && (string) $dc['token_fine'] !== '' && $this->lettere->firmatario($i, 'docente', $utente, $dc)) {
                        $dettaglio = 'dichiarazione di fine attività' . (count($docenti) > 1 ? ' (docente ' . (int) $dc['ordine'] . ' di ' . count($docenti) . ')' : '');
                        $out[] = $this->documento($i, 'fine', 'Fine attività · tutor ' . $tutor, $dettaglio, (string) $dc['token_fine'], $this->archivio->fineCorrente($i, $dc), (int) $dc['id']);
                    }
                }
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $i */
    private function documento(array $i, string $parte, string $titolo, string $dettaglio, string $token, ?string $percorso, ?int $docenteFine = null): DocumentoDaFirmare
    {
        $id = (int) $i['id'];
        $registra = $parte === 'fine'
            ? fn (string $pdf): ?string => $this->registro->registraFirmaFine($id, $pdf, 'PDF firmato caricato', $docenteFine)
            : function (string $pdf) use ($id, $parte): ?string {
                $err = $this->lettere->registraFirma($id, $parte === 'direttore' ? 'direttore' : 'docente', $pdf, 'PDF firmato caricato');
                // Con la firma del Direttore la lettera ha tutte le firme: parte il protocollo in Titulus (come dalla pagina del link personale)
                if ($err === null && $parte === 'direttore') {
                    $this->protocollo->dopoFirma($id);
                }

                return $err;
            };

        return new DocumentoDaFirmare(
            $this->tipo(),
            (int) $i['id'],
            $titolo,
            'incarico ' . $i['codice'] . ' · ' . $dettaglio,
            max(0, (int) ($i['gg'] ?? 0)),
            'firma_incarico.php?t=' . urlencode($token),
            $percorso,
            DocumentoDaFirmare::nomeSicuro($this->tipo() . '-' . $parte, (int) $i['id'], (string) $i['codice']),
            $registra
        );
    }
}
