<?php

declare(strict_types=1);

namespace Unical\USign;

/** Per le prove: risponde con ciò che è stato messo in coda e ricorda le richieste ricevute. Non esce in rete. */
final class TrasportoFinto implements Trasporto
{
    /** @var list<array{metodo: string, url: string, intestazioni: list<string>, corpo: string|array<string, string|\CURLStringFile>|null}> */
    public array $richieste = [];

    /** @var list<RispostaHttp|\Throwable> */
    private array $coda = [];

    public function accoda(RispostaHttp|\Throwable $risposta): self
    {
        $this->coda[] = $risposta;

        return $this;
    }

    /** @param array<array-key, mixed>|string $corpo array da codificare in JSON, oppure il testo così com'è */
    public function accodaJson(array|string $corpo, int $stato = 200): self
    {
        $testo = is_string($corpo) ? $corpo : json_encode($corpo, JSON_THROW_ON_ERROR);

        return $this->accoda(new RispostaHttp($stato, $testo, ['content-type' => 'application/json']));
    }

    public function richiesta(
        string $metodo,
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] array $intestazioni = [],
        string|array|null $corpo = null,
    ): RispostaHttp {
        $this->richieste[] = ['metodo' => $metodo, 'url' => $url, 'intestazioni' => $intestazioni, 'corpo' => $corpo];
        $risposta = array_shift($this->coda);
        if ($risposta === null) {
            throw new \LogicException("TrasportoFinto: nessuna risposta in coda per $metodo.");
        }
        if ($risposta instanceof \Throwable) {
            throw $risposta;
        }

        return $risposta;
    }
}
