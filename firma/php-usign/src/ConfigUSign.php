<?php

declare(strict_types=1);

namespace Unical\USign;

/**
 * Dove collegarsi a U-Sign e con quale utenza applicativa. Non sa nulla di database o di file di configurazione.
 * La password non ne fa parte: si passa a parte al cliente, così non finisce per sbaglio in un log.
 */
final class ConfigUSign
{
    /** Indirizzo di base dell'API, sempre con la barra finale (esempio: https://firma.example.org/my-web-firma/) */
    public readonly string $urlBase;

    public function __construct(
        string $urlBase,
        public readonly string $utente,
        public readonly string $nome = '',
    ) {
        $url = rtrim(trim($urlBase), '/');
        $this->urlBase = $url === '' ? '' : $url . '/';
    }

    /** @param array<string, mixed> $r chiavi: url, utente (obbligatorie), nome */
    public static function daArray(array $r): self
    {
        return new self(
            (string) ($r['url'] ?? ''),
            (string) ($r['utente'] ?? ''),
            (string) ($r['nome'] ?? ''),
        );
    }

    /** Legge USIGN_URL, USIGN_UTENTE e USIGN_NOME dalle variabili d'ambiente. La password è USIGN_PASSWORD, da leggere a parte. */
    public static function daAmbiente(string $prefisso = 'USIGN_'): self
    {
        $v = static fn (string $k): string => (string) (getenv($prefisso . $k) ?: '');

        return new self($v('URL'), $v('UTENTE'), $v('NOME'));
    }

    /** Mancano i dati per collegarsi? (testo dell'avviso, null se è completa) */
    public function incompleta(): ?string
    {
        if ($this->urlBase === '') {
            return 'Manca l\'indirizzo del servizio.';
        }
        // La password viaggia in ogni chiamata (Basic Auth): mai in chiaro
        if (!str_starts_with(strtolower($this->urlBase), 'https://')) {
            return 'L\'indirizzo del servizio deve cominciare con https://.';
        }
        if (trim($this->utente) === '') {
            return 'Manca l\'utente.';
        }

        return null;
    }
}
