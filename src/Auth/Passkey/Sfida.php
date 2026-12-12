<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

use App\Assistenza\Push\CurvaEc;
use App\Auth\Sessione;
use App\Core\Orologio;

/** La sfida che il telefono deve firmare: 32 byte a caso in sessione, validi 5 minuti, usati una volta sola e solo per lo scopo per cui sono nati. */
final class Sfida
{
    private const CHIAVE = 'passkey_sfida';
    private const DURATA_SECONDI = 300;

    public function __construct(private Sessione $sessione, private Orologio $orologio)
    {
    }

    /** @return string la sfida in base64url */
    public function nuova(string $scopo): string
    {
        $sfida = CurvaEc::b64uCodifica(random_bytes(32));
        $this->sessione->scrivi(self::CHIAVE, ['scopo' => $scopo, 'valore' => $sfida, 'fino' => $this->orologio->adesso()->getTimestamp() + self::DURATA_SECONDI]);

        return $sfida;
    }

    /** La sfida in attesa per quello scopo, tolta dalla sessione (anche se non va bene); '' se manca, è scaduta o era per altro. */
    public function consuma(string $scopo): string
    {
        $s = $this->sessione->leggi(self::CHIAVE);
        $this->sessione->togli(self::CHIAVE);
        if (!is_array($s) || ($s['scopo'] ?? '') !== $scopo || (int) ($s['fino'] ?? 0) < $this->orologio->adesso()->getTimestamp()) {
            return '';
        }

        return (string) ($s['valore'] ?? '');
    }
}
