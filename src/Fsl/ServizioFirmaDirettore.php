<?php

declare(strict_types=1);

namespace App\Fsl;

use App\Core\File;
use App\Core\Sito;
use App\Infrastructure\Pdf\MessaggiFirma;
use App\Infrastructure\Storage\Upload;
use App\Uffici\Direzione;
use App\Tutorato\VerificaPdfFirmato;

/**
 * Firma PAdES del Direttore sulla convenzione che la scuola ha già firmato. L'ufficio manda la convenzione al Direttore (link personale
 * per email); il Direttore, dopo l'accesso, la firma con U-Sign (scrivania delle firme) oppure scarica il PDF, lo firma e lo carica.
 * Il PDF firmato deve avere una firma in più di quello della scuola; se qualcosa non torna (file riscritto, formato, certificato) non si blocca:
 * l'ufficio legge un avviso accanto al PDF. Poi l'ufficio la protocolla e la registra.
 */
final class ServizioFirmaDirettore
{
    /** Il blocco della convenzione è occupato: la firma non si registra e il PDF si ricarica. */
    public const RICARICALO = 'Il portale sta ancora lavorando su questa convenzione e la tua firma non si è potuta registrare adesso. Non firmare di nuovo con un altro codice: riprova tra un minuto a caricare il PDF firmato o avvisa l\'ufficio.';

    /** @var (callable(int): mixed)|null chiamata dopo ogni firma registrata: il protocollo automatico (vedi Registrazione) */
    private $dopoLaFirma = null;

    public function __construct(
        private ConvenzioneCompilataRepository $compilate,
        private Direzione $direzione,
        private NotificheConvenzioni $notifiche,
        private VerificaPdfFirmato $verifica,
        private Upload $upload,
        private Sito $sito
    ) {
    }

    /**
     * Cosa fare subito dopo una firma registrata (il protocollo automatico). Non può mai far fallire la firma: un errore qui si ignora e il resto
     * (protocollo con il pulsante o a mano) resta all'ufficio.
     *
     * @param callable(int): mixed $f
     */
    public function conDopoFirma(callable $f): self
    {
        $this->dopoLaFirma = $f;

        return $this;
    }

    /** @return array{nome: string, email: string, cf: string} */
    public function direttore(): array
    {
        return $this->direzione->chiFirma();
    }

    public function configurato(): bool
    {
        return filter_var($this->direttore()['email'], FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return array<string, mixed>|null */
    public function perToken(string $token): ?array
    {
        return $this->compilate->perTokenDirettore($token);
    }

    /**
     * L'ufficio manda la convenzione presa in carico al Direttore. Ritorna il messaggio di errore, null se è andato a buon fine.
     */
    public function invia(int $id): ?string
    {
        $cc = $this->compilate->perId($id);
        if (!$cc || empty($cc['file_firmato']) || !in_array((string) $cc['stato_iter'], [Costanti::ITER_IN_CARICO, Costanti::ITER_DA_FIRMARE], true)) {
            return 'Prima prendi in carico la convenzione, poi puoi mandarla al Direttore.';
        }
        if (!$this->configurato()) {
            return 'Indica prima il Direttore del Dipartimento in Persone e permessi → Uffici e persone → Direzione: il link di firma arriva alla sua email.';
        }
        $token = bin2hex(random_bytes(20));
        if (!$this->compilate->daFirmare($id, $token)) {
            return 'La convenzione non è più in attesa di andare al Direttore (nel frattempo è stata rifiutata, firmata o registrata): ricarica la pagina.';
        }
        $d = $this->direttore();
        $dati = json_decode((string) ($cc['dati_json'] ?? ''), true) ?: [];
        $this->notifiche->firmaRichiesta($d['email'], $d['nome'], (string) (($dati['scuola']['denominazione'] ?? '') ?: 'Scuola'), $token);

        return null;
    }

    /**
     * La persona collegata è chi firma ora: il Direttore o, con «Direttore assente» attivo, il vice (stessa email o stesso codice fiscale).
     *
     * @param array<string, mixed>|null $utente
     */
    public function puoFirmare(?array $utente): bool
    {
        return $this->direzione->puoFirmare($utente);
    }

    /** Percorso del PDF della scuola da firmare (solo dentro la cartella delle firmate), null se non c'è. */
    public function pdfDaFirmare(array $cc): ?string
    {
        $base = realpath($this->sito->radice() . '/' . rtrim(Costanti::DIR_FIRMATE, '/'));
        $p = !empty($cc['file_firmato']) ? realpath($this->sito->radice() . '/' . $cc['file_firmato']) : false;

        return $base && $p && strpos($p, $base . DIRECTORY_SEPARATOR) === 0 && is_file($p) ? $p : null;
    }

    /** Firma fatta fuori dal portale (U-Sign o sul proprio computer): si registra il PDF firmato. Ritorna il messaggio di errore, null se la firma è registrata. */
    public function caricaFirmato(array $cc, string $pdfFirmato): ?string
    {
        if (strlen($pdfFirmato) > Costanti::MAX_FIRMATA * 2) {
            MessaggiFirma::registraRifiuto('firma del Direttore FSL', MessaggiFirma::GRANDE);

            return 'Il file è troppo grande.';
        }

        return $this->registra($cc, $pdfFirmato, 'PDF firmato caricato');
    }

    /**
     * Controlla il PDF firmato (deve avere una firma in più; il resto diventa un avviso per l'ufficio), lo salva e avvisa l'ufficio.
     *
     * @param array<string, mixed> $cc
     */
    private function registra(array $cc, string $firmato, string $come): ?string
    {
        if ((string) $cc['stato_iter'] !== Costanti::ITER_DA_FIRMARE) {
            return 'La convenzione non è in attesa della tua firma.';
        }
        // Il salvataggio sta sotto il blocco dell'istituto, con la riga riletta: se mentre il Direttore firmava l'ufficio ha rifiutato, rimandato il link o
        // registrato a mano il numero, la firma non scavalca niente. Se il blocco è occupato la firma è già stata fatta: si aspetta più a lungo del solito.
        try {
            $esito = $this->compilate->sottoBloccoDi($cc, fn (): array => $this->registraSottoBlocco($cc, $firmato, $come), $this->compilate->attesaLunga());
        } catch (BloccoOccupato) {
            error_log('[convenzione FSL] firma del Direttore non registrata adesso: blocco occupato (compilazione ' . (int) $cc['id'] . ')');

            return self::RICARICALO;
        }
        if ($esito['errore'] !== null) {
            return $esito['errore'];
        }
        $dati = json_decode((string) ($cc['dati_json'] ?? ''), true) ?: [];
        $this->notifiche->firmataDalDirettore((string) (($dati['scuola']['denominazione'] ?? '') ?: 'Scuola'), $this->destinatariUfficio(), (int) $cc['id']);
        // La firma è salvata e l'ufficio avvisato, il blocco è libero: solo ora, e senza mai far fallire la firma, può partire il protocollo automatico
        if ($this->dopoLaFirma !== null) {
            try {
                ($this->dopoLaFirma)((int) $cc['id']);
            } catch (\Throwable $e) {
                error_log('[convenzione FSL] protocollo automatico dopo la firma: ' . $e->getMessage());
            }
        }

        return null;
    }

    /** L'ufficio che segue le convenzioni FSL: chi riceve gli avvisi. @return list<string> */
    public function destinatariUfficio(): array
    {
        return array_values(array_unique(array_map('strtolower', array_merge($this->compilate->emailAbilitati(), [Costanti::EMAIL_UFFICIO]))));
    }

    /**
     * La registrazione vera, con il blocco dell'istituto in mano. $cc è la riga di quando il Direttore ha cominciato a firmare: si rilegge e si confronta
     * (fase, link e PDF della scuola da cui si è partiti), poi l'UPDATE è condizionato agli stessi valori. Se qualcosa è cambiato il file nuovo si cancella.
     *
     * @param array<string, mixed> $cc
     * @return array{errore: string|null}
     */
    private function registraSottoBlocco(array $cc, string $firmato, string $come): array
    {
        $ko = static fn (string $m): array => ['errore' => $m];
        $ora = $this->compilate->perId((int) $cc['id']);
        if (!$ora) {
            return $ko('Questa convenzione non esiste più.');
        }
        if ((string) $ora['stato_iter'] !== Costanti::ITER_DA_FIRMARE) {
            return $ko(match ((string) $ora['stato_iter']) {
                Costanti::ITER_RIFIUTATA => 'La convenzione non è più in attesa della tua firma: nel frattempo l\'ufficio l\'ha rimandata alla scuola. La firma non è stata registrata.',
                Costanti::ITER_FIRMATA => 'La convenzione è già stata firmata (da un\'altra scheda o da un altro caricamento): la tua firma non è stata registrata.',
                Costanti::ITER_PROTOCOLLATA => 'La convenzione non è più in attesa della tua firma: nel frattempo l\'ufficio l\'ha già registrata. La firma non è stata registrata.',
                default => 'La convenzione non è più in attesa della tua firma (è cambiata mentre firmavi). La firma non è stata registrata.',
            });
        }
        if ((string) ($ora['token_direttore'] ?? '') !== (string) ($cc['token_direttore'] ?? '') || (string) ($ora['file_firmato'] ?? '') !== (string) ($cc['file_firmato'] ?? '')) {
            return $ko('L\'ufficio ha rimandato la convenzione (nuovo link o nuovo PDF) mentre firmavi: apri il link nuovo che ti è arrivato per email. La firma non è stata registrata.');
        }
        $p = $this->pdfDaFirmare($ora);
        if ($p === null) {
            return $ko('Manca il PDF della convenzione.');
        }
        [$err, $info] = $this->verifica->verifica((string) file_get_contents($p), $firmato, $this->direttore()['cf'], false);
        if ($err) {
            return $ko($err);
        }
        $cartella = $this->sito->radice() . '/' . Costanti::DIR_CONVENZIONI;
        $this->upload->cartellaProtetta($cartella, 'Convenzioni firmate: si scaricano solo dal pannello (admin/convenzione_file.php)');
        $nome = bin2hex(random_bytes(16)) . '.pdf';
        if (file_put_contents($cartella . $nome, $firmato) === false) {
            return $ko('Non riesco a salvare il file: riprova tra poco.');
        }
        $chi = $info['nome'] !== '' ? $info['nome'] : $this->direttore()['nome'];
        if (!$this->compilate->segnaFirmataDirettore((int) $ora['id'], Costanti::DIR_CONVENZIONI . $nome, $chi . ' (' . $come . ')', (string) $info['avviso'], (string) ($ora['token_direttore'] ?? ''), (string) ($ora['file_firmato'] ?? ''))) {
            File::togli($cartella . $nome);

            return $ko('La convenzione è cambiata mentre firmavi: la firma non è stata registrata.');
        }

        return ['errore' => null];
    }

}
