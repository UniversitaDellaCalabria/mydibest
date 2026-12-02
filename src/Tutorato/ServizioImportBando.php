<?php

declare(strict_types=1);

namespace App\Tutorato;

/**
 * Import dei vincitori di un bando dal Word del decreto di approvazione atti: legge la tabella dell'ART. 2, abbina ogni riga a un insegnamento
 * dell'anagrafe di Ateneo (codice, corso di laurea, docente titolare) e crea le lettere in bozza: UNA per vincitore, con una riga per insegnamento. Chi ha
 * già una lettera in bozza nel bando riceve lì i nuovi insegnamenti; se la sua lettera è già stata inviata se ne prepara una nuova. Mancano nel decreto
 * codice fiscale, email e genere dei vincitori: si completano nell'anteprima o dopo, nella lettera. Il docente titolare proposto si può cambiare.
 */
final class ServizioImportBando
{
    public function __construct(
        private ImportGraduatoria $parser,
        private AbbinamentoInsegnamenti $abbinamento,
        private IncaricoRepository $incarichi,
        private BandoRepository $bandi,
        private ServizioIncarichi $lettere
    ) {
    }

    /**
     * Legge il Word e prepara le righe per l'anteprima, con i candidati dell'anagrafe e il docente proposto. Le righe dello stesso vincitore (cognome e nome)
     * sono una di seguito all'altra: 'capogruppo' = indice della prima, 'nel_gruppo' = quante sono, 'nuovi' = quante non sono già in una lettera;
     * 'bozza' e 'inviata' = codice della lettera che il vincitore ha già nel bando ('' se non c'è).
     *
     * @return array{errore: string|null, righe: list<array<string, mixed>>, decreti: array<string, string>}
     */
    public function anteprima(int $bandoId, string $docx): array
    {
        $bando = $this->bandi->perId($bandoId);
        if (!$bando) {
            return ['errore' => 'Bando non trovato.', 'righe' => [], 'decreti' => []];
        }
        $l = $this->parser->leggi($docx);
        if ($l['errore'] !== null) {
            return ['errore' => $l['errore'], 'righe' => [], 'decreti' => []];
        }
        $anno = AbbinamentoInsegnamenti::annoDa((string) $bando['anno_accademico']);
        $gruppi = [];
        foreach ($l['righe'] as $n => $r) {
            $cand = $this->abbinamento->candidati($anno, (string) $r['corso'], (string) $r['insegnamento']);
            // il docente titolare di ogni candidato, per cambiarlo scegliendo un altro insegnamento
            foreach ($cand as $k => $c) {
                $cand[$k]['persona'] = $c['docente'] !== '' ? $this->abbinamento->docente($c['docente']) : null;
            }
            $scelto = $cand[0] ?? null;
            $doc = $scelto['persona'] ?? null;
            $ore = (float) ($r['ore'] ?? 0);
            $calcolato = $ore > 0 ? Compenso::lettera($ore) : null;
            $r += ['candidati' => $cand, 'insegnamento_id' => $scelto['id'] ?? 0, 'docente' => $doc, 'docente_testo' => $scelto['docente'] ?? '', 'compenso_calcolato' => $calcolato,
                'compenso_diverso' => $calcolato !== null && $r['compenso_decreto'] !== null && abs($calcolato - (float) $r['compenso_decreto']) > 0.01,
                'nome_scelto' => (string) ($scelto['nome'] ?? $r['insegnamento']), 'corso_scelto' => (string) ($scelto['cds_nome'] ?? $r['corso'])];
            $chiave = IncaricoRepository::chiaveVincitore((string) $r['cognome'], (string) $r['nome']);
            $gruppi[$chiave !== '' ? $chiave : "riga $n"][] = $r;
        }

        $righe = [];
        foreach ($gruppi as $gruppo) {
            [$cognome, $nome] = [(string) $gruppo[0]['cognome'], (string) $gruppo[0]['nome']];
            $codici = ['bozza' => '', 'inviata' => ''];
            foreach ($this->incarichi->lettereDelVincitore($bandoId, $cognome, $nome) as $i) {
                $tipo = $i['stato'] === 'bozza' ? 'bozza' : 'inviata';
                $codici[$tipo] = $codici[$tipo] ?: (string) $i['codice'];
            }
            $visti = [];
            foreach ($gruppo as $k => $r) {
                // già in una lettera, o scritto due volte nel decreto
                $gruppo[$k]['duplicato'] = IncaricoRepository::chiaveVincitore($cognome, $nome) !== ''
                    && (self::giaVisto($visti, $r['nome_scelto'], $r['corso_scelto']) || $this->incarichi->esisteNelBando($bandoId, $cognome, $nome, $r['nome_scelto'], $r['corso_scelto']));
                $visti[] = [$r['nome_scelto'], $r['corso_scelto']];
            }
            $comune = $codici + ['capogruppo' => count($righe), 'nel_gruppo' => count($gruppo), 'nuovi' => count(array_filter($gruppo, static fn (array $r): bool => !$r['duplicato']))];
            foreach ($gruppo as $r) {
                $righe[] = $r + $comune;
            }
        }

        return ['errore' => null, 'righe' => $righe, 'decreti' => $l['decreti']];
    }

    /**
     * Crea o completa le lettere in bozza dalle righe confermate (come arrivano dall'anteprima; 'stessa_di' = indice della riga che porta cognome, nome, genere,
     * codice fiscale ed email del vincitore). Ritorna quante lettere create, quante bozze di prima aggiornate, quanti insegnamenti saltati (già presenti) e gli errori.
     *
     * @param array<int|string, array<string, mixed>> $righe
     * @return array{creati: int, aggiornati: int, saltati: int, errori: list<string>, ids: list<int>}
     */
    public function importa(int $bandoId, array $righe): array
    {
        $out = ['creati' => 0, 'aggiornati' => 0, 'saltati' => 0, 'errori' => [], 'ids' => []];
        if (!$this->bandi->perId($bandoId)) {
            $out['errori'][] = 'Bando non trovato.';

            return $out;
        }
        // Prima si controllano le righe e si raccolgono per vincitore, poi si scrive una lettera per gruppo
        $codiciVisti = [];
        $gruppi = [];
        foreach ($righe as $n => $r) {
            if (empty($r['includi'])) {
                continue;
            }
            $etichetta = 'Riga ' . ((int) $n + 1);
            $capo = is_scalar($r['stessa_di'] ?? null) ? ($righe[(string) $r['stessa_di']] ?? null) : null;
            $vincitore = is_array($capo) ? $capo : $r;
            $ore = DatiLettera::numeroItaliano($r['ore'] ?? '');
            if ($ore === null || $ore <= 0) {
                $out['errori'][] = "$etichetta: indica le ore.";
                continue;
            }
            $cognome = mb_substr(trim((string) ($vincitore['cognome'] ?? '')), 0, 100);
            $nome = mb_substr(trim((string) ($vincitore['nome'] ?? '')), 0, 100);
            $ins = $this->abbinamento->insegnamento((int) ($r['insegnamento_id'] ?? 0));
            $nomeIns = $ins ? (string) $ins['nome'] . ((string) ($ins['partizione'] ?? '') !== '' ? ' (' . $ins['partizione'] . ')' : '') : mb_substr(trim((string) ($r['insegnamento'] ?? '')), 0, 255);
            $corso = $ins ? (string) $ins['cds_nome'] : mb_substr(trim((string) ($r['corso'] ?? '')), 0, 255);
            $codice = $ins ? (string) $ins['codice'] : '';
            if ($nomeIns === '') {
                $out['errori'][] = "$etichetta: manca l'insegnamento.";
                continue;
            }
            $chiave = IncaricoRepository::chiaveVincitore($cognome, $nome);
            if ($chiave !== '' && $this->incarichi->esisteNelBando($bandoId, $cognome, $nome, $nomeIns, $corso)) {
                ++$out['saltati'];
                continue;
            }
            // Codice fiscale: vuoto è ammesso (si completa dopo); altrimenti stesso formato dell'inserimento a mano, con gli spazi tolti PRIMA di contare i caratteri,
            // e mai lo stesso codice a due persone diverse (nel bando o in questo stesso import)
            $cfGrezzo = $vincitore['codice_fiscale'] ?? '';
            $cf = is_string($cfGrezzo) ? strtoupper((string) preg_replace('/\s+/u', '', $cfGrezzo)) : '?';
            if ($cf !== '' && !preg_match('/^[A-Z]{6}\d{2}[A-Z]\d{2}[A-Z]\d{3}[A-Z]$/', $cf)) {
                $out['errori'][] = "$etichetta: il codice fiscale non è valido (16 caratteri nel formato corretto; si può anche lasciare vuoto e completarlo dopo).";
                continue;
            }
            $persona = mb_strtolower($cognome . '|' . $nome);
            if ($cf !== '' && (($codiciVisti[$cf] ?? $persona) !== $persona || $this->incarichi->codiceFiscaleDiAltraPersona($bandoId, $cf, $cognome, $nome))) {
                $out['errori'][] = "$etichetta: il codice fiscale è già di un'altra persona in questo bando.";
                continue;
            }
            if ($cf !== '') {
                $codiciVisti[$cf] = $persona;
            }

            // Il gruppo del vincitore: stesso cognome e nome e codici fiscali che non si contraddicono. Senza cognome o nome la riga fa da sé
            $g = null;
            foreach ($gruppi as $k => $x) {
                if ($chiave !== '' && $x['chiave'] === $chiave && ($cf === '' || $x['cf'] === '' || $x['cf'] === $cf)) {
                    $g = $k;
                    break;
                }
            }
            if ($g === null) {
                $g = count($gruppi);
                $gruppi[$g] = ['chiave' => $chiave, 'etichetta' => $etichetta, 'cognome' => $cognome, 'nome' => $nome, 'genere' => ($vincitore['genere'] ?? 'M') === 'F' ? 'F' : 'M', 'cf' => '', 'email' => '', 'righe' => []];
            } elseif (self::giaVisto(array_map(static fn (array $x): array => [$x['insegnamento'], $x['corso_laurea']], $gruppi[$g]['righe']), $nomeIns, $corso)) {
                ++$out['saltati'];
                continue;
            }
            $email = strtolower(mb_substr(trim((string) ($vincitore['email'] ?? '')), 0, 255));
            $gruppi[$g]['cf'] = $gruppi[$g]['cf'] ?: $cf;
            $gruppi[$g]['email'] = $gruppi[$g]['email'] ?: (filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '');
            $attivita = 'Tutorato e attività didattico-integrative per l\'insegnamento di ' . $nomeIns . ($codice !== '' ? " (cod. $codice)" : '') . ($corso !== '' ? ' – Corso di laurea in ' . $corso : '');
            $gruppi[$g]['righe'][] = [
                'insegnamento_id' => $ins ? (int) $ins['id'] : null, 'insegnamento_codice' => $codice, 'insegnamento' => $nomeIns, 'corso_laurea' => $corso,
                'ambito' => mb_substr(trim((string) ($r['ambito'] ?? '')), 0, 150), 'attivita' => mb_substr($attivita, 0, 3000), 'ore' => $ore,
                'periodo' => mb_substr(trim((string) ($r['periodo'] ?? '')), 0, 255), 'compenso' => DatiLettera::numeroItaliano($r['compenso'] ?? '') ?? Compenso::lettera($ore),
                'data_inizio' => null, 'data_fine' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($r['data_fine'] ?? '')) ? (string) $r['data_fine'] : null,
                'docente' => ['persona_id' => trim((string) ($r['docente_persona_id'] ?? '')) ?: null, 'titolo' => '', 'nome' => mb_substr(trim((string) ($r['docente_nome'] ?? '')), 0, 100),
                    'cognome' => mb_substr(trim((string) ($r['docente_cognome'] ?? '')), 0, 100), 'email' => strtolower(mb_substr(trim((string) ($r['docente_email'] ?? '')), 0, 150)), 'cf' => ''],
            ];
        }

        foreach ($gruppi as $g) {
            $bozze = array_filter($this->incarichi->lettereDelVincitore($bandoId, $g['cognome'], $g['nome'], $g['cf']), static fn (array $i): bool => $i['stato'] === 'bozza');
            if ($bozze) {
                $this->aggiungiAllaBozza((int) reset($bozze)['id'], $g, $out);
            } else {
                $this->nuovaLettera($bandoId, $g, $out);
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $g gruppo di importa()
     * @param array{creati: int, aggiornati: int, saltati: int, errori: list<string>, ids: list<int>} $out
     */
    private function nuovaLettera(int $bandoId, array $g, array &$out): void
    {
        $righe = self::unDocentePerEmail($g['righe']);
        $p = $righe[0];
        $v = [$g['genere'], $g['cognome'], $g['nome'], '', null, '', '', '', $g['cf'], $g['email'], '', $p['attivita'], $p['ore'], $p['periodo'], $p['compenso'],
            $p['docente']['persona_id'], $p['docente']['nome'], $p['docente']['cognome'], $p['docente']['email'], '', null];
        $id = $this->incarichi->inserisci([$bandoId, 'TU-' . strtoupper(bin2hex(random_bytes(4))), ...$v], $righe);
        if ($id <= 0) {
            $out['errori'][] = $g['etichetta'] . ': salvataggio non riuscito.';

            return;
        }
        $this->lettere->evento($id, 'creata', 'Lettera preparata dall\'import della graduatoria' . (count($righe) > 1 ? ' (' . count($righe) . ' insegnamenti)' : ''));
        ++$out['creati'];
        $out['ids'][] = $id;
    }

    /**
     * @param array<string, mixed> $g gruppo di importa()
     * @param array{creati: int, aggiornati: int, saltati: int, errori: list<string>, ids: list<int>} $out
     */
    private function aggiungiAllaBozza(int $id, array $g, array &$out): void
    {
        $diPrima = array_map(static fn (array $r): array => $r + ['docente' => ['persona_id' => $r['docente_persona_id'], 'titolo' => $r['docente_titolo'], 'nome' => $r['docente_nome'],
            'cognome' => $r['docente_cognome'], 'email' => $r['docente_email'], 'cf' => $r['docente_cf']]], ServizioIncarichi::righeDellaLettera($this->incarichi->perId($id) ?? []));
        if (!$this->incarichi->riscriviRighe($id, self::unDocentePerEmail([...$diPrima, ...$g['righe']]), $g['cf'], $g['email'])) {
            $out['errori'][] = $g['etichetta'] . ': salvataggio non riuscito.';

            return;
        }
        $n = count($g['righe']);
        $this->lettere->evento($id, 'modificata', 'Import della graduatoria: ' . ($n === 1 ? 'aggiunto un insegnamento' : "aggiunti $n insegnamenti"));
        ++$out['aggiornati'];
    }

    /**
     * Come nel salvataggio a mano: righe con la stessa email del docente hanno lo stesso docente (il primo), che altrimenti firmerebbe due volte.
     *
     * @param list<array<string, mixed>> $righe
     * @return list<array<string, mixed>>
     */
    private static function unDocentePerEmail(array $righe): array
    {
        $perEmail = [];
        foreach ($righe as $n => $r) {
            $email = mb_strtolower((string) $r['docente']['email']);
            if ($email !== '') {
                $righe[$n]['docente'] = $perEmail[$email] ??= $r['docente'];
            }
        }

        return $righe;
    }

    /** @param list<array{0: string, 1: string}> $visti insegnamento e corso di laurea */
    private static function giaVisto(array $visti, string $insegnamento, string $corso): bool
    {
        foreach ($visti as [$i, $c]) {
            if (IncaricoRepository::stessoInsegnamento($insegnamento, $corso, $i, $c)) {
                return true;
            }
        }

        return false;
    }
}
