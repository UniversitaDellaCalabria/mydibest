<?php

declare(strict_types=1);

namespace Unical\USign;

final class RispostaHttp
{
    /** @param array<string, string> $intestazioni nomi in minuscolo */
    public function __construct(
        public readonly int $stato,
        public readonly string $corpo,
        public readonly array $intestazioni = [],
    ) {
    }
}
