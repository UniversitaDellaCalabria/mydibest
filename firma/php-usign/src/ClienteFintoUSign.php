<?php

declare(strict_types=1);

namespace Unical\USign;

/**
 * U-Sign in memoria, per le prove di chi usa la libreria. La persona «firma» con firma(), rifiuta con rifiuta(), il processo
 * scade con scade(). Il file «firmato» è lo stesso ricevuto, byte per byte.
 */
final class ClienteFintoUSign implements ClienteUSign
{
    /**
     * @var array<string, array{richiesta: RichiestaProcesso, file: array<string, FileDaFirmare>, stato: string,
     *                          rifiuti: list<array{id: ?string, motivo: string, data: string}>}>
     */
    public array $processi = [];

    /** @var array<string, UtenteUSign> per email in minuscolo */
    private array $utenti = [];

    /** @var array<string, ErroreUSign> per nome del metodo */
    private array $guasti = [];

    /** @var list<string> i token per cui è stato chiesto l'avviso */
    public array $notificati = [];

    private int $ultimoFile = 0;

    private int $ultimoLink = 0;

    /** @var array<string, int> per token il numero che compare nel link */
    private array $numeri = [];

    public function aggiungiUtente(UtenteUSign $utente): void
    {
        $this->utenti[strtolower($utente->email)] = $utente;
    }

    /** La prossima chiamata a quel metodo (per esempio «assegna») lancia l'errore */
    public function guasta(string $metodo, ?ErroreUSign $errore = null): void
    {
        $this->guasti[$metodo] = $errore ?? new ErroreUSign("Guasto simulato in $metodo.", 500);
    }

    public function firma(string $token): void
    {
        $this->richiediAssegnato($token);
        $this->processi[$token]['stato'] = 'completed';
    }

    public function rifiuta(string $token, string $motivo): void
    {
        $this->richiediAssegnato($token);
        $this->processi[$token]['stato'] = 'refused';
        $this->processi[$token]['rifiuti'][] = [
            'id' => (string) (count($this->processi[$token]['rifiuti']) + 1),
            'motivo' => $motivo,
            'data' => date(DATE_ATOM),
        ];
    }

    public function scade(string $token): void
    {
        $this->richiediAssegnato($token);
        $this->processi[$token]['stato'] = 'expired';
    }

    public function creaProcesso(RichiestaProcesso $richiesta): string
    {
        $this->forse('creaProcesso');
        $token = 'finto-' . bin2hex(random_bytes(16));
        $this->processi[$token] = ['richiesta' => $richiesta, 'file' => [], 'stato' => 'upload', 'rifiuti' => []];

        return $token;
    }

    public function caricaFile(string $token, FileDaFirmare $file): FileCaricato
    {
        $this->forse('caricaFile');
        $this->processo($token);
        $id = (string) (++$this->ultimoFile);
        $this->processi[$token]['file'][$id] = $file;

        return new FileCaricato($id);
    }

    public function assegna(string $token): void
    {
        $this->forse('assegna');
        $this->processo($token);
        $this->processi[$token]['stato'] = 'sent-to-user';
    }

    public function link(string $token): string
    {
        $this->forse('link');
        $this->processo($token);

        // Come il servizio vero: il link porta un numero suo, non il token
        return 'https://usign.example.org/signRequest/' . ($this->numeri[$token] ??= ++$this->ultimoLink);
    }

    public function stato(string $token): StatoProcesso
    {
        $this->forse('stato');
        $p = $this->processo($token);

        return new StatoProcesso($token, StatoProcesso::normalizza($p['stato']), $p['stato'], $p['rifiuti']);
    }

    public function stati(array $token): array
    {
        $this->forse('stati');
        $esito = [];
        foreach ($token as $t) {
            $esito[$t] = isset($this->processi[$t]) ? $this->stato($t) : new StatoProcesso($t, StatoProcesso::SCONOSCIUTO, '');
        }

        return $esito;
    }

    public function file(string $token): array
    {
        $this->forse('file');
        $p = $this->processo($token);
        $firmato = $p['stato'] === 'completed';
        $elenco = [];
        foreach ($p['file'] as $id => $f) {
            $elenco[] = new FileProcesso((string) $id, $f->nome, $firmato ? 'signed' : 'upload', $firmato);
        }

        return $elenco;
    }

    public function scarica(string $token, string $fileId): string
    {
        $this->forse('scarica');
        $file = $this->processo($token)['file'][$fileId] ?? null;
        if ($file === null) {
            throw ErroreUSign::daRisposta(500, "Unable to download file with id [$fileId]", '', [$token]);
        }

        return $file->dati;
    }

    public function elimina(string $token): void
    {
        $this->forse('elimina');
        $this->processo($token);
        $this->processi[$token]['stato'] = 'deleted';
    }

    public function notifica(string $token): void
    {
        $this->forse('notifica');
        $this->processo($token);
        $this->notificati[] = $token;
    }

    public function utente(string $email): ?UtenteUSign
    {
        $this->forse('utente');

        return $this->utenti[strtolower(trim($email))] ?? null;
    }

    private function forse(string $metodo): void
    {
        $errore = $this->guasti[$metodo] ?? null;
        if ($errore !== null) {
            unset($this->guasti[$metodo]);
            throw $errore;
        }
    }

    /** @return array{richiesta: RichiestaProcesso, file: array<string, FileDaFirmare>, stato: string, rifiuti: list<array{id: ?string, motivo: string, data: string}>} */
    private function processo(string $token): array
    {
        return $this->processi[$token]
            ?? throw ErroreUSign::daRisposta(500, 'Unable to get process', 'process not found', [$token]);
    }

    /** Per i metodi delle prove: si firma, rifiuta o scade solo un processo assegnato, o uno sincrono (async false) con i file caricati */
    private function richiediAssegnato(string $token): void
    {
        $stato = $this->processi[$token]['stato'] ?? null;
        $sincrono = $stato === 'upload' && !$this->processi[$token]['richiesta']->asincrono && $this->processi[$token]['file'] !== [];
        if ($stato !== 'sent-to-user' && !$sincrono) {
            throw new \LogicException('Il processo finto ' . ($stato === null ? 'non esiste.' : "è nello stato «{$stato}», non assegnato."));
        }
    }
}
