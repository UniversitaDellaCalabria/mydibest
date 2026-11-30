<?php

declare(strict_types=1);

namespace Unical\USign;

/** Un file da caricare in un processo di firma. */
final class FileDaFirmare
{
    public const TIPI_FIRMA = ['PADES', 'GRAPHIC', 'REQUIRED', 'XADES', 'CADES'];

    public readonly string $nome;

    /**
     * @param string $dati contenuto binario
     * @param string $tipoFirma PADES (invisibile), GRAPHIC (PAdES visibile), REQUIRED (posizione scelta da chi firma), XADES, CADES
     * @param bool $figlio il file è un allegato del primo del processo (il primo non lo è mai)
     */
    public function __construct(
        string $nome,
        public readonly string $dati,
        public readonly string $tipoFirma = 'PADES',
        public readonly bool $marcaTemporale = false,
        public readonly bool $figlio = false,
    ) {
        // Solo il nome del file, senza percorso né caratteri di controllo
        $nome = trim((string) preg_replace('/[\x00-\x1F\x7F"]+/', '', $nome));
        $pezzi = preg_split('~[/\\\\]~', $nome) ?: [];
        $this->nome = (string) end($pezzi);
        if ($this->nome === '') {
            throw new \InvalidArgumentException('Manca il nome del file.');
        }
        if ($dati === '') {
            throw new \InvalidArgumentException('Il file è vuoto.');
        }
        // U-Sign ripiega in silenzio su CADES se non riconosce il tipo: meglio fermarsi qui
        if (!in_array($tipoFirma, self::TIPI_FIRMA, true)) {
            throw new \InvalidArgumentException('Tipo di firma non valido: ' . $tipoFirma . '.');
        }
    }

    /** Lo stesso file, come padre o come figlio */
    public function conFiglio(bool $figlio): self
    {
        return new self($this->nome, $this->dati, $this->tipoFirma, $this->marcaTemporale, $figlio);
    }

    public function tipoMime(): string
    {
        return match (strtolower(pathinfo($this->nome, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'xml' => 'application/xml',
            default => 'application/octet-stream',
        };
    }
}
