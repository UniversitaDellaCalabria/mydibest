<?php

declare(strict_types=1);

namespace Unical\USign;

/** Un file dentro un processo di firma, come lo elenca U-Sign. */
final class FileProcesso
{
    /** @param list<string> $firmatari nomi di chi risulta aver firmato */
    public function __construct(
        public readonly string $fileId,
        public readonly string $nome,
        public readonly string $passo,
        public readonly bool $firmato,
        public readonly array $firmatari = [],
    ) {
    }

    /** @param array<array-key, mixed> $voce null se manca l'identificativo */
    public static function daRisposta(array $voce): ?self
    {
        $id = $voce['file-id'] ?? $voce['fileId'] ?? null;
        if (!is_scalar($id) || (string) $id === '') {
            return null;
        }
        $passo = is_string($voce['work-flow-file-step'] ?? null) ? $voce['work-flow-file-step'] : '';
        $firmatari = [];
        foreach (is_array($voce['firmaFilesignDetailss'] ?? null) ? $voce['firmaFilesignDetailss'] : [] as $firma) {
            if (is_array($firma) && is_string($firma['nome_comune'] ?? null)) {
                $firmatari[] = $firma['nome_comune'];
            }
        }

        return new self(
            (string) $id,
            is_string($voce['filename'] ?? null) ? $voce['filename'] : '',
            $passo,
            strtolower($passo) === 'signed',
            $firmatari,
        );
    }
}
