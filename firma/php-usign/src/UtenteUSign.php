<?php

declare(strict_types=1);

namespace Unical\USign;

/** Un utente censito su U-Sign, con lo stato del suo certificato di firma. */
final class UtenteUSign
{
    public function __construct(
        public readonly string $email,
        public readonly string $username = '',
        public readonly string $nome = '',
        public readonly string $cognome = '',
        public readonly string $statoCertificato = '',
        public readonly ?\DateTimeImmutable $scadenzaCertificato = null,
        public readonly bool $eliminato = false,
    ) {
    }

    /** @param array<array-key, mixed> $r la risposta di users/userInfo */
    public static function daRisposta(array $r): self
    {
        $t = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $certificato = is_array($r['certificate'] ?? null) ? $r['certificate'] : [];

        return new self(
            $t($r['mail'] ?? $r['email'] ?? null),
            $t($r['username'] ?? null),
            $t($r['firstName'] ?? null),
            $t($r['lastName'] ?? null),
            $t($certificato['status'] ?? null),
            self::data($certificato['dtFineVldt'] ?? null),
            filter_var($r['isDeleted'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }

    /** Decide U-Sign: il certificato deve risultare VALID */
    public function puoFirmare(): bool
    {
        return !$this->eliminato && strtoupper($this->statoCertificato) === 'VALID';
    }

    /** U-Sign usa i millisecondi (1811030400000); altri metodi gg/mm/aaaa */
    private static function data(mixed $v): ?\DateTimeImmutable
    {
        if (is_numeric($v)) {
            return (new \DateTimeImmutable('@' . intdiv((int) $v, 1000)))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        }
        if (is_string($v) && $v !== '') {
            return \DateTimeImmutable::createFromFormat('!d/m/Y', $v) ?: null;
        }

        return null;
    }
}
