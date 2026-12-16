<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Sistema\ContaUso;
use Throwable;

/**
 * Riceve da assets/js/uso.js un'apertura di pagina o un clic e li conta (App\Sistema\ContaUso). Risponde sempre 204 senza corpo, anche quando scarta
 * o qualcosa va storto: il conteggio non deve mai dare fastidio a chi naviga.
 */
final class PaginaContaUso implements Pagina
{
    public function __construct(private readonly ContaUso $conta)
    {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        try {
            $this->conta->conta($r);
        } catch (Throwable $e) {
            error_log('[ContaUso] ' . $e::class . ': ' . $e->getMessage());
        }

        return Risposta::vuota();
    }
}
