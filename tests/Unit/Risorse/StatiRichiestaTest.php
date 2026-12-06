<?php

declare(strict_types=1);

namespace Tests\Unit\Risorse;

use App\Risorse\StatiRichiesta;
use PHPUnit\Framework\TestCase;

/**
 * La tabella degli stati delle richieste ai laboratori a campioni (StatiRichiesta): ogni transizione permessa, quelle vietate per ruolo e per stato,
 * gli stati finali da cui non si esce, e le azioni che i pulsanti della scheda mostrano a chi guarda.
 */
final class StatiRichiestaTest extends TestCase
{
    private const REF = StatiRichiesta::REFERENTE;
    private const RICH = StatiRichiesta::RICHIEDENTE;

    /** @return array<string, array{0: string, 1: string, 2: string, 3: ?string}> azione => [stato di partenza, ruolo, azione, stato di arrivo] */
    public static function transizioniPermesse(): array
    {
        return [
            'prendi in carico' => ['inviata', self::REF, 'prendi_in_carico', 'presa_in_carico'],
            'inizia' => ['presa_in_carico', self::REF, 'inizia', 'in_lavorazione'],
            'pronta' => ['in_lavorazione', self::REF, 'pronta', 'pronta'],
            'chiude il referente' => ['pronta', self::REF, 'chiudi', 'chiusa'],
            'chiude il richiedente' => ['pronta', self::RICH, 'chiudi', 'chiusa'],
            'stima da presa in carico' => ['presa_in_carico', self::REF, 'aggiorna_stima', null],
            'stima in lavorazione' => ['in_lavorazione', self::REF, 'aggiorna_stima', null],
            'respinge da inviata' => ['inviata', self::REF, 'respingi', 'respinta'],
            'respinge da presa in carico' => ['presa_in_carico', self::REF, 'respingi', 'respinta'],
            'annulla da inviata' => ['inviata', self::RICH, 'annulla', 'annullata'],
            'annulla da presa in carico' => ['presa_in_carico', self::RICH, 'annulla', 'annullata'],
        ];
    }

    /** @dataProvider transizioniPermesse */
    public function testOgniTransizionePermessa(string $da, string $ruolo, string $azione, ?string $verso): void
    {
        self::assertTrue(StatiRichiesta::puo($da, $azione, $ruolo));
        self::assertSame($verso, StatiRichiesta::verso($azione));
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function transizioniVietate(): array
    {
        return [
            'il richiedente non prende in carico' => ['inviata', self::RICH, 'prendi_in_carico'],
            'il richiedente non respinge' => ['inviata', self::RICH, 'respingi'],
            'il referente non annulla per conto di chi ha chiesto' => ['inviata', self::REF, 'annulla'],
            'non si inizia senza la presa in carico' => ['inviata', self::REF, 'inizia'],
            'non si prende in carico due volte' => ['presa_in_carico', self::REF, 'prendi_in_carico'],
            'non si segna pronta una presa in carico' => ['presa_in_carico', self::REF, 'pronta'],
            'non si chiude prima che sia pronta' => ['in_lavorazione', self::RICH, 'chiudi'],
            'in lavorazione non si annulla' => ['in_lavorazione', self::RICH, 'annulla'],
            'in lavorazione non si respinge' => ['in_lavorazione', self::REF, 'respingi'],
            'pronta non si annulla' => ['pronta', self::RICH, 'annulla'],
            'la stima non cambia da inviata' => ['inviata', self::REF, 'aggiorna_stima'],
            'la stima non cambia da pronta' => ['pronta', self::REF, 'aggiorna_stima'],
            'un ruolo sconosciuto non può niente' => ['inviata', 'ospite', 'prendi_in_carico'],
            'un\'azione sconosciuta non esiste' => ['inviata', self::REF, 'cancella'],
        ];
    }

    /** @dataProvider transizioniVietate */
    public function testOgniTransizioneVietata(string $da, string $ruolo, string $azione): void
    {
        self::assertFalse(StatiRichiesta::puo($da, $azione, $ruolo));
    }

    public function testDaChiusaRespintaEAnnullataNonSiEsce(): void
    {
        foreach (StatiRichiesta::FINALI as $stato) {
            self::assertTrue(StatiRichiesta::eFinale($stato));
            self::assertFalse(StatiRichiesta::siPuoScrivere($stato), "$stato: niente messaggi");
            foreach ([self::REF, self::RICH] as $ruolo) {
                foreach (array_keys(StatiRichiesta::AZIONI) as $azione) {
                    self::assertFalse(StatiRichiesta::puo($stato, $azione, $ruolo), "$stato / $ruolo / $azione");
                }
            }
            self::assertSame([], StatiRichiesta::azioniPer($stato, [self::REF, self::RICH]));
        }
        foreach (['inviata', 'presa_in_carico', 'in_lavorazione', 'pronta'] as $stato) {
            self::assertFalse(StatiRichiesta::eFinale($stato));
            self::assertTrue(StatiRichiesta::siPuoScrivere($stato));
        }
    }

    public function testLeAzioniDeiPulsantiDipendonoDaStatoERuolo(): void
    {
        self::assertSame(['prendi_in_carico', 'respingi'], StatiRichiesta::azioniPer('inviata', [self::REF]));
        self::assertSame(['annulla'], StatiRichiesta::azioniPer('inviata', [self::RICH]));
        self::assertSame(['prendi_in_carico', 'respingi', 'annulla'], StatiRichiesta::azioniPer('inviata', [self::REF, self::RICH]), 'chi è tutti e due vede tutto, senza doppioni');
        self::assertSame(['chiudi'], StatiRichiesta::azioniPer('pronta', [self::RICH]));
        self::assertSame(['inizia', 'aggiorna_stima', 'respingi'], StatiRichiesta::azioniPer('presa_in_carico', [self::REF]));
        self::assertSame([], StatiRichiesta::azioniPer('inviata', []));
    }

    public function testEtichetteColoriEDomandeDelleAzioni(): void
    {
        foreach (array_keys(StatiRichiesta::STATI) as $stato) {
            self::assertNotSame('', StatiRichiesta::etichetta($stato));
            self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', StatiRichiesta::colore($stato));
            self::assertNotSame('', StatiRichiesta::classeBadge($stato));
        }
        self::assertSame('Presa in carico', StatiRichiesta::etichetta('presa_in_carico'));
        self::assertSame('boh', StatiRichiesta::etichetta('boh'), 'uno stato sconosciuto si mostra com\'è');
        self::assertTrue(StatiRichiesta::chiedeLaData('prendi_in_carico'));
        self::assertTrue(StatiRichiesta::chiedeLaData('aggiorna_stima'));
        self::assertFalse(StatiRichiesta::chiedeLaData('inizia'));
        self::assertTrue(StatiRichiesta::chiedeIlMotivo('respingi'));
        self::assertFalse(StatiRichiesta::chiedeIlMotivo('annulla'));
    }

    public function testOgniAzioneHaUnPulsanteEUnaPartenzaValida(): void
    {
        foreach (StatiRichiesta::AZIONI as $azione => [$da, $verso, $ruoli, $testo]) {
            self::assertNotSame('', $testo, $azione);
            self::assertNotSame([], $ruoli, $azione);
            foreach ($da as $stato) {
                self::assertArrayHasKey($stato, StatiRichiesta::STATI, "$azione parte da uno stato che c'è");
                self::assertFalse(StatiRichiesta::eFinale($stato), "$azione non parte da uno stato finale");
            }
            self::assertTrue($verso === null || isset(StatiRichiesta::STATI[$verso]), "$azione arriva a uno stato che c'è");
        }
    }
}
