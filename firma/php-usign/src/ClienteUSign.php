<?php

declare(strict_types=1);

namespace Unical\USign;

/**
 * Le operazioni di U-Sign che servono alla firma asincrona. Ognuna lancia ErroreUSign se il servizio risponde con un errore.
 * Il token di processo è un segreto: con il token si scaricano i file senza password.
 */
interface ClienteUSign
{
    /** @return string il token del processo creato */
    public function creaProcesso(RichiestaProcesso $richiesta): string;

    public function caricaFile(#[\SensitiveParameter] string $token, FileDaFirmare $file): FileCaricato;

    /** Chiude il caricamento e rende il processo visibile a chi deve firmare */
    public function assegna(#[\SensitiveParameter] string $token): void;

    /** @return string l'indirizzo della pagina di U-Sign dove si firma */
    public function link(#[\SensitiveParameter] string $token): string;

    public function stato(#[\SensitiveParameter] string $token): StatoProcesso;

    /**
     * @param list<string> $token
     * @return array<string, StatoProcesso> uno per ogni token chiesto (SCONOSCIUTO se U-Sign non lo sa dire)
     */
    public function stati(#[\SensitiveParameter] array $token): array;

    /** @return list<FileProcesso> */
    public function file(#[\SensitiveParameter] string $token): array;

    /** @return string il contenuto binario del file */
    public function scarica(#[\SensitiveParameter] string $token, string $fileId): string;

    public function elimina(#[\SensitiveParameter] string $token): void;

    /** Manda a chi deve firmare l'email di avviso */
    public function notifica(#[\SensitiveParameter] string $token): void;

    /** @return ?UtenteUSign null se U-Sign non conosce l'indirizzo */
    public function utente(string $email): ?UtenteUSign;
}
