<?php

declare(strict_types=1);

namespace Unical\USign;

/** Il processo di firma da creare: chi firma (email o username), come si chiama e chi risulta mittente. */
final class RichiestaProcesso
{
    /**
     * @param string $nome titolo del processo
     * @param string $email indirizzo di chi firma, come censito su U-Sign
     * @param string $username in alternativa all'email (remote_user dell'identity provider)
     * @param string $descrizione nota per chi firma
     * @param string $mittente nome mostrato su U-Sign come mittente (assignee_name)
     * @param bool $asincrono valore di «async» in createProcess (true: la persona firma sulla pagina di U-Sign; false: firma sincrona)
     */
    public function __construct(
        public readonly string $nome,
        public readonly string $email = '',
        public readonly string $username = '',
        public readonly string $descrizione = '',
        public readonly string $mittente = '',
        public readonly string $tipoDocumento = 'ALTRO',
        public readonly bool $asincrono = true,
    ) {
        if (trim($nome) === '') {
            throw new \InvalidArgumentException('Manca il nome del processo.');
        }
        if (trim($email) === '' && trim($username) === '') {
            throw new \InvalidArgumentException('Serve l\'email o l\'username di chi deve firmare.');
        }
    }

    /** @return array<string, mixed> il corpo di createProcess; «async» è true se non si dice altrimenti */
    public function perJson(): array
    {
        return array_filter([
            'process_name' => $this->nome,
            'process_description' => $this->descrizione,
            'assignee_name' => $this->mittente,
            'document_type' => $this->tipoDocumento,
            'email' => $this->email,
            'username' => $this->username,
        ], static fn (string $v): bool => $v !== '') + ['async' => $this->asincrono];
    }
}
