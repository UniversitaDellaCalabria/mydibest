<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Sito;
use App\Infrastructure\Storage\Upload;
use App\Pubblicazioni\AllegatiPubblicazioni;
use App\Pubblicazioni\LimitiCaricamento;

/**
 * I file allegati alle richieste dei laboratori a campioni (richiesta_risorsa.php), ai messaggi e, dalla R12, alle prenotazioni a orario dei laboratori (calendario_area.php).
 * Il nome della classe è quello di partenza: le regole sono le stesse per tutti, e le usano ServizioRichieste, ServizioMessaggiPrenotazione e l'importatore. Stanno in una cartella
 * chiusa al web (uploads/richieste_risorse/, «Require all denied»): si scaricano solo da richiesta_allegato.php e da prenotazione_risorsa_allegato.php, che controllano chi chiede il file. Fino a 10 MB l'uno; estensione e tipo letto dal
 * contenuto del file (finfo) devono andare d'accordo; nome sul disco casuale (il nome vero resta nel database, per il download).
 * Ammessi: pdf, jpg, png, xlsx, xls, csv, docx, zip. Mai SVG, HTML, XML, script (lo vieta anche Upload).
 *
 * $soloFileCaricati = false serve solo alle prove automatiche: accetta file che non arrivano da un modulo web (li copia invece di spostarli).
 */
final class AllegatiRichieste
{
    public const CARTELLA = 'uploads/richieste_risorse/';

    public const MAX_BYTE = 10 * 1024 * 1024;

    /** Quanti file alla creazione della richiesta (o della prenotazione) e quanti in ogni messaggio. */
    public const MAX_ALLA_CREAZIONE = 5;
    public const MAX_PER_MESSAGGIO = 1;

    /** estensione => tipi MIME che il contenuto può avere (xlsx e docx sono archivi zip: finfo, a seconda del server, dice l'uno o l'altro) */
    public const TIPI = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'xls' => ['application/vnd.ms-excel', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'],
        'csv' => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'zip' => ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'],
    ];

    public function __construct(private Upload $upload, private Sito $sito, private bool $soloFileCaricati = true)
    {
    }

    /** Le estensioni ammesse come testo («pdf, jpg, png, …»), per i messaggi e per il campo del modulo. */
    public static function estensioni(): string
    {
        return implode(', ', array_filter(array_keys(self::TIPI), static fn (string $e): bool => $e !== 'jpeg'));
    }

    /** L'attributo accept del campo file. */
    public static function accept(): string
    {
        return implode(',', array_map(static fn (string $e): string => '.' . $e, array_keys(self::TIPI)));
    }

    /**
     * Perché il file non va bene (null se va bene): non è arrivato, troppo grande, estensione o contenuto non ammessi.
     *
     * @param array<string, mixed> $file elemento di $_FILES (un file solo)
     */
    public static function errore(array $file): ?string
    {
        $nome = (string) ($file['name'] ?? '');
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $troppo = static fn (): string => "«{$nome}»: il file è troppo grande (massimo " . LimitiCaricamento::dalServer(self::MAX_ALLA_CREAZIONE)->fileMaxInParole() . ').';
        if (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int) ($file['size'] ?? 0) > self::MAX_BYTE) {
            return $troppo();
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp)) {
            return "«{$nome}»: il file non è arrivato, riprova.";
        }
        if (filesize($tmp) > self::MAX_BYTE) {
            return $troppo();
        }
        $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
        if (!isset(self::TIPI[$ext]) || !in_array(self::tipoContenuto($tmp), self::TIPI[$ext], true)) {
            return "«{$nome}»: sono ammessi solo file " . self::estensioni() . '.';
        }

        return null;
    }

    /**
     * I file di un campo multiplo (name="allegati[]") come elenco di file singoli, senza le caselle lasciate vuote.
     *
     * @param array<string, mixed>|null $campo
     * @return list<array<string, mixed>>
     */
    public static function elenco(?array $campo): array
    {
        return $campo === null ? [] : AllegatiPubblicazioni::elenco($campo);
    }

    /**
     * Gli errori di un elenco di file mandati insieme alla creazione di una richiesta o di una prenotazione: troppi file, e il motivo di ciascuno che non va. $a dice a cosa si allega
     * («alla richiesta», «alla prenotazione»). Elenco vuoto = tutto a posto.
     *
     * @param list<array<string, mixed>> $file
     * @return list<string>
     */
    public static function erroriElenco(array $file, string $a): array
    {
        $errori = [];
        if (count($file) > self::MAX_ALLA_CREAZIONE) {
            $errori[] = 'Puoi allegare al massimo ' . self::MAX_ALLA_CREAZIONE . " file $a (altri li puoi mandare dopo, nei messaggi).";
        }
        foreach ($file as $f) {
            if (($e = self::errore($f)) !== null) {
                $errori[] = $e;
            }
        }

        return $errori;
    }

    /**
     * Salva tutti i file di un elenco (già controllato con erroriElenco()): [[percorso, nome vero], …] se sono andati tutti bene. Se uno non si salva toglie quelli già salvati e
     * ritorna l'errore da mostrare: o tutti o nessuno.
     *
     * @param list<array<string, mixed>> $file
     * @return array{0: list<array{0: string, 1: string}>, 1: ?string}
     */
    public function salvaTutti(array $file): array
    {
        $salvati = [];
        foreach ($file as $f) {
            $percorso = $this->salva($f);
            if ($percorso === null) {
                foreach ($salvati as [$p]) {
                    $this->elimina($p);
                }

                return [[], '«' . (string) ($f['name'] ?? 'file') . '»: non sono riuscito a salvare il file, riprova.'];
            }
            $salvati[] = [$percorso, mb_substr((string) ($f['name'] ?? 'file'), 0, 255)];
        }

        return [$salvati, null];
    }

    /**
     * Salva il file (già controllato con errore()): percorso relativo alla radice del sito, null se non riesce.
     *
     * @param array<string, mixed> $file
     */
    public function salva(array $file): ?string
    {
        if (self::errore($file) !== null) {
            return null;
        }
        $dir = $this->sito->radice() . '/' . self::CARTELLA;
        $this->upload->cartellaProtetta($dir, 'Allegati delle richieste e delle prenotazioni ai laboratori: si scaricano solo da richiesta_allegato.php e prenotazione_risorsa_allegato.php');
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if ($this->soloFileCaricati) {
            $nome = $this->upload->salva($file, $dir, array_keys(self::TIPI), array_values(array_unique(array_merge(...array_values(self::TIPI)))));

            return $nome !== null ? self::CARTELLA . $nome : null;
        }
        $nome = bin2hex(random_bytes(16)) . '.' . $ext;

        return @copy((string) $file['tmp_name'], $dir . $nome) ? self::CARTELLA . $nome : null;
    }

    /** Il percorso assoluto del file solo se sta davvero nella cartella degli allegati (null altrimenti o se non c'è). */
    public function percorsoAssoluto(string $relativo): ?string
    {
        if ($relativo === '' || !str_starts_with($relativo, self::CARTELLA) || str_contains($relativo, '..')) {
            return null;
        }
        $base = realpath($this->sito->radice() . '/' . self::CARTELLA);
        $vero = realpath($this->sito->radice() . '/' . $relativo);
        if ($base === false || $vero === false || !is_file($vero) || dirname($vero) !== $base) {
            return null;
        }

        return $vero;
    }

    /** Cancella il file dal disco (solo se sta nella cartella degli allegati). */
    public function elimina(string $relativo): void
    {
        $vero = $this->percorsoAssoluto($relativo);
        if ($vero !== null) {
            @unlink($vero);
        }
    }

    private static function tipoContenuto(string $percorso): string
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return '';
        }
        $tipo = finfo_file($finfo, $percorso);
        finfo_close($finfo);

        return is_string($tipo) ? $tipo : '';
    }
}
