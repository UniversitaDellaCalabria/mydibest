<?php

declare(strict_types=1);

namespace App\Risorse\LibreBooking;

/**
 * Il rapporto dell'importazione da LibreBooking: righe di testo in ordine, numeri (contatori per nome) e problemi (da guardare a mano).
 * Si stampa a schermo e si salva in cache/import_librebooking_<data>.txt.
 *
 * Con $anonimo (opzione --anonimo dello strumento) NESSUN nome e NESSUNA email entra nel rapporto: dove la riga parlerebbe di una persona resta solo il
 * conteggio. Serve per incollare il rapporto in una chat o in una revisione senza dati personali.
 */
final class Rapporto
{
    /** @var list<string> */
    private array $righe = [];

    /** @var array<string, int> */
    private array $numeri = [];

    /** @var array<string, list<string>> categoria => testi dei problemi */
    private array $problemi = [];

    /** @var array<string, array<string, true>> categoria => persone distinte (email) toccate: contate, mai stampate con --anonimo */
    private array $persone = [];

    public function __construct(private readonly bool $anonimo = false)
    {
    }

    public function anonimo(): bool
    {
        return $this->anonimo;
    }

    public function titolo(string $testo): void
    {
        $this->righe[] = '';
        $this->righe[] = '== ' . $testo . ' ==';
    }

    public function riga(string $testo): void
    {
        $this->righe[] = $testo;
    }

    /** Una riga che nomina una persona: sparisce con --anonimo. */
    public function rigaPersona(string $testo): void
    {
        if (!$this->anonimo) {
            $this->righe[] = $testo;
        }
    }

    public function conta(string $chiave, int $quanti = 1): void
    {
        $this->numeri[$chiave] = ($this->numeri[$chiave] ?? 0) + $quanti;
    }

    public function numero(string $chiave): int
    {
        return $this->numeri[$chiave] ?? 0;
    }

    /** @return array<string, int> */
    public function numeri(): array
    {
        return $this->numeri;
    }

    /** Un problema da guardare a mano. Il testo non deve nominare persone (per quelle c'è personaNonTrovata). */
    public function problema(string $categoria, string $testo): void
    {
        $this->problemi[$categoria][] = $testo;
    }

    /** Una persona (email) che compare in una categoria: si conta una volta sola e, senza --anonimo, si elenca con il suo nome. */
    public function persona(string $categoria, string $email, string $nome = ''): void
    {
        $chiave = strtolower(trim($email)) !== '' ? strtolower(trim($email)) : 'senza-email:' . $nome;
        if (!isset($this->persone[$categoria][$chiave])) {
            $this->persone[$categoria][$chiave] = true;
            if (!$this->anonimo) {
                $this->problemi[$categoria . ' (persone)'][] = trim($nome . ' <' . $email . '>');
            }
        }
    }

    public function nPersone(string $categoria): int
    {
        return count($this->persone[$categoria] ?? []);
    }

    /** @return array<string, list<string>> */
    public function problemi(): array
    {
        return $this->problemi;
    }

    public function nProblemi(): int
    {
        $n = 0;
        foreach ($this->problemi as $categoria => $testi) {
            if (!str_ends_with($categoria, '(persone)')) {
                $n += count($testi);
            }
        }

        return $n;
    }

    /** Il rapporto intero, pronto da stampare. */
    public function testo(): string
    {
        $out = $this->righe;
        if ($this->numeri !== []) {
            $out[] = '';
            $out[] = '== Numeri ==';
            ksort($this->numeri);
            foreach ($this->numeri as $chiave => $n) {
                $out[] = sprintf('%-52s %6d', $chiave, $n);
            }
        }
        $conPersone = array_keys($this->persone);
        if ($conPersone !== []) {
            $out[] = '';
            $out[] = '== Persone ==';
            foreach ($conPersone as $categoria) {
                $out[] = sprintf('%-52s %6d', $categoria, count($this->persone[$categoria]));
            }
        }
        $out[] = '';
        $out[] = '== Problemi da guardare ==';
        if ($this->problemi === []) {
            $out[] = 'Nessuno.';
        }
        foreach ($this->problemi as $categoria => $testi) {
            $out[] = '- ' . $categoria . ' (' . count($testi) . '):';
            foreach (array_slice($testi, 0, 60) as $t) {
                $out[] = '    · ' . $t;
            }
            if (count($testi) > 60) {
                $out[] = '    · … e altri ' . (count($testi) - 60);
            }
        }

        return implode("\n", $out) . "\n";
    }
}
