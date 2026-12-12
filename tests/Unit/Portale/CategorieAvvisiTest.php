<?php

declare(strict_types=1);

namespace Tests\Unit\Portale;

use App\Email\CatalogoEmail;
use App\Portale\CategorieAvvisi;
use PHPUnit\Framework\TestCase;

/** Ogni email del catalogo ha una categoria di notifica, oppure è esclusa: un modello nuovo senza categoria fa diventare rosso questo test. */
final class CategorieAvvisiTest extends TestCase
{
    public function testOgniModelloHaUnaCategoriaOEEscluso(): void
    {
        $senza = [];
        foreach (array_keys(CatalogoEmail::modelli()) as $chiave) {
            $categoria = CategorieAvvisi::di($chiave);
            if ($categoria === null && !CategorieAvvisi::esclusa($chiave)) {
                $senza[] = $chiave;
            } elseif ($categoria !== null) {
                self::assertArrayHasKey($categoria, CategorieAvvisi::CATEGORIE, $chiave);
            }
        }
        self::assertSame([], $senza, 'Modelli di email senza categoria: aggiungili in App\Portale\CategorieAvvisi (MODELLI o ESCLUSI)');
    }

    public function testCambiDiEmailCodiciEConfermaRestanoSoloEmail(): void
    {
        foreach (['profilo_codice_email', 'profilo_email_cambiata', 'avvisi_conferma_iscrizione', 'evento_codice_accesso', 'risorsa_password'] as $chiave) {
            self::assertTrue(CategorieAvvisi::esclusa($chiave), $chiave);
            self::assertNull(CategorieAvvisi::di($chiave), $chiave);
        }
        self::assertSame(CategorieAvvisi::EVENTI, CategorieAvvisi::di('avvisi_nuovi_eventi'));
    }

    public function testSosEAssistenzaAvvisanoDaSeETranneLaChiusuraDelSos(): void
    {
        foreach (array_keys(CatalogoEmail::modelli()) as $chiave) {
            $daSe = (str_starts_with($chiave, 'sos_') && $chiave !== 'sos_chiusa') || str_starts_with($chiave, 'assistenza_');
            self::assertSame($daSe, CategorieAvvisi::gestitaDaSe($chiave), $chiave);
        }
    }

    public function testSeLOggettoHaUnNomeIlTitoloEGenerico(): void
    {
        $controllati = 0;
        foreach (CatalogoEmail::modelli() as $chiave => $m) {
            $categoria = CategorieAvvisi::di($chiave);
            // i segnaposto del catalogo che portano il nome di una persona: un modello nuovo che ne usa uno va aggiunto a CategorieAvvisi::CON_NOMI
            if ($categoria === null || !preg_match('/\{\{(tutor_cn|studente_cn|autore_nome|autore|persona|chi|operatore|nome)\}\}|\{NOME\}/', $m['oggetto'])) {
                continue;
            }
            $controllati++;
            self::assertSame('MyDiBEST · ' . CategorieAvvisi::CATEGORIE[$categoria]['etichetta'], CategorieAvvisi::titolo($chiave, $categoria, $m['oggetto']), $chiave);
        }
        self::assertGreaterThan(20, $controllati);
        foreach (['pratica_ricevuta', 'tutorato_attivita_completate', 'verbale_firmato', 'risorsa_diario_gestori', 'sistema_backup'] as $chiave) {
            self::assertStringStartsWith('MyDiBEST · ', CategorieAvvisi::titolo($chiave, (string) CategorieAvvisi::di($chiave), 'Oggetto'), $chiave);
        }
        self::assertSame('Prenotazione approvata: Aula 1', CategorieAvvisi::titolo('evento_approvata', CategorieAvvisi::EVENTI, 'Prenotazione approvata: Aula 1'));
    }

    public function testLaProvaNonSiSpegneENonEUnaCategoriaDelProfilo(): void
    {
        self::assertFalse(CategorieAvvisi::siPuoSpegnere(CategorieAvvisi::PROVA));
        self::assertArrayNotHasKey(CategorieAvvisi::PROVA, CategorieAvvisi::CATEGORIE);
    }

    public function testSosEAssistenzaNonSiSpengonoIlRestoSi(): void
    {
        foreach (CategorieAvvisi::CATEGORIE as $nome => $c) {
            self::assertSame(!in_array($nome, ['sos', 'assistenza'], true), CategorieAvvisi::siPuoSpegnere($nome), $nome);
            self::assertNotSame('', $c['etichetta']);
            self::assertStringNotContainsString('{', $c['frase'], 'la frase è fissa: niente dati della persona');
        }
        self::assertFalse(CategorieAvvisi::siPuoSpegnere('categoria-che-non-esiste'));
    }
}
