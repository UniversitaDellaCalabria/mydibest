<?php
// Le tappe di un incarico di tutorato visto dal tutor («A che punto sei»): le usano la tessera del cruscotto e la pagina il_mio_tutorato.php.
if (!function_exists('area_tappe_tutorato')) {
    /**
     * @param array<string, mixed> $mt  l'incarico (IncaricoRepository::delTutor)
     * @param bool $pagamenti  se i pagamenti passano dal portale (riquadro «Ufficio pagamenti del tutorato» acceso)
     * @return array{tappe: list<array{0: string, 1: bool, 2: string}>, prima: int|null, firmata: bool, azione: array{0: string, 1: string}|null}  azione = pulsante [etichetta, indirizzo] se la tappa corrente tocca al tutor
     */
    function area_tappe_tutorato($conn, array $mt, bool $pagamenti): array
    {
        $ps_t = (string) $mt['pagamento_stato'];
        $dst = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioDichiarazione::class)->stato((int) $mt['id']);
        $firmata_t = in_array($mt['stato'], ['firmata', 'protocollata'], true);
        // Chi interrompe l'accettazione riprende da qui: cosa gli manca della dichiarazione individuale (passo 2 dati e pagamento, passo 3 posizione contributiva)
        $dichiarazione_t = $mt['stato'] === 'inviata' && \App\Core\App::per($conn)->get(\App\Tutorato\ServizioDichiarazione::class)->richiesta() && !$dst['completa'];
        $mancano_t = !$dichiarazione_t ? '' : (!$dst['passo2'] ? 'ti mancano: dati personali e pagamento, posizione contributiva' : 'ti manca: posizione contributiva');
        $fine_t = in_array((string) $mt['fine_stato'], ['firmata', 'protocollata'], true);
        // Con più docenti: chi deve firmare adesso la lettera, chi ha già firmato la fine attività e se il registro è ancora aperto per qualcuno
        $docenti_t = \App\Core\App::per($conn)->get(\App\Tutorato\PartiIncaricoRepository::class)->docenti((int) $mt['id']);
        $piu_t = count($docenti_t) > 1;
        $nome_t = static fn (array $dc): string => trim($dc['titolo'] . ' ' . $dc['nome'] . ' ' . $dc['cognome']);
        $turno_t = $piu_t && $mt['stato'] === 'confermata' ? \App\Tutorato\ServizioIncarichi::docenteDiTurno($mt + ['docenti' => $docenti_t]) : null;
        $concluso_t = (string) $mt['fine_stato'] !== '';
        $firma_fine_t = $mt['fine_firmata_il'] ? date('d/m/Y', strtotime($mt['fine_firmata_il'])) : '';
        if ($piu_t && !$fine_t) {
            $concluso_t = array_filter($docenti_t, static fn (array $dc): bool => (string) $dc['fine_stato'] === '') === [];
            $mancano_f = array_filter($docenti_t, static fn (array $dc): bool => !in_array((string) $dc['fine_stato'], ['firmata', 'protocollata'], true));
            $firma_fine_t = (string) $mt['fine_stato'] === '' ? '' : 'firmate ' . (count($docenti_t) - count($mancano_f)) . ' di ' . count($docenti_t) . ', manca: ' . implode(', ', array_map($nome_t, $mancano_f));
        }
        $lettera_t = $mt['protocollo'] !== '' ? 'protocollo ' . $mt['protocollo'] : (in_array(\App\Tutorato\Vista\StatiIncarico::chiave($mt), ['da_inviare', 'in_titulus'], true) ? 'il Dipartimento sta firmando la lettera' : '');
        if ($turno_t !== null) {
            $lettera_t = 'Firma dei docenti, ' . (int) $turno_t['ordine'] . ' di ' . count($docenti_t) . ': tocca a ' . $nome_t($turno_t);
        }
        $tappe_t = [
            ['Incarico accettato' . ($dst['completa'] ? ' e dichiarazione individuale compilata' : ''), !in_array($mt['stato'], ['bozza', 'inviata', 'annullata'], true), $mt['confermata_il'] ? 'accettato il ' . date('d/m/Y', strtotime($mt['confermata_il'])) : $mancano_t],
            [$piu_t ? 'Lettera firmata dai docenti e dal Direttore' : 'Lettera firmata dal docente e dal Direttore', $firmata_t, $lettera_t],
            ['Registro delle presenze', $concluso_t || $fine_t, $mt['ore_approvate'] !== null ? \App\Tutorato\DatiLettera::oreTesto($mt['ore_approvate']) . ' ore approvate' : ''],
            [$piu_t ? 'Fine attività firmata dai docenti titolari' : 'Fine attività firmata dal docente titolare', $fine_t, $firma_fine_t],
            ['Validata dal referente e passata ai pagamenti', in_array($ps_t, ['in_ufficio', 'pagata'], true), $mt['pagamento_passato_il'] && in_array($ps_t, ['in_ufficio', 'pagata'], true) ? date('d/m/Y', strtotime($mt['pagamento_passato_il'])) : ''],
            ['Pagamento disposto', $ps_t === 'pagata', $ps_t === 'pagata' ? date('d/m/Y', strtotime($mt['pagamento_data'])) : 'ti avvisiamo con una email'],
        ];
        // Nell'iter per Uniticket i pagamenti non passano dal portale; lo stesso vale finché l'ufficio pagamenti è spento
        if ((string) ($mt['iter'] ?? 'portale') === 'uniticket' || !$pagamenti) {
            $tappe_t = array_slice($tappe_t, 0, 4);
        }
        $prima = null;
        foreach ($tappe_t as $k => $tp) {
            if (!$tp[1]) {
                $prima = $k;
                break;
            }
        }

        // Se la tappa corrente tocca al tutor, il pulsante che la porta a termine (le altre tappe aspettano il docente, il Direttore o l'ufficio)
        $azione = null;
        $token = (string) ($mt['token_studente'] ?? '');
        if ($prima === 0 && $mt['stato'] === 'inviata' && $token !== '') {
            $azione = !$dichiarazione_t
                ? ["Accetta l'incarico", 'incarico.php?t=' . urlencode($token)]
                : (!$dst['passo2']
                    ? ["Compila la dichiarazione e accetta l'incarico", 'dichiarazione_tutorato.php?t=' . urlencode($token) . '&passo=2']
                    : ["Completa la posizione contributiva e accetta l'incarico", 'dichiarazione_tutorato.php?t=' . urlencode($token) . '&passo=3']);
        } elseif ($prima === 2 && $firmata_t && !$concluso_t) {
            $finito = !empty($mt['data_fine']) && (string) $mt['data_fine'] < date('Y-m-d');
            $azione = [$finito ? 'Dichiara la fine delle attività' : 'Apri il registro delle attività', 'registro_tutorato.php?id=' . (int) $mt['id']];
        }

        return ['tappe' => $tappe_t, 'prima' => $prima, 'firmata' => $firmata_t, 'azione' => $azione];
    }
}
