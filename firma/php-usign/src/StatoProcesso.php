<?php

declare(strict_types=1);

namespace Unical\USign;

/**
 * Lo stato di un processo di firma, ridotto a pochi valori. Le guide non sono concordi sui nomi: quello ricevuto resta in
 * $grezzo e i rifiuti (anche passati) in $rifiuti.
 */
final class StatoProcesso
{
    public const IN_CORSO = 'IN_CORSO';
    public const FIRMATO = 'FIRMATO';
    public const RIFIUTATO = 'RIFIUTATO';
    public const SCADUTO = 'SCADUTO';
    public const ELIMINATO = 'ELIMINATO';
    public const SCONOSCIUTO = 'SCONOSCIUTO';

    /** @param list<array{id: ?string, motivo: string, data: string}> $rifiuti */
    public function __construct(
        #[\SensitiveParameter] public readonly string $token,
        public readonly string $valore,
        public readonly string $grezzo,
        public readonly array $rifiuti = [],
    ) {
    }

    public static function normalizza(string $grezzo): string
    {
        $s = str_replace('_', '-', strtolower(trim($grezzo)));
        if (str_starts_with($s, 'refus') || str_starts_with($s, 'reject')) {
            return self::RIFIUTATO;
        }

        return match ($s) {
            'active', 'upload', 'confirm', 'sent-to-user', 'otp' => self::IN_CORSO,
            'success', 'completed' => self::FIRMATO,
            'expired' => self::SCADUTO,
            'deleted' => self::ELIMINATO,
            default => self::SCONOSCIUTO,
        };
    }

    /** @param array<array-key, mixed> $voce {status, token, rejections: [{id, reason, date}]} */
    public static function daRisposta(#[\SensitiveParameter] string $token, array $voce): self
    {
        $grezzo = is_string($voce['status'] ?? null) ? $voce['status'] : '';
        $rifiuti = [];
        foreach (is_array($voce['rejections'] ?? null) ? $voce['rejections'] : [] as $r) {
            if (is_array($r)) {
                $rifiuti[] = [
                    'id' => is_scalar($r['id'] ?? null) ? (string) $r['id'] : null,
                    'motivo' => is_scalar($r['reason'] ?? null) ? (string) $r['reason'] : '',
                    'data' => is_scalar($r['date'] ?? null) ? (string) $r['date'] : '',
                ];
            }
        }

        return new self($token, self::normalizza($grezzo), $grezzo, $rifiuti);
    }

    /** Il processo non cambierà più da sé */
    public function chiuso(): bool
    {
        return in_array($this->valore, [self::FIRMATO, self::RIFIUTATO, self::SCADUTO, self::ELIMINATO], true);
    }
}
