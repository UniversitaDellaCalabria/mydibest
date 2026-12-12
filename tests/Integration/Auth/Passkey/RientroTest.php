<?php

declare(strict_types=1);

namespace Tests\Integration\Auth\Passkey;

use App\Auth\Passkey\Gettone;
use App\Auth\Passkey\ServizioPasskey;
use App\Auth\ScadenzaSessione;
use App\Auth\Saml\AccessoSso;
use Tests\Doppi\TelefonoFinto;

/** «Resta collegato su questo telefono»: attivazione, rientro e tutti i modi in cui il telefono smette di essere collegato. */
final class RientroTest extends RientroBase
{
    public function testLAttivazioneCreaPasskeyEGettoneDiDodiciMesi(): void
    {
        self::assertNull($this->attiva());

        $passkey = $this->db->riga('SELECT * FROM passkey');
        $riga = $this->db->riga('SELECT * FROM sessioni_ricordate');
        self::assertSame($this->telefono->credenzialeB64(), $passkey['credential_id']);
        self::assertSame($this->telefono->chiaveB64(), $passkey['chiave_pubblica']);
        self::assertSame(Gettone::impronta($this->cookie->valore), $riga['impronta'], 'nel database solo l\'impronta');
        self::assertStringNotContainsString($this->cookie->valore, implode('|', array_map('strval', $riga)));
        self::assertSame('2027-12-12 10:00:00', $riga['scade_il']);
        self::assertSame(strtotime('2027-12-12 10:00:00'), $this->cookie->scade);
        self::assertSame((int) $passkey['id'], (int) $riga['passkey_id']);
    }

    public function testSenzaPasskeyValidaNonNasceNessunGettone(): void
    {
        $opzioni = $this->servizio->opzioniCreazione($this->utente(1));
        $senzaSblocco = $this->telefono->registra($opzioni['challenge'], ['flag' => TelefonoFinto::PRESENTE | TelefonoFinto::CON_CREDENZIALE]);

        self::assertSame(ServizioPasskey::MESSAGGIO_NON_RIUSCITA, $this->servizio->attiva($this->utente(1), $senzaSblocco, self::IP, self::AGENTE));
        self::assertSame(ServizioPasskey::MESSAGGIO_NON_RIUSCITA, $this->servizio->attiva($this->utente(1), [], self::IP, self::AGENTE), 'annullata: niente risposta');
        self::assertSame(0, $this->quanti('sessioni_ricordate'));
        self::assertSame(0, $this->quanti('passkey'));
        self::assertSame('', $this->cookie->valore);
    }

    public function testLaSfidaDiUnaPersonaNonValePerUnAltra(): void
    {
        $opzioni = $this->servizio->opzioniCreazione($this->utente(1));

        self::assertNotNull($this->servizio->attiva($this->utente(2), $this->telefono->registra($opzioni['challenge']), self::IP, self::AGENTE));
        self::assertSame(0, $this->quanti('sessioni_ricordate'));
    }

    public function testIlRientroRidaLIdentitaRinnovaIlGettoneESiScriveNelRegistro(): void
    {
        $this->attiva();
        $primo = $this->cookie->valore;
        $this->sessioneFinita();
        $this->sessione->dati[ScadenzaSessione::DA_CHIUDERE] = true;
        $this->sessione->dati[ScadenzaSessione::CHIAVE] = 1;
        $this->servizi('2027-03-01 08:00:00');

        self::assertNull($this->rientra());

        self::assertSame(1, $this->sessione->dati['utente_id']);
        self::assertSame('Anna Rossi', $this->sessione->dati['utente_nome']);
        self::assertSame(4, $this->sessione->dati['utente_ruolo_id']);
        self::assertSame('1,6', $this->sessione->dati['utente_ruoli_secondari']);
        self::assertSame('passkey', $this->sessione->dati['auth_meta']['metodo'], 'non dice SPID né CIE');
        self::assertArrayNotHasKey(ScadenzaSessione::DA_CHIUDERE, $this->sessione->dati);
        self::assertArrayNotHasKey(ScadenzaSessione::CHIAVE, $this->sessione->dati, 'il conto delle 2 ore riparte');
        self::assertGreaterThan(0, $this->sessione->rigenerazioni);
        self::assertSame(1, $this->usciti, 'il cookie «uscito» si toglie');

        self::assertNotSame($primo, $this->cookie->valore);
        $riga = $this->db->riga('SELECT * FROM sessioni_ricordate');
        self::assertSame(1, $this->quanti('sessioni_ricordate'));
        self::assertSame(Gettone::impronta($this->cookie->valore), $riga['impronta']);
        self::assertSame('2027-12-12 10:00:00', $riga['scade_il'], 'la scadenza resta quella dell\'attivazione');
        self::assertSame('2027-03-01 08:00:00', $riga['ultimo_uso_il']);

        $log = $this->db->riga('SELECT * FROM log_accessi');
        self::assertSame(AccessoSso::TIPO_RIENTRO, $log['tipo']);
        self::assertSame(1, (int) $log['utente_id']);
        self::assertNotNull($this->db->valore('SELECT ultimo_accesso FROM utenti WHERE id = 1'));
    }

    public function testIlGettoneVecchioNonValePiu(): void
    {
        $this->attiva();
        $vecchio = $this->cookie->valore;
        $this->sessioneFinita();
        self::assertNull($this->rientra());

        $this->sessioneFinita();
        $this->cookie->valore = $vecchio; // una copia del cookie di prima

        self::assertNull($this->telefoni->questo());
        self::assertSame(ServizioPasskey::MESSAGGIO_SCOLLEGATO, $this->rientra());
        self::assertArrayNotHasKey('utente_id', $this->sessione->dati);
    }

    public function testDopoDodiciMesiNonSiRientra(): void
    {
        $this->attiva();
        $this->sessioneFinita();
        $this->servizi('2027-12-12 10:00:00');

        self::assertSame(ServizioPasskey::MESSAGGIO_SCOLLEGATO, $this->rientra());
        self::assertSame('', $this->cookie->valore);
        self::assertSame(0, $this->quanti('sessioni_ricordate'));
        self::assertSame(1, $this->quanti('passkey'), 'la passkey resta per la prossima attivazione');
    }

    public function testUnGettoneCancellatoDalDatabaseSpariceAncheDalTelefono(): void
    {
        $this->attiva();
        $this->sessioneFinita();
        $this->db->esegui('DELETE FROM sessioni_ricordate');

        self::assertNull($this->telefoni->questo());
        self::assertSame('', $this->cookie->valore);
    }

    public function testAccountDisattivatoNienteRientroEGettoneCancellato(): void
    {
        $this->attiva();
        $this->sessioneFinita();
        $this->db->esegui('UPDATE personale_ateneo SET attivo = 0');

        self::assertSame(ServizioPasskey::MESSAGGIO_SCOLLEGATO, $this->rientra());
        self::assertArrayNotHasKey('utente_id', $this->sessione->dati);
        self::assertSame(0, $this->quanti('sessioni_ricordate'));
        self::assertSame('', $this->cookie->valore);
        self::assertStringContainsString('non risulta più attivo', (string) $this->attiva(), 'e non si riattiva');
    }

    public function testAccountCancellatoNienteRientro(): void
    {
        $this->attiva(2);
        $this->sessioneFinita();
        $this->db->esegui('DELETE FROM utenti WHERE id = 2');

        self::assertSame(ServizioPasskey::MESSAGGIO_SCOLLEGATO, $this->rientra());
        self::assertSame(0, $this->quanti('sessioni_ricordate'));
    }

    public function testFirmaSbagliataOdAltraPasskeyNonFannoEntrare(): void
    {
        $this->attiva();
        $this->sessioneFinita();
        $cookie = $this->cookie->valore;

        self::assertSame(ServizioPasskey::MESSAGGIO_NON_RIUSCITA, $this->rientra(['rompiFirma' => true]));
        self::assertSame(ServizioPasskey::MESSAGGIO_NON_RIUSCITA, $this->rientra([], new TelefonoFinto()));
        self::assertSame(ServizioPasskey::MESSAGGIO_NON_RIUSCITA, $this->rientra(['origine' => 'https://esempio.org']));
        self::assertArrayNotHasKey('utente_id', $this->sessione->dati);
        self::assertSame($cookie, $this->cookie->valore, 'il gettone resta: si può riprovare');
        self::assertNull($this->rientra());
    }

    public function testLaStessaRispostaNonValeDueVolte(): void
    {
        $this->attiva();
        $this->sessioneFinita();
        $opzioni = $this->servizio->opzioniRientro();
        $risposta = $this->telefono->firma($opzioni['challenge']);
        $niente = static function (): void {
        };
        self::assertNull($this->servizio->rientra($risposta, self::IP, self::AGENTE, $niente));
        $this->sessioneFinita();

        self::assertSame(ServizioPasskey::MESSAGGIO_NON_RIUSCITA, $this->servizio->rientra($risposta, self::IP, self::AGENTE, $niente));
        self::assertArrayNotHasKey('utente_id', $this->sessione->dati);
    }

    public function testContatoreCheScendeSiRifiuta(): void
    {
        $this->telefono->contatore = 5;
        $this->attiva();
        $this->sessioneFinita();
        self::assertNull($this->rientra()); // 6
        $this->sessioneFinita();

        self::assertSame(ServizioPasskey::MESSAGGIO_NON_RIUSCITA, $this->rientra(['contatore' => 2]));
        self::assertArrayNotHasKey('utente_id', $this->sessione->dati);
        self::assertSame(6, (int) $this->db->valore('SELECT contatore FROM passkey'));
        self::assertStringContainsString('Contatore non salito (salvato 6, arrivato 2)', (string) file_get_contents($this->registro), 'scritto nel registro');
    }

    public function testDopoDieciFirmeSbagliateLIndirizzoAspetta(): void
    {
        $this->attiva();
        $this->sessioneFinita();
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(ServizioPasskey::MESSAGGIO_NON_RIUSCITA, $this->rientra(['rompiFirma' => true]));
        }

        self::assertSame(ServizioPasskey::MESSAGGIO_TROPPI, $this->rientra(), 'anche quella giusta, per un quarto d\'ora');
        self::assertArrayNotHasKey('utente_id', $this->sessione->dati);
    }

    public function testDopoVentiGettoniInventatiNonSiGuardaNemmeno(): void
    {
        $this->attiva();
        $buono = $this->cookie->valore;
        $this->sessioneFinita();
        for ($i = 0; $i < 20; ++$i) {
            $this->cookie->valore = Gettone::nuovo();
            self::assertNull($this->telefoni->questo());
        }
        $this->cookie->valore = $buono;

        self::assertNull($this->telefoni->questo());
        self::assertSame($buono, $this->cookie->valore, 'il cookie non si tocca');
        self::assertSame(1, $this->quanti('sessioni_ricordate'));
    }

    public function testEsciToglieIlGettoneDiQuestoTelefonoELaPasskeySiRiusa(): void
    {
        $this->attiva();
        $this->telefoni->esci();
        $this->sessioneFinita();

        self::assertSame('', $this->cookie->valore);
        self::assertSame(0, $this->quanti('sessioni_ricordate'));
        self::assertSame(1, $this->quanti('passkey'));

        // alla prossima attivazione create() direbbe «c'è già»: la pagina passa al riuso, con la stessa passkey
        $creazione = $this->servizio->opzioniCreazione($this->utente(1));
        self::assertSame($this->telefono->credenzialeB64(), $creazione['excludeCredentials'][0]['id']);
        $opzioni = $this->servizio->opzioniRiuso(1);
        self::assertNull($this->servizio->riusa($this->utente(1), $this->telefono->firma($opzioni['challenge']), self::IP, self::AGENTE));
        self::assertSame(1, $this->quanti('sessioni_ricordate'));
        self::assertSame(1, $this->quanti('passkey'));
        self::assertNotSame('', $this->cookie->valore);
    }

    public function testNonSiRiusaLaPasskeyDiUnAltro(): void
    {
        $this->attiva(1);
        $this->cookie->togliGettone();
        $this->attiva(2, $sua = new TelefonoFinto());
        $this->telefoni->esci();
        $opzioni = $this->servizio->opzioniRiuso(2);

        self::assertSame($sua->credenzialeB64(), $opzioni['allowCredentials'][0]['id']);
        self::assertSame(ServizioPasskey::MESSAGGIO_NON_RIUSCITA, $this->servizio->riusa($this->utente(2), $this->telefono->firma($opzioni['challenge']), self::IP, self::AGENTE));
        self::assertNull($this->servizio->opzioniRiuso(99));
    }

    public function testQuandoEntraUnAltraPersonaIlGettoneSparisce(): void
    {
        $this->attiva(1);
        $this->sessioneFinita();

        self::assertTrue($this->sso->rientra(2, self::IP, self::AGENTE)); // la stessa strada di un accesso: apre la sessione di Bruno

        self::assertSame('', $this->cookie->valore);
        self::assertSame(0, $this->quanti('sessioni_ricordate'));
    }

    public function testSeRientraLaStessaPersonaIlGettoneResta(): void
    {
        $this->attiva(1);
        $cookie = $this->cookie->valore;
        $this->cookie->dopo = true;
        $this->sessioneFinita();

        $this->telefoni->entrata(1);

        self::assertSame($cookie, $this->cookie->valore);
        self::assertSame(1, $this->quanti('sessioni_ricordate'));
        self::assertFalse($this->cookie->dopo, 'dopo un accesso la conferma si ripropone');
    }

    public function testDuranteEntraComeNonSiCreaNonSiUsaENonSiCancella(): void
    {
        $this->attiva(1);
        $cookie = $this->cookie->valore;
        $this->sessione->dati = ['utente_id' => 2, 'simula' => ['origine' => ['utente_id' => 1], 'fino' => time() + 600]];

        self::assertNull($this->telefoni->questo());
        self::assertStringContainsString('Entra come', (string) $this->attiva(2, new TelefonoFinto()));
        $this->telefoni->esci();
        $this->telefoni->entrata(2);
        self::assertFalse($this->telefoni->scollega(1, (int) $this->db->valore('SELECT id FROM sessioni_ricordate')));
        self::assertFalse($this->telefoni->scollegaTutti(1));

        self::assertSame($cookie, $this->cookie->valore);
        self::assertSame(1, $this->quanti('sessioni_ricordate'));
        self::assertSame(1, $this->quanti('passkey'));
    }

    public function testScollegaToglieGettoneEPasskeySoloTraIPropri(): void
    {
        $this->attiva(1);
        $primo = (int) $this->db->valore('SELECT id FROM sessioni_ricordate');
        $this->cookie->togliGettone();
        $this->attiva(1, new TelefonoFinto()); // un secondo telefono della stessa persona
        $elenco = $this->telefoni->elenco(1);

        self::assertCount(2, $elenco);
        self::assertSame('SM-F916B', $elenco[0]['modello']);
        self::assertSame([true], array_values(array_filter(array_column($elenco, 'questo'))), 'uno solo è questo');
        self::assertFalse($this->telefoni->scollega(2, $primo), 'non è suo');

        self::assertTrue($this->telefoni->scollega(1, $primo));
        self::assertNotSame('', $this->cookie->valore, 'questo telefono resta');
        self::assertSame(1, $this->quanti('sessioni_ricordate'));
        self::assertSame(1, $this->quanti('passkey'));

        self::assertTrue($this->telefoni->scollegaTutti(1));
        self::assertSame('', $this->cookie->valore);
        self::assertSame(0, $this->quanti('sessioni_ricordate'));
        self::assertSame(0, $this->quanti('passkey'));
    }

    public function testRiattivareLoStessoTelefonoNonAccumulaRighe(): void
    {
        $this->attiva();
        $this->attiva(1, new TelefonoFinto());

        self::assertSame(1, $this->quanti('sessioni_ricordate'), 'il gettone di prima di questo telefono sparisce');
    }
}
