<?php

declare(strict_types=1);

namespace Unical\USign;

/** La firma asincrona dall'inizio alla fine: avvia() crea e assegna il processo, raccogli() riporta i file firmati. */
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
        $file = array_values($file);
        if ($file === []) {
            throw new \InvalidArgumentException('Serve almeno un file da firmare.');
        }
        foreach ($file as $f) {
            if (!$f instanceof FileDaFirmare) {
                throw new \InvalidArgumentException('avvia() vuole un elenco di FileDaFirmare.');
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
            $this->cliente->assegna($token);

            return new ProcessoAvviato($token, $this->cliente->link($token), $fileIds, $avvisi);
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
