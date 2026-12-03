<?php

declare(strict_types=1);

namespace Unical\USign;

/**
 * Il processo di firma dall'inizio alla fine: avvia() lo crea e lo assegna (firma asincrona), prepara() lo crea senza assegnarlo
 * (firma sincrona), raccogli() riporta i file firmati.
 */
final class ServizioFirmaAsincrona
{
    public function __construct(private readonly ClienteUSign $cliente)
    {
    }

    /**
     * Crea il processo, carica i file (il primo è sempre il «padre»), lo assegna e ne chiede il link. Se un passo fallisce
     * il processo creato viene cancellato e l'errore originale rilanciato.
     *
     * @param list<FileDaFirmare> $file almeno uno
     * @throws ErroreUSign
     */
    public function avvia(RichiestaProcesso $richiesta, array $file): ProcessoAvviato
    {
        return $this->creaECarica($richiesta, $file, function (#[\SensitiveParameter] string $token): string {
            $this->cliente->assegna($token);

            return $this->cliente->link($token);
        });
    }

    /**
     * Per la firma sincrona (la persona firma dentro la pagina di chi usa la libreria, con l'SDK JavaScript): crea il processo e carica
     * i file, senza assegnarlo e senza chiedere il link (che resta vuoto). Se un passo fallisce il processo creato viene cancellato.
     * La richiesta va creata con asincrono: false.
     *
     * @param list<FileDaFirmare> $file almeno uno
     * @throws ErroreUSign
     */
    public function prepara(RichiestaProcesso $richiesta, array $file): ProcessoAvviato
    {
        return $this->creaECarica($richiesta, $file, static fn (): string => '');
    }

    /**
     * @param list<FileDaFirmare> $file
     * @param \Closure(string): string $poi cosa fare con il processo caricato; restituisce il link ('' = nessuno)
     */
    private function creaECarica(RichiestaProcesso $richiesta, array $file, \Closure $poi): ProcessoAvviato
    {
        $file = array_values($file);
        if ($file === []) {
            throw new \InvalidArgumentException('Serve almeno un file da firmare.');
        }
        foreach ($file as $f) {
            if (!$f instanceof FileDaFirmare) {
                throw new \InvalidArgumentException('Serve un elenco di FileDaFirmare.');
            }
        }

        $token = $this->cliente->creaProcesso($richiesta);
        try {
            $fileIds = [];
            $avvisi = [];
            foreach ($file as $i => $f) {
                $caricato = $this->cliente->caricaFile($token, $i === 0 && $f->figlio ? $f->conFiglio(false) : $f);
                $fileIds[] = $caricato->fileId;
                if ($caricato->avviso !== null) {
                    $avvisi[$caricato->fileId] = $caricato->avviso;
                }
            }

            return new ProcessoAvviato($token, $poi($token), $fileIds, $avvisi);
        } catch (\Throwable $errore) {
            try {
                $this->cliente->elimina($token);
            } catch (\Throwable) {
                // Il processo resta su U-Sign fino alla scadenza: conta di più il motivo per cui l'avvio è fallito
            }
            throw $errore;
        }
    }

    /**
     * Chiede lo stato; se il processo è firmato scarica i file firmati. Non cancella nulla da U-Sign.
     *
     * @throws ErroreUSign
     */
    public function raccogli(#[\SensitiveParameter] string $token): Raccolta
    {
        $stato = $this->cliente->stato($token);
        if ($stato->valore !== StatoProcesso::FIRMATO) {
            return new Raccolta($stato);
        }

        $file = $this->cliente->file($token);
        $firmati = [];
        foreach ($file as $f) {
            if ($f->firmato) {
                $firmati[] = new FileFirmato($f->fileId, $f->nome, $this->cliente->scarica($token, $f->fileId));
            }
        }
        // Meglio un errore (e riprovare) che chiudere come firmato un processo senza avere nulla in mano
        if ($firmati === []) {
            throw new ErroreUSign('Il processo risulta firmato, ma U-Sign non indica nessun file come firmato.');
        }

        return new Raccolta($stato, $firmati, $file);
    }
}
