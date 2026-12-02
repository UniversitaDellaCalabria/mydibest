<?php

declare(strict_types=1);

namespace Tests\Integration\Tutorato;

use App\Core\Schema\Definizioni;
use App\Tutorato\ServizioImportBando;
use ZipArchive;

/** Import della graduatoria: una lettera per vincitore, con un insegnamento per riga (aggiunti alla bozza che c'è, lettera nuova se è già inviata, mai due volte). */
final class ImportGraduatoriaPiuInsegnamentiTest extends TutoratoBase
{
    private const BIO = 'Scienze e tecnologie biologiche';

    protected function tabelle(): array
    {
        $t = Definizioni::tabelle();

        return array_merge(parent::tabelle(), ['personale_ateneo' => $t['personale_ateneo'], 'personale_modifiche' => $t['personale_modifiche'], 'insegnamenti' => $t['insegnamenti']]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui('DELETE FROM personale_ateneo');
        $this->db->esegui("INSERT INTO personale_ateneo (id, cognome, nome, email, ruolo, struttura, gruppo, docente, attivo) VALUES
            ('m.rossi', 'Rossi', 'Mario', 'mario.rossi@unical.it', 'Professore', 'DiBEST', 'docenti', 1, 1),
            ('a.verdi', 'Verdi', 'Anna', 'anna.verdi@unical.it', 'Professoressa', 'DiBEST', 'docenti', 1, 1)");
        $this->db->esegui("INSERT INTO insegnamenti (id, codice, nome, cds_cod, cds_nome, anno_corso, anno_accademico, docente, docente_id, partizione, presente) VALUES
            (1, '270006', 'Chimica generale e inorganica', 'S01', 'Scienze e tecnologie biologiche', 1, 2025, 'ROSSI MARIO', 'x1', '', 1),
            (2, '270007', 'Chimica generale e inorganica', 'S02', 'Scienze geologiche', 1, 2025, 'VERDI ANNA', 'x2', '', 1),
            (3, '270020', 'Zoologia', 'S01', 'Scienze e tecnologie biologiche', 2, 2025, 'VERDI ANNA', 'x3', '', 1),
            (4, '270010', 'Chimica organica', 'S01', 'Scienze e tecnologie biologiche', 2, 2025, 'ROSSI MARIO', 'x4', '', 1)");
        $this->bando();
        $this->db->esegui("UPDATE tutorato_bandi SET anno_accademico = '2025/2026' WHERE id = 1");
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: string, 4: string}> $vincitori cognome, nome, corso di laurea, insegnamento, ore */
    private function docx(array $vincitori): string
    {
        $c = static fn (string $t): string => '<w:tc><w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($t, ENT_XML1) . '</w:t></w:r></w:p></w:tc>';
        $riga = static fn (array $celle): string => '<w:tr>' . implode('', array_map($c, $celle)) . '</w:tr>';
        $tabella = $riga(['COGNOME', 'NOME', 'CORSO DI LAUREA', 'INSEGNAMENTO', 'N. ORE', 'PERIODO', 'COMPENSO']);
        foreach ($vincitori as $v) {
            $tabella .= $riga([...$v, 'fino al 31/07/2026', '']);
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            . '<w:p><w:r><w:t>ART. 2 - Sono dichiarati vincitori</w:t></w:r></w:p><w:tbl>' . $tabella . '</w:tbl></w:body></w:document>';
        $tmp = tempnam(sys_get_temp_dir(), 'dx');
        $z = new ZipArchive();
        $z->open($tmp, ZipArchive::OVERWRITE);
        $z->addFromString('word/document.xml', $xml);
        $z->close();
        $b = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $b;
    }

    /**
     * Quello che il modulo dell'anteprima manda confermandola così com'è: i dati del vincitore solo sulla sua prima riga ($vincitore, per cognome), sulle altre
     * 'stessa_di'; le righe già presenti non sono spuntate.
     *
     * @param list<array<string, mixed>> $anteprima
     * @param array<string, array<string, string>> $vincitore
     * @return list<array<string, mixed>>
     */
    private function modulo(array $anteprima, array $vincitore = []): array
    {
        $post = [];
        foreach ($anteprima as $n => $r) {
            $post[$n] = ['includi' => $r['duplicato'] ? '' : '1', 'ambito' => $r['ambito'], 'corso' => $r['corso'], 'insegnamento' => $r['insegnamento'], 'insegnamento_id' => $r['insegnamento_id'],
                'ore' => (string) $r['ore'], 'periodo' => $r['periodo'], 'data_fine' => $r['data_fine'], 'compenso' => '', 'docente_persona_id' => $r['docente']['persona_id'] ?? '',
                'docente_nome' => $r['docente']['nome'] ?? '', 'docente_cognome' => $r['docente']['cognome'] ?? '', 'docente_email' => $r['docente']['email'] ?? ''];
            $post[$n] += $r['capogruppo'] === $n
                ? ($vincitore[$r['cognome']] ?? []) + ['cognome' => $r['cognome'], 'nome' => $r['nome'], 'genere' => 'M', 'codice_fiscale' => '', 'email' => '']
                : ['stessa_di' => (string) $r['capogruppo']];
        }

        return $post;
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, mixed>} anteprima ed esito dell'import confermato */
    private function importa(array $vincitori, array $dati = []): array
    {
        $sv = $this->servizio(ServizioImportBando::class);
        $a = $sv->anteprima(1, $this->docx($vincitori));
        $this->assertNull($a['errore']);

        return [$a['righe'], $sv->importa(1, $this->modulo($a['righe'], $dati))];
    }

    /** @return list<string> «insegnamento · cognome del docente» di ogni riga della lettera, nell'ordine */
    private function righe(array $lettera): array
    {
        $docenti = array_column($lettera['docenti'], 'cognome', 'id');

        return array_map(static fn (array $r): string => $r['insegnamento'] . ' · ' . $docenti[$r['docente_id']], $lettera['insegnamenti']);
    }

    private function quante(): int
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM tutorato_incarichi');
    }

    public function testStessoVincitoreSuDueRigheUnaLetteraConDueInsegnamentiEIDocentiGiusti(): void
    {
        [$a, $e] = $this->importa([
            ['Rossi', 'Giulia', self::BIO, 'Chimica generale e inorganica', '30'],
            ['Neri', 'Marco', 'Scienze geologiche', 'Chimica generale e inorganica', '15'],
            ['ROSSI', ' Giulia ', self::BIO, 'Zoologia', '10'],
        ], ['Rossi' => ['genere' => 'F', 'codice_fiscale' => 'rssglu00a41d086x', 'email' => 'Giulia@x.it']]);

        $this->assertSame(['Chimica generale e inorganica', 'Zoologia', 'Chimica generale e inorganica'], array_column($a, 'insegnamento'), 'nell\'anteprima le righe dello stesso vincitore sono di seguito');
        $this->assertSame([[0, 2, 2], [0, 2, 2], [2, 1, 1]], array_map(static fn (array $r): array => [$r['capogruppo'], $r['nel_gruppo'], $r['nuovi']], $a));
        $this->assertSame([2, 0, 0, []], [$e['creati'], $e['aggiornati'], $e['saltati'], $e['errori']]);

        $l = $this->lettera($e['ids'][0]);
        $this->assertSame(['bozza', 'Rossi', 'F', 'RSSGLU00A41D086X', 'giulia@x.it'], [$l['stato'], $l['cognome'], $l['genere'], $l['codice_fiscale'], $l['email']]);
        $this->assertSame(['Chimica generale e inorganica · Rossi', 'Zoologia · Verdi'], $this->righe($l));
        $this->assertSame(['m.rossi', 'a.verdi'], array_column($l['docenti'], 'persona_id'));
        $this->assertSame(['40.0', '806.45', 'Chimica generale e inorganica', 'm.rossi'], [$l['ore'], $l['compenso'], $l['insegnamento_docente'], $l['docente_persona_id']], 'riassunto: somme, prima riga, primo docente');
        $this->assertSame(['270006', '270020'], array_column($l['insegnamenti'], 'insegnamento_codice'));
        $this->assertStringContainsString('Zoologia (cod. 270020)', (string) $l['insegnamenti'][1]['attivita']);

        $this->assertSame(['Neri', ['Chimica generale e inorganica · Verdi']], [$this->lettera($e['ids'][1])['cognome'], $this->righe($this->lettera($e['ids'][1]))]);
    }

    public function testConUnaBozzaNelBandoLInsegnamentoSiAggiungeAQuella(): void
    {
        [, $primo] = $this->importa([['Rossi', 'Giulia', self::BIO, 'Chimica generale e inorganica', '30']]);
        $id = $primo['ids'][0];
        $codice = $this->lettera($id)['codice'];

        [$a, $e] = $this->importa([['Rossi', 'Giulia', self::BIO, 'Zoologia', '10']], ['Rossi' => ['codice_fiscale' => 'RSSGLU00A41D086X', 'email' => 'giulia@x.it']]);

        $this->assertSame([$codice, '', false], [$a[0]['bozza'], $a[0]['inviata'], $a[0]['duplicato']], 'l\'anteprima dice a quale bozza si aggiunge');
        $this->assertSame([0, 1, 0, [], []], [$e['creati'], $e['aggiornati'], $e['saltati'], $e['errori'], $e['ids']]);
        $this->assertSame(1, $this->quante());
        $l = $this->lettera($id);
        $this->assertSame(['Chimica generale e inorganica · Rossi', 'Zoologia · Verdi'], $this->righe($l));
        $this->assertSame(['bozza', $codice, '40.0', '806.45', 'RSSGLU00A41D086X', 'giulia@x.it'], [$l['stato'], $l['codice'], $l['ore'], $l['compenso'], $l['codice_fiscale'], $l['email']], 'i dati che mancavano si completano');
        $this->assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM tutorato_eventi WHERE incarico_id = ? AND tipo = 'modificata'", [$id]));

        // lo stesso docente della prima riga resta uno; l'email già scritta non si sovrascrive
        [, $e] = $this->importa([['Rossi', 'Giulia', self::BIO, 'Chimica organica', '5']], ['Rossi' => ['email' => 'altra@x.it']]);
        $this->assertSame(1, $e['aggiornati']);
        $l = $this->lettera($id);
        $this->assertSame(['Chimica generale e inorganica · Rossi', 'Zoologia · Verdi', 'Chimica organica · Rossi'], $this->righe($l));
        $this->assertSame(['Rossi', 'Verdi'], array_column($l['docenti'], 'cognome'));
        $this->assertSame('giulia@x.it', $l['email']);
    }

    public function testConLaLetteraGiaInviataSiPreparaUnaLetteraNuovaEAvvisa(): void
    {
        [, $primo] = $this->importa([['Rossi', 'Giulia', self::BIO, 'Chimica generale e inorganica', '30']]);
        $vecchia = $primo['ids'][0];
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'inviata' WHERE id = ?", [$vecchia]);

        [$a, $e] = $this->importa([['Rossi', 'Giulia', self::BIO, 'Zoologia', '10']]);

        $this->assertSame(['', $this->lettera($vecchia)['codice']], [$a[0]['bozza'], $a[0]['inviata']], 'l\'anteprima avvisa della lettera già inviata');
        $this->assertSame([1, 0, 0, []], [$e['creati'], $e['aggiornati'], $e['saltati'], $e['errori']]);
        $this->assertSame(['Chimica generale e inorganica · Rossi'], $this->righe($this->lettera($vecchia)), 'la lettera inviata non cambia');
        $n = $this->lettera($e['ids'][0]);
        $this->assertSame(['Zoologia · Verdi'], $this->righe($n));
        // con un insegnamento solo le colonne della lettera sono quelle di sempre
        $this->assertSame(['bozza', '10.0', '201.61', 'fino al 31/07/2026', 3, '270020', 'Zoologia', self::BIO, '2026-07-31', 'a.verdi', 'anna.verdi@unical.it', 'Prof.'],
            [$n['stato'], $n['ore'], $n['compenso'], $n['periodo'], (int) $n['insegnamento_id'], $n['insegnamento_codice'], $n['insegnamento_docente'], $n['corso_laurea'], $n['data_fine'],
             $n['docente_persona_id'], $n['docente_email'], $n['docente_titolo']]);
    }

    public function testUnInsegnamentoGiaInUnaLetteraNonSiReimporta(): void
    {
        $due = [['Rossi', 'Giulia', self::BIO, 'Chimica generale e inorganica', '30'], ['Rossi', 'Giulia', self::BIO, 'Zoologia', '10']];
        [, $primo] = $this->importa($due);
        $id = $primo['ids'][0];

        // anche la seconda riga, che nelle colonne della lettera non c'è
        [$a] = $this->importa($due);
        $this->assertSame([true, true], array_column($a, 'duplicato'));
        $sv = $this->servizio(ServizioImportBando::class);
        $tutte = $this->modulo($a);
        foreach ($tutte as $n => $r) {
            $tutte[$n]['includi'] = '1'; // spuntate a mano lo stesso
        }
        $e = $sv->importa(1, $tutte);
        $this->assertSame([0, 0, 2, []], [$e['creati'], $e['aggiornati'], $e['saltati'], $e['errori']]);
        $this->assertSame(1, $this->quante());
        $this->assertCount(2, $this->lettera($id)['insegnamenti']);

        // lo stesso nome in un altro corso di laurea è un altro insegnamento; scritto due volte nel decreto entra una volta sola
        $geo = ['Rossi', 'Giulia', 'Scienze geologiche', 'Chimica generale e inorganica', '15'];
        [$a, $e] = $this->importa([$geo, $geo]);
        $this->assertSame([false, true], array_column($a, 'duplicato'));
        $this->assertSame([0, 1, 0], [$e['creati'], $e['aggiornati'], $e['saltati']]);
        $this->assertSame(['Chimica generale e inorganica · Rossi', 'Zoologia · Verdi', 'Chimica generale e inorganica · Verdi'], $this->righe($this->lettera($id)));
        $e = $sv->importa(1, [['includi' => '1', 'cognome' => 'Bruno', 'nome' => 'Ada', 'insegnamento' => 'Botanica', 'ore' => '5'], ['includi' => '1', 'stessa_di' => '0', 'insegnamento' => 'Botanica', 'ore' => '5']]);
        $this->assertSame([1, 1], [$e['creati'], $e['saltati']]);
    }
}
