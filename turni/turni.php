<?php
session_start();
if (!isset($_SESSION['utente'])) {
    header("Location: index.php");
    exit;
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

require_once 'config.php';

function is_uuid($v) {
    return is_string($v) && (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v);
}

$ultimo_errore_turni = '';

function supabase_turni_request($endpoint, $method = 'GET', $data = null) {
    global $ultimo_errore_turni;
    $ultimo_errore_turni = '';

    $url = SUPABASE_URL . '/rest/v1/' . $endpoint;
    $ch = curl_init($url);

    $headers = [
        'apikey: ' . SUPABASE_KEY,
        'Authorization: Bearer ' . SUPABASE_KEY,
        'Content-Type: application/json',
        'Accept-Profile: public',
        'Content-Profile: public'
    ];

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }
        $headers[] = 'Prefer: return=representation';
    } elseif ($method === 'PATCH') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }
        $headers[] = 'Prefer: return=representation';
    } elseif ($method === 'DELETE') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        $headers[] = 'Prefer: return=representation';
    }

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($error) {
        $ultimo_errore_turni = "cURL: " . $error;
        error_log("Errore cURL Supabase: " . $error);
        return $method === 'GET' ? [] : false;
    }

    if ($httpCode >= 200 && $httpCode < 300) {
        if ($response === '' || $response === null) {
            return [];
        }
        $decoded = json_decode($response, true);
        return is_array($decoded) ? $decoded : [];
    }

    $ultimo_errore_turni = "HTTP {$httpCode} - " . $response;
    error_log("Errore HTTP Supabase [{$httpCode}]: " . $response);
    return $method === 'GET' ? [] : false;
}

function call_python_engine_genera($payload = []) {
    $url = 'https://blood-protur.onrender.com/genera-turni';

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Accept: application/json'
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($error) {
        return ['success' => false, 'error' => "Errore cURL: " . $error];
    }

    $decoded = json_decode($response, true);

    if ($httpCode >= 200 && $httpCode < 300) {
        return is_array($decoded) ? $decoded : ['success' => true, 'response' => $response];
    }

    return [
        'success' => false,
        'error' => "HTTP Code: $httpCode",
        'response' => $response,
        'raw_output' => $response
    ];
}

$utente_id = $_SESSION['utente_id'] ?? $_SESSION['utente']['id'] ?? null;
$org_id_utente = $_SESSION['organizzazione_id'] ?? $_SESSION['utente']['organizzazione_id'] ?? null;
$reparto_id_utente = $_SESSION['reparto_id'] ?? $_SESSION['utente']['reparto_id'] ?? null;

$ruolo_raw = trim($_SESSION['ruolo'] ?? $_SESSION['utente']['ruolo'] ?? '');
$ruolo_lower = strtolower(str_replace([' ', '-'], '_', $ruolo_raw));

$is_super_admin = $_SESSION['is_super_admin'] ?? $_SESSION['utente']['is_super_admin'] ?? false;
if (!$is_super_admin && in_array($ruolo_lower, ['super_admin', 'admin', 'superadmin'])) {
    $is_super_admin = true;
}

$is_capo_personale = in_array($ruolo_lower, ['capo_personale', 'capopersonale']);
$is_coordinatore = ($ruolo_lower === 'coordinatore');

if (empty($utente_id)) {
    header("Location: index.php");
    exit;
}

if (empty($org_id_utente) || empty($reparto_id_utente)) {
    $resUCorr = supabase_turni_request("staging_utenti?id=eq." . rawurlencode($utente_id) . "&select=organizzazione_id,reparto_id");
    if (!empty($resUCorr) && is_array($resUCorr)) {
        if (empty($org_id_utente)) {
            $org_id_utente = $resUCorr[0]['organizzazione_id'] ?? null;
        }
        if (empty($reparto_id_utente)) {
            $reparto_id_utente = $resUCorr[0]['reparto_id'] ?? null;
        }
    }
}

$reparti_disponibili = [];
$urlReparti = "reparti?select=id,nome_reparto,organizzazione_id&order=nome_reparto.asc";
if ($is_capo_personale && !empty($org_id_utente)) {
    $urlReparti = "reparti?organizzazione_id=eq." . rawurlencode($org_id_utente) . "&select=id,nome_reparto,organizzazione_id&order=nome_reparto.asc";
}
$resReparti = supabase_turni_request($urlReparti);
if (is_array($resReparti) && !isset($resReparti['error'])) {
    $reparti_disponibili = $resReparti;
}

$reparto_selezionato = '';
if ($is_super_admin || $is_capo_personale) {
    if (isset($_GET['reparto_id']) && is_uuid($_GET['reparto_id'])) {
        $reparto_selezionato = $_GET['reparto_id'];
    }
} else {
    $reparto_selezionato = $reparto_id_utente;
}

$filtro_ruolo = isset($_GET['filtro_ruolo']) ? trim($_GET['filtro_ruolo']) : '';
$filtro_squadra = isset($_GET['filtro_squadra']) ? trim($_GET['filtro_squadra']) : '';

$nome_reparto_selezionato = ($is_super_admin || ($is_capo_personale && $reparto_selezionato === '')) ? "Tutti i Reparti della Struttura" : "Reparto non assegnato";
$nome_struttura_corrente = "Azienda Sanitaria / Struttura";

if (!empty($org_id_utente)) {
    $res_org_filtered = supabase_turni_request("organizzazioni?id=eq." . rawurlencode($org_id_utente) . "&select=nome_struttura");
    if (!empty($res_org_filtered) && is_array($res_org_filtered)) {
        $nome_struttura_corrente = $res_org_filtered[0]['nome_struttura'] ?? $res_org_filtered[0]['NOME_STRUTTURA'] ?? 'Azienda Sanitaria';
    }
}

if ($reparto_selezionato !== '') {
    foreach ($reparti_disponibili as $rep) {
        if ((string)$rep['id'] === (string)$reparto_selezionato) {
            $nome_reparto_selezionato = $rep['nome_reparto'] ?? $rep['nome'] ?? 'Reparto';
            break;
        }
    }
}

$messaggio = $_SESSION['flash_messaggio'] ?? '';
$tipo_alert = $_SESSION['flash_tipo'] ?? '';
unset($_SESSION['flash_messaggio'], $_SESSION['flash_tipo']);

$queryTipologie = "tipologie_turno?select=*";
$tipologieTurni = supabase_turni_request($queryTipologie);

if (!is_array($tipologieTurni) || empty($tipologieTurni)) {
    $tipologieTurni = [
        ['id' => '1', 'nome_turno' => 'Mattina', 'codice_breve' => 'M', 'colore' => '#0d6efd', 'orario_inizio' => '07:00:00', 'orario_fine' => '14:00:00'],
        ['id' => '2', 'nome_turno' => 'Pomeriggio', 'codice_breve' => 'P', 'colore' => '#ffc107', 'orario_inizio' => '14:00:00', 'orario_fine' => '21:00:00'],
        ['id' => '3', 'nome_turno' => 'Notte', 'codice_breve' => 'N', 'colore' => '#6610f2', 'orario_inizio' => '21:00:00', 'orario_fine' => '07:00:00'],
        ['id' => '4', 'nome_turno' => 'Smonto', 'codice_breve' => 'S', 'colore' => '#fd7e14', 'orario_inizio' => '07:00:00', 'orario_fine' => '14:00:00'],
        ['id' => '5', 'nome_turno' => 'Riposo', 'codice_breve' => 'R', 'colore' => '#198754', 'orario_inizio' => '00:00:00', 'orario_fine' => '23:59:59'],
        ['id' => '6', 'nome_turno' => 'Ferie', 'codice_breve' => 'F', 'colore' => '#20c997', 'orario_inizio' => '00:00:00', 'orario_fine' => '23:59:59'],
        ['id' => '7', 'nome_turno' => 'Straordinario Mattina', 'codice_breve' => 'STP', 'colore' => '#0dcaf0', 'orario_inizio' => '07:00:00', 'orario_fine' => '14:00:00'],
        ['id' => '8', 'nome_turno' => 'Straordinario Pomeriggio', 'codice_breve' => 'STM', 'colore' => '#ffc107', 'orario_inizio' => '14:00:00', 'orario_fine' => '21:00:00'],
        ['id' => '9', 'nome_turno' => 'Reperibilità Diurno Mattina', 'codice_breve' => 'RDM', 'colore' => '#20c997', 'orario_inizio' => '07:00:00', 'orario_fine' => '14:00:00'],
        ['id' => '10', 'nome_turno' => 'Reperibilità Diurno Pomeriggio', 'codice_breve' => 'RDP', 'colore' => '#d63384', 'orario_inizio' => '14:00:00', 'orario_fine' => '21:00:00'],
        ['id' => '11', 'nome_turno' => 'Reperibilità Notte', 'codice_breve' => 'RN', 'colore' => '#6f42c1', 'orario_inizio' => '07:00:00', 'orario_fine' => '14:00:00'],
        ['id' => '12', 'nome_turno' => 'Cambio Turno', 'codice_breve' => 'CT', 'colore' => '#0dcaf0', 'orario_inizio' => '08:00:00', 'orario_fine' => '14:00:00']
    ];
}

$mappaColoriTurni = [];
$mappaOrariTurni = [];
$validCodiciTurno = [];
foreach ($tipologieTurni as $t) {
    $codice = strtoupper(trim($t['codice_breve'] ?? ''));
    $coloreHex = $t['colore'] ?? $t['colore_hex'] ?? $t['color'] ?? '#6c757d';
    if (!empty($codice)) {
        $mappaColoriTurni[$codice] = $coloreHex;
        $validCodiciTurno[] = $codice;
        $mappaOrariTurni[$codice] = [
            'inizio' => $t['orario_inizio'] ?? $t['ora_inizio'] ?? '08:00:00',
            'fine' => $t['orario_fine'] ?? $t['ora_fine'] ?? '14:00:00'
        ];
    }
}
if (!isset($mappaColoriTurni['F'])) {
    $mappaColoriTurni['F'] = '#20c997';
    $validCodiciTurno[] = 'F';
}
if (!isset($mappaColoriTurni['CT'])) {
    $mappaColoriTurni['CT'] = '#0dcaf0';
    $validCodiciTurno[] = 'CT';
    $mappaOrariTurni['CT'] = ['inizio' => '08:00:00', 'fine' => '14:00:00'];
}

function verificaVincoliTurno($utente_id, $data_str, $nuovo_codice, $turno_escludere_id = null) {
    $inizioGiorno = $data_str . ' 00:00:00';
    $fineGiorno = $data_str . ' 23:59:59';
    $urlGiorno = "pianificazione?utente_id=eq." . rawurlencode($utente_id) . "&data_inizio=gte." . urlencode($inizioGiorno) . "&data_inizio=lte." . urlencode($fineGiorno) . "&select=*";

    $turniGiorno = supabase_turni_request($urlGiorno);
    if (!is_array($turniGiorno)) {
        $turniGiorno = [];
    }

    if (!empty($turno_escludere_id)) {
        $turniGiorno = array_filter($turniGiorno, function($t) use ($turno_escludere_id) {
            return (string)$t['id'] !== (string)$turno_escludere_id;
        });
    }

    $nuovoCodiceUpper = strtoupper(trim($nuovo_codice));
    $turniEsistentiCodici = [];

    foreach ($turniGiorno as $tg) {
        $tipoEsistente = strtoupper(trim($tg['tipo_evento'] ?? ''));
        if ($tipoEsistente !== '') {
            $turniEsistentiCodici[] = $tipoEsistente;
        }
    }

    if (!empty($turniEsistentiCodici)) {
        if (in_array($nuovoCodiceUpper, ['RDM', 'RDP'], true)) {
            if (count($turniEsistentiCodici) >= 2) {
                return "ATTENZIONE: Raggiunto il limite massimo di turni assegnabili in questa giornata.";
            }
            if (in_array($nuovoCodiceUpper, $turniEsistentiCodici, true)) {
                return "ATTENZIONE: Il turno ({$nuovoCodiceUpper}) è già presente in questa giornata.";
            }
            $altroCodice = ($nuovoCodiceUpper === 'RDM') ? 'RDP' : 'RDM';
            if (in_array($altroCodice, $turniEsistentiCodici, true)) {
                return "ATTENZIONE: È già presente il turno ({$altroCodice}) in questa giornata. L'abbinamento con ({$nuovoCodiceUpper}) non è consentito dalle regole di reparto.";
            }
            return true;
        }

        if (count($turniEsistentiCodici) === 1) {
            $esistente = $turniEsistentiCodici[0];
            $consentito = false;

            if ($esistente === 'M' && $nuovoCodiceUpper === 'P') {
                $consentito = true;
            } elseif ($esistente === 'P' && $nuovoCodiceUpper === 'M') {
                $consentito = true;
            } elseif ($esistente === 'M' && $nuovoCodiceUpper === 'STP') {
                $consentito = true;
            } elseif ($esistente === 'STP' && $nuovoCodiceUpper === 'M') {
                $consentito = true;
            } elseif ($esistente === 'P' && $nuovoCodiceUpper === 'STM') {
                $consentito = true;
            } elseif ($esistente === 'STM' && $nuovoCodiceUpper === 'P') {
                $consentito = true;
            } elseif ($esistente === 'P' && $nuovoCodiceUpper === 'RDM') {
                $consentito = true;
            } elseif ($esistente === 'RDM' && $nuovoCodiceUpper === 'P') {
                $consentito = true;
            } elseif ($esistente === 'M' && $nuovoCodiceUpper === 'RDP') {
                $consentito = true;
            } elseif ($esistente === 'RDP' && $nuovoCodiceUpper === 'M') {
                $consentito = true;
            } elseif ($esistente === 'S' && $nuovoCodiceUpper === 'RN') {
                $consentito = true;
            } elseif ($esistente === 'RN' && $nuovoCodiceUpper === 'S') {
                $consentito = true;
            }

            if (!$consentito) {
                return "ATTENZIONE: È già presente un turno ({$esistente}) in questa giornata. L'abbinamento con ({$nuovoCodiceUpper}) non è consentito dalle regole di reparto.";
            }
        } else {
            return "ATTENZIONE: Raggiunto il limite massimo di turni assegnabili in questa giornata.";
        }
    }

    return true;
}

$mappaUtenti = [];

if ($is_super_admin) {
    $urlUtenti = "staging_utenti?select=id,nome,ruolo,qualifica,organizzazione_id,reparto_id,squadra&order=squadra.asc,nome.asc";
    if ($reparto_selezionato !== '') {
        $urlUtenti = "staging_utenti?reparto_id=eq." . rawurlencode($reparto_selezionato) . "&select=id,nome,ruolo,qualifica,organizzazione_id,reparto_id,squadra&order=squadra.asc,nome.asc";
    }
} elseif ($is_capo_personale) {
    if (!empty($org_id_utente)) {
        if ($reparto_selezionato !== '') {
            $urlUtenti = "staging_utenti?organizzazione_id=eq." . rawurlencode($org_id_utente) . "&reparto_id=eq." . rawurlencode($reparto_selezionato) . "&select=id,nome,ruolo,qualifica,organizzazione_id,reparto_id,squadra&order=squadra.asc,nome.asc";
        } else {
            $urlUtenti = "staging_utenti?organizzazione_id=eq." . rawurlencode($org_id_utente) . "&select=id,nome,ruolo,qualifica,organizzazione_id,reparto_id,squadra&order=squadra.asc,nome.asc";
        }
    } else {
        $urlUtenti = "";
    }
} else {
    if (!empty($reparto_id_utente)) {
        $urlUtenti = "staging_utenti?reparto_id=eq." . rawurlencode($reparto_id_utente) . "&select=id,nome,ruolo,qualifica,organizzazione_id,reparto_id,squadra&order=squadra.asc,nome.asc";
    } else {
        $urlUtenti = "";
    }
}

if (!empty($urlUtenti)) {
    $resCollab = supabase_turni_request($urlUtenti);
    if (is_array($resCollab) && !isset($resCollab['error'])) {
        foreach ($resCollab as $c) {
            $rC_low = strtolower(str_replace([' ', '-'], '_', $c['ruolo'] ?? ''));
            if (in_array($rC_low, ['super_admin', 'admin', 'superadmin', 'capo_personale', 'capopersonale'])) {
                continue;
            }
            $sqRaw = trim($c['squadra'] ?? '');
            $c['squadra'] = ($sqRaw === '') ? 'Senza Squadra' : $sqRaw;
            $mappaUtenti[$c['id']] = $c;
        }
    }
}

$listaCollaboratori = array_values($mappaUtenti);

$ruoliDisponibili = [];
$squadreDisponibili = [];
foreach ($listaCollaboratori as $c) {
    $rText = trim($c['ruolo'] ?? $c['qualifica'] ?? '');
    if (!empty($rText) && !in_array($rText, $ruoliDisponibili)) {
        $ruoliDisponibili[] = $rText;
    }
    $sText = trim($c['squadra'] ?? '');
    if (!empty($sText) && !in_array($sText, $squadreDisponibili)) {
        $squadreDisponibili[] = $sText;
    }
}
sort($ruoliDisponibili);
sort($squadreDisponibili);

if (!empty($filtro_ruolo)) {
    $listaCollaboratori = array_filter($listaCollaboratori, function($c) use ($filtro_ruolo) {
        $rC = trim($c['ruolo'] ?? $c['qualifica'] ?? '');
        return strcasecmp($rC, $filtro_ruolo) === 0;
    });
    $listaCollaboratori = array_values($listaCollaboratori);
}

if (!empty($filtro_squadra)) {
    $listaCollaboratori = array_filter($listaCollaboratori, function($c) use ($filtro_squadra) {
        $sC = trim($c['squadra'] ?? '');
        return strcasecmp($sC, $filtro_squadra) === 0;
    });
    $listaCollaboratori = array_values($listaCollaboratori);
}

usort($listaCollaboratori, function($a, $b) {
    $sqA = trim($a['squadra'] ?? 'Senza Squadra');
    $sqB = trim($b['squadra'] ?? 'Senza Squadra');

    if ($sqA !== $sqB) {
        return strcasecmp($sqA, $sqB);
    }

    return strcasecmp($a['nome'] ?? '', $b['nome'] ?? '');
});

$mappaUtentiOrdinata = [];
$idsUtentiReparto = [];
foreach ($listaCollaboratori as $collab) {
    $mappaUtentiOrdinata[$collab['id']] = $collab;
    $idsUtentiReparto[] = $collab['id'];
}
$mappaUtenti = $mappaUtentiOrdinata;

$mese_selezionato = isset($_GET['mese']) ? max(1, min(12, intval($_GET['mese']))) : intval(date('m'));
$anno_selezionato = isset($_GET['anno']) ? max(2024, min(2030, intval($_GET['anno']))) : intval(date('Y'));
$giorni_nel_mese = cal_days_in_month(CAL_GREGORIAN, $mese_selezionato, $anno_selezionato);
$primo_giorno_tab = sprintf('%04d-%02d-01', $anno_selezionato, $mese_selezionato);
$ultimo_giorno_tab = sprintf('%04d-%02d-%d', $anno_selezionato, $mese_selezionato, $giorni_nel_mese);
$timestampPrimoGiornoProssimo = mktime(0, 0, 0, $mese_selezionato + 1, 1, $anno_selezionato);
$primo_giorno_prossimo_tab = date('Y-m-d', $timestampPrimoGiornoProssimo);

$redirectQueryTurni = http_build_query([
    'mese' => $mese_selezionato,
    'anno' => $anno_selezionato,
    'reparto_id' => $reparto_selezionato,
    'filtro_ruolo' => $filtro_ruolo,
    'filtro_squadra' => $filtro_squadra
]);

$cicloTurniBase = ['M', 'P', 'N', 'S', 'R'];
$codiciAssenzaFerie = ['F', 'FERIE', '104', 'PE', 'PER', 'PERMESSO', 'FOR', 'CORSO'];

function èSquadraTurnistaValida($nomeSquadra) {
    $s = trim((string)$nomeSquadra);
    if ($s === '' || strcasecmp($s, 'Senza Squadra') === 0 || strcasecmp($s, 'Mattinieri') === 0) {
        return false;
    }
    return true;
}

function isOperatoreOSS($operatore) {
    $testoRuolo = strtolower(trim(($operatore['ruolo'] ?? '') . ' ' . ($operatore['qualifica'] ?? '')));
    if ($testoRuolo === '') {
        return false;
    }
    if (preg_match('/\boss\b/i', $testoRuolo)) {
        return true;
    }
    if (strpos($testoRuolo, 'socio sanitario') !== false || strpos($testoRuolo, 'operatore socio') !== false) {
        return true;
    }
    return false;
}

function isOperatoreInfermiere($operatore) {
    if (isOperatoreOSS($operatore)) {
        return false;
    }
    $testoRuolo = strtolower(trim(($operatore['ruolo'] ?? '') . ' ' . ($operatore['qualifica'] ?? '')));
    if ($testoRuolo === '') {
        return false;
    }
    if (strpos($testoRuolo, 'infermier') !== false || preg_match('/\binf\b/i', $testoRuolo) || preg_match('/\bcps\b/i', $testoRuolo)) {
        return true;
    }
    return false;
}

/**
 * Calcola l'indice di ciclo (0..4 in M,P,N,S,R) allineato al calendario continuo.
 * Le ferie/assenze NON fanno avanzare né saltare il conteggio del ciclo:
 * un turno M/P/N in un giorno g fissa il ciclo, e i giorni successivi (anche dopo ferie)
 * proseguono esattamente come se i giorni di ferie fossero scorsi nel calendario.
 */
function calcolaIndiceGiorno1Ciclo($eventiOperatoreMese, $giorniNelMese, $cicloTurniBase, $codiciAssenzaFerie) {
    $cntCiclo = count($cicloTurniBase);
    for ($g = 1; $g <= $giorniNelMese; $g++) {
        $evG = $eventiOperatoreMese[$g] ?? [];
        foreach ($evG as $evItem) {
            $fonte = $evItem['fonte'] ?? '';
            $codItem = strtoupper(trim($evItem['tipo_evento'] ?? ''));
            if ($fonte === 'assenze' || in_array($codItem, $codiciAssenzaFerie, true)) {
                continue;
            }
            if (in_array($codItem, $cicloTurniBase, true)) {
                $idxPartenza = array_search($codItem, $cicloTurniBase, true);
                return ($idxPartenza - (($g - 1) % $cntCiclo) + $cntCiclo) % $cntCiclo;
            }
        }
    }
    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf_token = $_POST['csrf'] ?? '';
    if (!hash_equals($_SESSION['csrf'], $csrf_token)) {
        http_response_code(419);
        exit('Token CSRF non valido.');
    }

    if (!($is_coordinatore || $is_super_admin || $is_capo_personale)) {
        http_response_code(403);
        exit('Accesso non autorizzato.');
    }

    $azione = $_POST['azione'] ?? '';
    $nota_input = trim($_POST['nota_turno'] ?? '');

    if ($azione === 'crea_turno_squadre_turnisti') {
        $turniAttuali = [];
        $assenzeAttuali = [];

        if (!empty($idsUtentiReparto)) {
            $idsEsc = implode(',', array_map('rawurlencode', $idsUtentiReparto));
            $qTurni = "pianificazione?select=id,utente_id,data_inizio,tipo_evento&data_inizio=gte." . $primo_giorno_tab . "&data_inizio=lt." . $primo_giorno_prossimo_tab . "&utente_id=in.($idsEsc)";
            $resT = supabase_turni_request($qTurni);
            if (is_array($resT)) {
                foreach ($resT as $rt) {
                    $uIdT = $rt['utente_id'];
                    $gNumT = intval(date('d', strtotime($rt['data_inizio'])));
                    $turniAttuali[$uIdT][$gNumT][] = [
                        'id' => $rt['id'],
                        'tipo_evento' => strtoupper(trim($rt['tipo_evento'] ?? '')),
                        'fonte' => 'pianificazione'
                    ];
                }
            }

            $qAss = "assenze?select=id,utente_id,data_inizio,data_fine,tipo_evento,tipo_assenza&data_inizio=lte." . $ultimo_giorno_tab . "&data_fine=gte." . $primo_giorno_tab . "&utente_id=in.($idsEsc)";
            $resA = supabase_turni_request($qAss);
            if (is_array($resA)) {
                foreach ($resA as $ra) {
                    $uIdA = $ra['utente_id'];
                    $codA = strtoupper(trim($ra['tipo_evento'] ?? $ra['tipo_assenza'] ?? 'F'));
                    $dIniA = max($primo_giorno_tab, substr($ra['data_inizio'], 0, 10));
                    $dFinA = min($ultimo_giorno_tab, substr($ra['data_fine'] ?? $ra['data_inizio'], 0, 10));
                    $tsCur = strtotime($dIniA);
                    $tsEnd = strtotime($dFinA);
                    while ($tsCur <= $tsEnd) {
                        $gA = intval(date('d', $tsCur));
                        $assenzeAttuali[$uIdA][$gA] = $codA;
                        $tsCur = strtotime('+1 day', $tsCur);
                    }
                }
            }
        }

        $squadreGruppi = [];
        foreach ($listaCollaboratori as $collab) {
            $sqName = trim($collab['squadra'] ?? 'Senza Squadra');
            if (!èSquadraTurnistaValida($sqName)) {
                continue;
            }
            $squadreGruppi[$sqName][] = $collab;
        }

        $turniInseritiCount = 0;
        $squadreElaborate = 0;
        $cntCiclo = count($cicloTurniBase);

        foreach ($squadreGruppi as $sqName => $membriSquadra) {
            if (empty($membriSquadra)) {
                continue;
            }

            // Determina l'indice di ciclo della squadra dal primo operatore con un turno base (M,P,N,S,R)
            $idxGiorno1Squadra = null;
            foreach ($membriSquadra as $membroChk) {
                $idxChk = calcolaIndiceGiorno1Ciclo($turniAttuali[$membroChk['id']] ?? [], $giorni_nel_mese, $cicloTurniBase, $codiciAssenzaFerie);
                if ($idxChk !== null) {
                    $idxGiorno1Squadra = $idxChk;
                    break;
                }
            }

            if ($idxGiorno1Squadra === null) {
                continue;
            }

            $squadreElaborate++;

            for ($g = 1; $g <= $giorni_nel_mese; $g++) {
                $idxTurnoG = ($idxGiorno1Squadra + ($g - 1)) % $cntCiclo;
                $codTurnoG = $cicloTurniBase[$idxTurnoG];
                $dataCellStr = sprintf('%04d-%02d-%02d', $anno_selezionato, $mese_selezionato, $g);

                foreach ($membriSquadra as $membro) {
                    $uIdM = $membro['id'];
                    $esistentiG = $turniAttuali[$uIdM][$g] ?? [];

                    // Se il giorno ha già un evento/assenza/ferie, NON sovrascrive ma il ciclo continua normalmente
                    $haAssenzaG = isset($assenzeAttuali[$uIdM][$g]);
                    $haFerieOEvento = !empty($esistentiG);
                    foreach ($esistentiG as $eg) {
                        $cEg = strtoupper(trim($eg['tipo_evento'] ?? ''));
                        if (in_array($cEg, $codiciAssenzaFerie, true)) {
                            $haFerieOEvento = true;
                        }
                    }

                    if ($haAssenzaG || $haFerieOEvento) {
                        continue;
                    }

                    $repIdM = $membro['reparto_id'] ?? $reparto_id_utente;
                    $orgIdM = $membro['organizzazione_id'] ?? $org_id_utente;

                    $datiPost = [
                        'organizzazione_id' => !empty($orgIdM) ? $orgIdM : null,
                        'reparto_id' => !empty($repIdM) ? $repIdM : null,
                        'utente_id' => $uIdM,
                        'data_inizio' => $dataCellStr . ' 00:00:00+00',
                        'data_fine' => $dataCellStr . ' 23:59:59+00',
                        'tipo_evento' => $codTurnoG,
                        'stato' => 'Approvato',
                        'note' => 'Ciclo automatico squadra ' . $sqName
                    ];

                    $resInsert = supabase_turni_request("pianificazione", 'POST', $datiPost);
                    if ($resInsert !== false) {
                        $turniInseritiCount++;
                    }
                }
            }
        }

        if ($squadreElaborate > 0) {
            $_SESSION['flash_messaggio'] = "Ciclo generato su {$squadreElaborate} squadre turniste ({$turniInseritiCount} turni inseriti). Ferie/assenze non alterano la sequenza.";
            $_SESSION['flash_tipo'] = "success";
        } else {
            $_SESSION['flash_messaggio'] = "Nessun primo turno del ciclo (M, P, N, S, R) trovato nelle squadre turniste per avviare la sequenza.";
            $_SESSION['flash_tipo'] = "warning";
        }

        header("Location: turni.php?" . $redirectQueryTurni);
        exit;
    }

    if ($azione === 'cancella_turni_tranne_ferie') {
        if (!empty($idsUtentiReparto)) {
            $idsEsc = implode(',', array_map('rawurlencode', $idsUtentiReparto));
            $protetti = '(F,FERIE,104,PE,PER,PERMESSO,FOR,CORSO)';
            $queryDel = "pianificazione?utente_id=in.($idsEsc)&data_inizio=gte.$primo_giorno_tab&data_inizio=lt.$primo_giorno_prossimo_tab&tipo_evento=not.in.$protetti";
            supabase_turni_request($queryDel, 'DELETE');

            $_SESSION['flash_messaggio'] = "Pulizia completata con successo (Ferie e permessi protetti).";
            $_SESSION['flash_tipo'] = "success";
        }
        header("Location: turni.php?" . $redirectQueryTurni);
        exit;
    }

    if ($azione === 'cancella_turni_singolo_operatore') {
        $utente_target_id = trim($_POST['utente_target_id'] ?? '');
        if (is_uuid($utente_target_id) && in_array($utente_target_id, $idsUtentiReparto)) {
            $protetti = '(F,FERIE,104,PE,PER,PERMESSO,FOR,CORSO)';
            $queryDelOp = "pianificazione?utente_id=eq." . rawurlencode($utente_target_id) . "&data_inizio=gte.$primo_giorno_tab&data_inizio=lt.$primo_giorno_prossimo_tab&tipo_evento=not.in.$protetti";
            supabase_turni_request($queryDelOp, 'DELETE');

            $_SESSION['flash_messaggio'] = "Mese pulito con successo per l'operatore selezionato.";
            $_SESSION['flash_tipo'] = "success";
        } else {
            $_SESSION['flash_messaggio'] = "Operatore non valido o non autorizzato.";
            $_SESSION['flash_tipo'] = "danger";
        }
        header("Location: turni.php?" . $redirectQueryTurni);
        exit;
    }

    if ($azione === 'cancella_turno_cella') {
        $turno_id = trim($_POST['turno_id'] ?? '');
        if (is_uuid($turno_id)) {
            $res = supabase_turni_request("pianificazione?id=eq." . rawurlencode($turno_id), 'DELETE');
            if ($res !== false && count($res) > 0) {
                $_SESSION['flash_messaggio'] = "Turno cancellato con successo!";
                $_SESSION['flash_tipo'] = "success";
            } elseif ($res !== false) {
                $_SESSION['flash_messaggio'] = "Nessun turno trovato con ID specificato (potrebbe essere già stato eliminato).";
                $_SESSION['flash_tipo'] = "warning";
            } else {
                $_SESSION['flash_messaggio'] = "Errore durante la cancellazione del turno. (" . $ultimo_errore_turni . ")";
                $_SESSION['flash_tipo'] = "danger";
            }
        } else {
            $_SESSION['flash_messaggio'] = "ID turno non valido.";
            $_SESSION['flash_tipo'] = "danger";
        }
        header("Location: turni.php?" . $redirectQueryTurni);
        exit;
    }

    if ($azione === 'aggiungi_turno_cella') {
        $utente_cell = trim($_POST['utente_id'] ?? '');
        $data_cell = trim($_POST['data'] ?? '');
        $nuovo_valore = strtoupper(trim($_POST['valore'] ?? ''));

        if (is_uuid($utente_cell) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data_cell) && in_array($nuovo_valore, $validCodiciTurno)) {
            $checkVincoli = verificaVincoliTurno($utente_cell, $data_cell, $nuovo_valore);
            if ($checkVincoli === true) {
                $repIdAssegnato = $mappaUtenti[$utente_cell]['reparto_id'] ?? $reparto_id_utente;
                $orgIdAssegnato = $mappaUtenti[$utente_cell]['organizzazione_id'] ?? $org_id_utente;

                $datiPost = [
                    'organizzazione_id' => !empty($orgIdAssegnato) ? $orgIdAssegnato : null,
                    'reparto_id' => !empty($repIdAssegnato) ? $repIdAssegnato : null,
                    'utente_id' => $utente_cell,
                    'data_inizio' => $data_cell . ' 00:00:00+00',
                    'data_fine' => $data_cell . ' 23:59:59+00',
                    'tipo_evento' => $nuovo_valore,
                    'stato' => 'Approvato',
                    'note' => !empty($nota_input) ? $nota_input : 'Aggiunta turno da modale tabellone'
                ];
                $res = supabase_turni_request("pianificazione", 'POST', $datiPost);
                if ($res !== false) {
                    $_SESSION['flash_messaggio'] = "Turno aggiunto con successo!";
                    $_SESSION['flash_tipo'] = "success";
                } else {
                    $_SESSION['flash_messaggio'] = "Errore durante l'inserimento del turno nel database. (" . $ultimo_errore_turni . ")";
                    $_SESSION['flash_tipo'] = "danger";
                }
            } else {
                $_SESSION['flash_messaggio'] = $checkVincoli;
                $_SESSION['flash_tipo'] = "danger";
            }
        } else {
            $_SESSION['flash_messaggio'] = "Dati non validi per l'inserimento.";
            $_SESSION['flash_tipo'] = "danger";
        }
        header("Location: turni.php?" . $redirectQueryTurni);
        exit;
    }

    if ($azione === 'modifica_turno_cella') {
        $turno_id = trim($_POST['turno_id'] ?? '');
        $utente_cell = trim($_POST['utente_id'] ?? '');
        $data_cell = trim($_POST['data'] ?? '');
        $nuovo_valore = strtoupper(trim($_POST['valore'] ?? ''));
        $nuovo_stato = trim($_POST['stato'] ?? 'Approvato');

        if (is_uuid($turno_id) && is_uuid($utente_cell) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data_cell) && in_array($nuovo_valore, $validCodiciTurno)) {
            $checkVincoli = verificaVincoliTurno($utente_cell, $data_cell, $nuovo_valore, $turno_id);
            if ($checkVincoli === true) {
                $datiPatch = [
                    'tipo_evento' => $nuovo_valore,
                    'stato' => in_array($nuovo_stato, ['Approvato', 'In attesa', 'Rifiutato']) ? $nuovo_stato : 'Approvato',
                    'note' => !empty($nota_input) ? $nota_input : 'Modificato da modale tabellone'
                ];
                $res = supabase_turni_request("pianificazione?id=eq." . rawurlencode($turno_id), 'PATCH', $datiPatch);
                if ($res !== false && count($res) > 0) {
                    $_SESSION['flash_messaggio'] = "Turno aggiornato con successo!";
                    $_SESSION['flash_tipo'] = "success";
                } elseif ($res !== false) {
                    $_SESSION['flash_messaggio'] = "Nessun record aggiornato su Supabase per questo turno.";
                    $_SESSION['flash_tipo'] = "warning";
                } else {
                    $_SESSION['flash_messaggio'] = "Errore durante la modifica del turno. (" . $ultimo_errore_turni . ")";
                    $_SESSION['flash_tipo'] = "danger";
                }
            } else {
                $_SESSION['flash_messaggio'] = $checkVincoli;
                $_SESSION['flash_tipo'] = "danger";
            }
        } else {
            $_SESSION['flash_messaggio'] = "Dati non validi per la modifica.";
            $_SESSION['flash_tipo'] = "danger";
        }
        header("Location: turni.php?" . $redirectQueryTurni);
        exit;
    }

    if ($azione === 'assegna_turno') {
        $collaboratore_selezionato = trim($_POST['collaboratore_id'] ?? '');
        $tipologia_turno_id = strtoupper(trim($_POST['tipologia_turno_id'] ?? ''));
        $data_inizio = trim($_POST['data_inizio'] ?? '');
        $note = trim($_POST['note'] ?? '');

        if (is_uuid($collaboratore_selezionato) && in_array($collaboratore_selezionato, $idsUtentiReparto) && in_array($tipologia_turno_id, $validCodiciTurno) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data_inizio)) {
            $checkVincoli = verificaVincoliTurno($collaboratore_selezionato, $data_inizio, $tipologia_turno_id);
            if ($checkVincoli === true) {
                $repIdAss = $mappaUtenti[$collaboratore_selezionato]['reparto_id'] ?? $reparto_id_utente;
                $orgIdAss = $mappaUtenti[$collaboratore_selezionato]['organizzazione_id'] ?? $org_id_utente;

                $datiPianificazione = [
                    'organizzazione_id' => !empty($orgIdAss) ? $orgIdAss : null,
                    'reparto_id' => !empty($repIdAss) ? $repIdAss : null,
                    'utente_id' => $collaboratore_selezionato,
                    'data_inizio' => $data_inizio . ' 00:00:00+00',
                    'data_fine' => $data_inizio . ' 23:59:59+00',
                    'tipo_evento' => $tipologia_turno_id,
                    'stato' => 'Approvato',
                    'note' => !empty($note) ? $note : "Assegnazione manuale"
                ];

                $resp = supabase_turni_request("pianificazione", 'POST', $datiPianificazione);
                if ($resp !== false) {
                    $_SESSION['flash_messaggio'] = "Turno assegnato con successo!";
                    $_SESSION['flash_tipo'] = "success";
                } else {
                    $_SESSION['flash_messaggio'] = "Errore durante l'assegnazione del turno.";
                    $_SESSION['flash_tipo'] = "danger";
                }
            } else {
                $_SESSION['flash_messaggio'] = $checkVincoli;
                $_SESSION['flash_tipo'] = "danger";
            }
        }
        header("Location: turni.php?" . $redirectQueryTurni);
        exit;
    }

    if ($azione === 'genera_turni_ai') {
        $data_inizio_gen = trim($_POST['data_inizio_gen'] ?? '');
        $data_fine_gen = trim($_POST['data_fine_gen'] ?? '');
        $collaboratore_gen = trim($_POST['collaboratore_gen'] ?? '');
        $turno_partenza = strtoupper(trim($_POST['turno_partenza'] ?? ''));
        $sequenza_custom = trim($_POST['sequenza_turni'] ?? '');
        $riposo_domenicale = isset($_POST['riposo_domenicale']) ? true : false;
        $rispetta_ferie = isset($_POST['rispetta_ferie']) ? true : false;

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $data_inizio_gen) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data_fine_gen) && $data_inizio_gen <= $data_fine_gen) {
            $clean_org_id = (!empty($org_id_utente)) ? $org_id_utente : null;
            $clean_rep_id = (!empty($reparto_selezionato)) ? $reparto_selezionato : null;

            $operatori_target = [];
            if (!empty($collaboratore_gen) && is_uuid($collaboratore_gen) && in_array($collaboratore_gen, $idsUtentiReparto)) {
                $operatori_target = [$collaboratore_gen];
            } else {
                $operatori_target = $idsUtentiReparto;
            }

            if (!empty($operatori_target)) {
                $sequenza_array = [];
                if (!empty($sequenza_custom)) {
                    $partiSeq = explode(',', $sequenza_custom);
                    foreach ($partiSeq as $p) {
                        $pClean = strtoupper(trim($p));
                        if ($pClean !== '' && in_array($pClean, $validCodiciTurno)) {
                            $sequenza_array[] = $pClean;
                        }
                    }
                }
                $seqAttiva = !empty($sequenza_array) ? $sequenza_array : ['M', 'P', 'N', 'S', 'R'];

                // Recupera storico pianificazione e assenze fino a data_fine_gen per calcolare la fase reale
                // ignorando le ferie/assenze nel conteggio e continuando il ciclo dopo le ferie
                $idsEscAI = implode(',', array_map('rawurlencode', $operatori_target));
                $storicoTurni = supabase_turni_request("pianificazione?select=utente_id,data_inizio,tipo_evento&utente_id=in.($idsEscAI)&data_inizio=lte." . urlencode($data_fine_gen . ' 23:59:59') . "&order=data_inizio.asc");
                $storicoAssenze = supabase_turni_request("assenze?select=utente_id,data_inizio,data_fine,tipo_evento,tipo_assenza&utente_id=in.($idsEscAI)&data_inizio=lte." . urlencode($data_fine_gen) . "&data_fine=gte." . urlencode($data_inizio_gen));

                $assenzePerOpData = [];
                if (is_array($storicoAssenze)) {
                    foreach ($storicoAssenze as $sa) {
                        $uidSa = $sa['utente_id'];
                        $codSa = strtoupper(trim($sa['tipo_evento'] ?? $sa['tipo_assenza'] ?? 'F'));
                        $dIniSa = substr($sa['data_inizio'], 0, 10);
                        $dFinSa = substr($sa['data_fine'] ?? $sa['data_inizio'], 0, 10);
                        $tsC = strtotime($dIniSa);
                        $tsE = strtotime($dFinSa);
                        while ($tsC <= $tsE) {
                            $assenzePerOpData[$uidSa][date('Y-m-d', $tsC)] = $codSa;
                            $tsC = strtotime('+1 day', $tsC);
                        }
                    }
                }

                $turniPerOpData = [];
                if (is_array($storicoTurni)) {
                    foreach ($storicoTurni as $st) {
                        $uidSt = $st['utente_id'];
                        $dSt = substr($st['data_inizio'], 0, 10);
                        $codSt = strtoupper(trim($st['tipo_evento'] ?? ''));
                        if ($codSt !== '') {
                            $turniPerOpData[$uidSt][$dSt][] = $codSt;
                        }
                    }
                }

                $conteggiOperatori = [];
                $ancoreCicloOperatori = [];
                $cntSeq = count($seqAttiva);

                foreach ($operatori_target as $uidOp) {
                    $cntM = 0;
                    $cntP = 0;
                    $cntN = 0;
                    $cntFerie = 0;
                    $ultimoTurnoLavorato = null;
                    $ultimaDataLavorata = null;

                    $opMap = $turniPerOpData[$uidOp] ?? [];
                    ksort($opMap);

                    foreach ($opMap as $dKey => $codsDay) {
                        foreach ($codsDay as $cDay) {
                            if (in_array($cDay, $codiciAssenzaFerie, true)) {
                                // Ferie/assenze non entrano nel conteggio M/P/N
                                $cntFerie++;
                                continue;
                            }
                            if ($cDay === 'M') {
                                $cntM++;
                            } elseif ($cDay === 'P') {
                                $cntP++;
                            } elseif ($cDay === 'N') {
                                $cntN++;
                            }
                            if (in_array($cDay, $seqAttiva, true)) {
                                $ultimoTurnoLavorato = $cDay;
                                $ultimaDataLavorata = $dKey;
                            }
                        }
                    }

                    // Se il turno di partenza è esplicito, calcola l'indice da esso; altrimenti dall'ultimo turno lavorato
                    $turnoBase = (!empty($turno_partenza) && in_array($turno_partenza, $seqAttiva, true))
                        ? $turno_partenza
                        : $ultimoTurnoLavorato;

                    $prossimoTurnoDopoFerie = null;
                    $giorniAttesiPerData = [];

                    if ($turnoBase !== null && $cntSeq > 0) {
                        $idxBase = array_search($turnoBase, $seqAttiva, true);
                        $dataAncora = $ultimaDataLavorata ?? date('Y-m-d', strtotime($data_inizio_gen . ' -1 day'));
                        $tsAnc = strtotime($dataAncora);
                        $tsIni = strtotime($data_inizio_gen);
                        $tsFin = strtotime($data_fine_gen);

                        // Giorno successivo all'ancora (anche se in mezzo ci sono ferie)
                        $diffGiorni = max(1, (int)round(($tsIni - $tsAnc) / 86400));
                        $prossimoTurnoDopoFerie = $seqAttiva[($idxBase + $diffGiorni) % $cntSeq];

                        for ($tsD = $tsIni; $tsD <= $tsFin; $tsD = strtotime('+1 day', $tsD)) {
                            $dStr = date('Y-m-d', $tsD);
                            $delta = (int)round(($tsD - $tsAnc) / 86400);
                            $codAtteso = $seqAttiva[($idxBase + $delta) % $cntSeq];
                            $isFerieD = isset($assenzePerOpData[$uidOp][$dStr]);
                            if (!$isFerieD && isset($turniPerOpData[$uidOp][$dStr])) {
                                foreach ($turniPerOpData[$uidOp][$dStr] as $cEx) {
                                    if (in_array($cEx, $codiciAssenzaFerie, true)) {
                                        $isFerieD = true;
                                        break;
                                    }
                                }
                            }
                            $giorniAttesiPerData[$dStr] = [
                                'turno_ciclo' => $codAtteso,
                                'in_ferie' => $isFerieD,
                                'conteggiato_nel_ciclo' => true
                            ];
                        }
                    }

                    $conteggiOperatori[$uidOp] = [
                        'M' => $cntM,
                        'P' => $cntP,
                        'N' => $cntN,
                        'ferie_escluse_da_mpn' => $cntFerie
                    ];
                    $ancoreCicloOperatori[$uidOp] = [
                        'ultimo_turno_lavorato' => $ultimoTurnoLavorato,
                        'ultima_data_lavorata' => $ultimaDataLavorata,
                        'turno_atteso_inizio_dopo_ferie' => $prossimoTurnoDopoFerie,
                        'giorni_attesi' => $giorniAttesiPerData
                    ];
                }

                $payloadAI = [
                    'organizzazione_id' => $clean_org_id,
                    'reparto_id' => $clean_rep_id,
                    'data_inizio' => $data_inizio_gen,
                    'data_fine' => $data_fine_gen,
                    'utente_id' => (!empty($collaboratore_gen)) ? $collaboratore_gen : null,
                    'operatori_ids' => $operatori_target,
                    'utenti_ids' => $operatori_target,
                    'turno_partenza' => (!empty($turno_partenza) && in_array($turno_partenza, $validCodiciTurno)) ? $turno_partenza : null,
                    'sequenza_turni' => $seqAttiva,
                    'rispetta_ferie' => $rispetta_ferie,
                    'riposo_domenicale' => $riposo_domenicale,
                    'ferie_salta_conteggio' => false,
                    'ferie_avanzano_ciclo' => true,
                    'conteggi_operatori' => $conteggiOperatori,
                    'ancore_ciclo_operatori' => $ancoreCicloOperatori
                ];

                $risultatoAI = call_python_engine_genera($payloadAI);
                if (isset($risultatoAI['success']) && $risultatoAI['success'] === true) {
                    $_SESSION['flash_messaggio'] = "Generazione turni tramite AI completata con successo (ferie escluse dal conteggio M/P/N, ciclo proseguito dopo le ferie).";
                    $_SESSION['flash_tipo'] = "success";
                } else {
                    $detErr = $risultatoAI['response'] ?? $risultatoAI['error'] ?? 'Sconosciuto';
                    $_SESSION['flash_messaggio'] = "Errore dal motore AI: " . htmlspecialchars($detErr);
                    $_SESSION['flash_tipo'] = "danger";
                }
            }
        }
        header("Location: turni.php?" . $redirectQueryTurni);
        exit;
    }
}

$queryTurniMese = "pianificazione?select=*&data_inizio=gte." . $primo_giorno_tab . "&data_inizio=lt." . $primo_giorno_prossimo_tab;
if (!empty($idsUtentiReparto)) {
    $idsEsc = implode(',', array_map('rawurlencode', $idsUtentiReparto));
    $queryTurniMese .= "&utente_id=in.($idsEsc)";
} else {
    $queryTurniMese .= "&utente_id=eq.00000000-0000-0000-0000-000000000000";
}
$turniMeseData = supabase_turni_request($queryTurniMese);

$queryAssenzeMese = "assenze?select=*&data_inizio=lte." . $ultimo_giorno_tab . "&data_fine=gte." . $primo_giorno_tab;
if (!empty($idsUtentiReparto)) {
    $idsEsc = implode(',', array_map('rawurlencode', $idsUtentiReparto));
    $queryAssenzeMese .= "&utente_id=in.($idsEsc)";
} else {
    $queryAssenzeMese .= "&utente_id=eq.00000000-0000-0000-0000-000000000000";
}
$assenzeMeseData = supabase_turni_request($queryAssenzeMese);

$mappaTurniGriglia = [];

if (is_array($turniMeseData)) {
    foreach ($turniMeseData as $tm) {
        $uId = $tm['utente_id'];
        $giornoNum = intval(date('d', strtotime($tm['data_inizio'])));
        $mappaTurniGriglia[$uId][$giornoNum][] = [
            'id' => $tm['id'],
            'tipo_evento' => strtoupper(trim($tm['tipo_evento'] ?? '')),
            'stato' => $tm['stato'] ?? 'Approvato',
            'note' => $tm['note'] ?? '',
            'fonte' => 'pianificazione'
        ];
    }
}

if (is_array($assenzeMeseData)) {
    foreach ($assenzeMeseData as $as) {
        $uId = $as['utente_id'];
        $tipoEvento = strtoupper(trim($as['tipo_evento'] ?? $as['tipo_assenza'] ?? 'F'));
        $statoAssenza = $as['stato'] ?? 'In attesa';

        $dInizio = max($primo_giorno_tab, substr($as['data_inizio'], 0, 10));
        $dFine = min($ultimo_giorno_tab, substr($as['data_fine'] ?? $as['data_inizio'], 0, 10));

        $currentTimestamp = strtotime($dInizio);
        $endTimestamp = strtotime($dFine);

        while ($currentTimestamp <= $endTimestamp) {
            $giornoNum = intval(date('d', $currentTimestamp));

            $giaPresente = false;
            if (isset($mappaTurniGriglia[$uId][$giornoNum])) {
                foreach ($mappaTurniGriglia[$uId][$giornoNum] as $evEsistente) {
                    if (strcasecmp($evEsistente['tipo_evento'], $tipoEvento) === 0) {
                        $giaPresente = true;
                        break;
                    }
                }
            }

            if (!$giaPresente) {
                $mappaTurniGriglia[$uId][$giornoNum][] = [
                    'id' => $as['id'] ?? 'ass_' . rand(1000,9999),
                    'tipo_evento' => $tipoEvento,
                    'stato' => $statoAssenza,
                    'note' => $as['note'] ?? '',
                    'fonte' => 'assenze'
                ];
            }

            $currentTimestamp = strtotime('+1 day', $currentTimestamp);
        }
    }
}

$squadreGruppiGriglia = [];
foreach ($listaCollaboratori as $collab) {
    $sqKey = trim($collab['squadra'] ?? 'Senza Squadra');
    $squadreGruppiGriglia[$sqKey][] = $collab;
}

$turnoSquadraGiorno = [];
$cntCicloGriglia = count($cicloTurniBase);
foreach ($squadreGruppiGriglia as $sqKey => $membriSq) {
    if (!èSquadraTurnistaValida($sqKey) || empty($membriSq)) {
        continue;
    }

    $idxG1 = null;
    foreach ($membriSq as $membroSq) {
        $idxChk = calcolaIndiceGiorno1Ciclo($mappaTurniGriglia[$membroSq['id']] ?? [], $giorni_nel_mese, $cicloTurniBase, $codiciAssenzaFerie);
        if ($idxChk !== null) {
            $idxG1 = $idxChk;
            break;
        }
    }

    if ($idxG1 !== null) {
        for ($g = 1; $g <= $giorni_nel_mese; $g++) {
            $idxG = ($idxG1 + ($g - 1)) % $cntCicloGriglia;
            $turnoSquadraGiorno[$sqKey][$g] = $cicloTurniBase[$idxG];
        }
    }
}

$classificaSabatiOSS = [];
$totaleSabatiPomeriggioOSS = 0;
$sabatiNelMese = [];

for ($g = 1; $g <= $giorni_nel_mese; $g++) {
    $tsG = mktime(0, 0, 0, $mese_selezionato, $g, $anno_selezionato);
    if (intval(date('N', $tsG)) === 6) {
        $sabatiNelMese[] = $g;
    }
}

foreach ($listaCollaboratori as $collab) {
    if (!isOperatoreOSS($collab)) {
        continue;
    }
    $uIdOss = $collab['id'];
    $conteggioSabati = 0;
    $dateSabati = [];

    foreach ($sabatiNelMese as $gSab) {
        $evSab = $mappaTurniGriglia[$uIdOss][$gSab] ?? [];
        foreach ($evSab as $evS) {
            $codS = strtoupper(trim($evS['tipo_evento'] ?? ''));
            if (($evS['fonte'] ?? '') !== 'assenze' && in_array($codS, ['P', 'STP'], true)) {
                $conteggioSabati++;
                $dateSabati[] = sprintf('%02d/%02d (%s)', $gSab, $mese_selezionato, $codS);
                break;
            }
        }
    }

    $totaleSabatiPomeriggioOSS += $conteggioSabati;
    $classificaSabatiOSS[] = [
        'nome' => $collab['nome'] ?? 'OSS',
        'squadra' => $collab['squadra'] ?? 'Senza Squadra',
        'sabati_pomeriggio' => $conteggioSabati,
        'date_sabati' => $dateSabati
    ];
}

usort($classificaSabatiOSS, function($a, $b) {
    if ($a['sabati_pomeriggio'] !== $b['sabati_pomeriggio']) {
        return $a['sabati_pomeriggio'] <=> $b['sabati_pomeriggio'];
    }
    return strcasecmp($a['nome'], $b['nome']);
});

$numeroOSS = count($classificaSabatiOSS);
$mediaSabatiOSS = $numeroOSS > 0 ? round($totaleSabatiPomeriggioOSS / $numeroOSS, 2) : 0;

$classificaInfermieriPerSquadra = [];
$codiciReperibilitaInf = ['RN', 'RDM', 'RDP'];

foreach ($listaCollaboratori as $collab) {
    if (!isOperatoreInfermiere($collab)) {
        continue;
    }
    $uIdInf = $collab['id'];
    $sqInf = trim($collab['squadra'] ?? 'Senza Squadra');
    $cntRN = 0;
    $cntRDM = 0;
    $cntRDP = 0;

    for ($g = 1; $g <= $giorni_nel_mese; $g++) {
        $evG = $mappaTurniGriglia[$uIdInf][$g] ?? [];
        foreach ($evG as $evItem) {
            if (($evItem['fonte'] ?? '') === 'assenze') {
                continue;
            }
            $codItem = strtoupper(trim($evItem['tipo_evento'] ?? ''));
            if ($codItem === 'RN') {
                $cntRN++;
            } elseif ($codItem === 'RDM') {
                $cntRDM++;
            } elseif ($codItem === 'RDP') {
                $cntRDP++;
            }
        }
    }

    $totaleInf = $cntRN + $cntRDM + $cntRDP;
    $classificaInfermieriPerSquadra[$sqInf][] = [
        'nome' => $collab['nome'] ?? 'Infermiere',
        'squadra' => $sqInf,
        'rn' => $cntRN,
        'rdm' => $cntRDM,
        'rdp' => $cntRDP,
        'totale' => $totaleInf
    ];
}

foreach ($classificaInfermieriPerSquadra as $sqKeyInf => &$listaInfSq) {
    usort($listaInfSq, function($a, $b) {
        if ($a['totale'] !== $b['totale']) {
            return $a['totale'] <=> $b['totale'];
        }
        return strcasecmp($a['nome'], $b['nome']);
    });
}
unset($listaInfSq);

$mesiNomi = [1=>'Gennaio', 2=>'Febbraio', 3=>'Marzo', 4=>'Aprile', 5=>'Maggio', 6=>'Giugno', 7=>'Luglio', 8=>'Agosto', 9=>'Settembre', 10=>'Ottobre', 11=>'Novembre', 12=>'Dicembre'];
$nomeMeseCorrente = $mesiNomi[$mese_selezionato] ?? '';
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestione Turni - PRO-TUR</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        body { background-color: #f1f5f9; padding-bottom: 70px; color: #1e293b; font-family: system-ui, -apple-system, sans-serif; }
        .card { border: none; border-radius: 12px; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03); background: #ffffff; }

        .table-turni { border-collapse: separate; border-spacing: 0; table-layout: fixed; width: 100%; }
        .table-turni th, .table-turni td { text-align: center; vertical-align: middle; font-size: 0.73rem; padding: 2px 2px !important; line-height: 1.1; border-color: #e2e8f0 !important; overflow: hidden; }
        .table-turni tbody tr { transition: background-color 0.15s ease; height: 32px; }
        .table-turni tbody tr:hover:not(.tr-sezione-squadra) { background-color: #f8fafc !important; }

        .cella-interattiva { cursor: pointer; white-space: nowrap; display: table-cell; vertical-align: middle; text-align: center; height: 32px; }
        .cella-interattiva:hover { background-color: #e2e8f0 !important; }

        .col-operatore-sticky { position: sticky; left: 0; background-color: #ffffff; z-index: 2; text-align: left !important; min-width: 175px; max-width: 175px; width: 175px; font-weight: 600; font-size: 0.75rem; padding-left: 8px !important; border-right: 2px solid #cbd5e1 !important; }
        .tr-sezione-squadra td { background-color: #e2e8f0 !important; font-weight: bold; text-align: center !important; padding: 4px 2px !important; font-size: 0.72rem; color: #334155; border-top: 2px solid #cbd5e1 !important; border-bottom: 1px solid #cbd5e1 !important; }
        .tr-sezione-squadra td.col-squadra-sticky { position: sticky; left: 0; z-index: 2; text-align: left !important; padding-left: 8px !important; font-size: 0.78rem; border-right: 2px solid #cbd5e1 !important; }

        .testo-turno-squadra { font-weight: 700; color: #1e293b; font-size: 0.72rem; }

        .badge-container { display: flex; flex-direction: row; align-items: center; justify-content: center; gap: 2px; }

        .badge-turno {
            display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 16px; font-size: 0.6rem; font-weight: 700; color: #fff;
            border-radius: 3px; box-shadow: 0 1px 1px rgba(0,0,0,0.05); margin: 0 auto;
        }
        .badge-in-attesa {
            border: 2px dashed #f59e0b !important;
            opacity: 0.9;
        }
    </style>
</head>
<body>

    <nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4 shadow-sm">
        <div class="container-fluid">
            <a class="navbar-brand fw-bold" href="dashboard.php"><i class="bi bi-hospital"></i> PRO-TUR | Gestione Turni Ospedalieri</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item"><a class="nav-link" href="dashboard.php">Dashboard</a></li>
                    <li class="nav-item"><a class="nav-link" href="planner.php">Planner Mensile</a></li>
                    <li class="nav-item"><a class="nav-link active" href="turni.php">Assegnazione Turni</a></li>
                    <li class="nav-item"><a class="nav-link text-danger" href="logout.php">Logout</a></li>
                </ul>
            </div>
        </div>
    </nav>

    <div class="container-fluid px-4">

        <div class="card shadow-sm mb-4 p-3">
            <div class="row align-items-center g-3">
                <div class="col-md-3">
                    <h2 class="mb-1 fw-bold text-dark d-flex align-items-center gap-2 fs-4">
                        <i class="bi bi-calendar-check text-primary"></i> Assegnazione Turni
                    </h2>
                    <span class="small text-muted">
                        <i class="bi bi-building"></i> Reparto: <strong class="text-dark"><?php echo htmlspecialchars($nome_reparto_selezionato); ?></strong>
                    </span>
                </div>
                <div class="col-md-9 text-md-end">
                    <form method="GET" action="turni.php" class="d-inline-flex gap-2 align-items-center flex-wrap justify-content-end">
                        <?php if (($is_super_admin || $is_capo_personale) && !empty($reparti_disponibili)) { ?>
                            <select name="reparto_id" class="form-select form-select-sm" onchange="this.form.submit()" style="width: auto;">
                                <option value="">Tutti i Reparti</option>
                                <?php foreach ($reparti_disponibili as $rep) {
                                    $labelRep = $rep['nome_reparto'] ?? $rep['nome'] ?? 'Reparto';
                                ?>
                                    <option value="<?php echo htmlspecialchars($rep['id']); ?>" <?php echo ($reparto_selezionato !== '' && (string)$rep['id'] === (string)$reparto_selezionato) ? 'selected' : ''; ?>><?php echo htmlspecialchars($labelRep); ?></option>
                                <?php } ?>
                            </select>
                        <?php } ?>

                        <select name="filtro_ruolo" class="form-select form-select-sm border-primary fw-semibold" onchange="this.form.submit()" style="width: auto;">
                            <option value="">-- Tutti i Ruoli --</option>
                            <?php foreach ($ruoliDisponibili as $rOpt) { ?>
                                <option value="<?php echo htmlspecialchars($rOpt); ?>" <?php echo (strcasecmp($filtro_ruolo, $rOpt) === 0) ? 'selected' : ''; ?>><?php echo htmlspecialchars($rOpt); ?></option>
                            <?php } ?>
                        </select>

                        <select name="filtro_squadra" class="form-select form-select-sm border-success fw-semibold" onchange="this.form.submit()" style="width: auto;">
                            <option value="">-- Tutte le Squadre --</option>
                            <?php foreach ($squadreDisponibili as $sOpt) { ?>
                                <option value="<?php echo htmlspecialchars($sOpt); ?>" <?php echo (strcasecmp($filtro_squadra, $sOpt) === 0) ? 'selected' : ''; ?>><?php echo htmlspecialchars($sOpt); ?></option>
                            <?php } ?>
                        </select>

                        <select name="mese" class="form-select form-select-sm" onchange="this.form.submit()" style="width: auto;">
                            <?php foreach ($mesiNomi as $numM => $strM) { ?>
                                <option value="<?php echo $numM; ?>" <?php echo ($numM === $mese_selezionato) ? 'selected' : ''; ?>><?php echo $strM; ?></option>
                            <?php } ?>
                        </select>
                        <select name="anno" class="form-select form-select-sm" onchange="this.form.submit()" style="width: auto;">
                            <?php for ($a = 2024; $a <= 2030; $a++) { ?>
                                <option value="<?php echo $a; ?>" <?php echo ($a === $anno_selezionato) ? 'selected' : ''; ?>><?php echo $a; ?></option>
                            <?php } ?>
                        </select>
                    </form>
                </div>
            </div>
        </div>

        <?php if (!empty($messaggio)) { ?>
            <div class="alert alert-<?php echo htmlspecialchars($tipo_alert); ?> alert-dismissible fade show shadow-sm" role="alert">
                <i class="bi bi-info-circle-fill me-2"></i> <?php echo htmlspecialchars($messaggio); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php } ?>

        <div class="card shadow-sm mb-4 p-3 border-start border-4 border-info">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
                <div class="fw-bold small text-dark">
                    <i class="bi bi-trophy-fill text-warning me-1"></i>
                    Nota Equità Sabato Pomeriggio — Solo OSS (<?php echo htmlspecialchars($nomeMeseCorrente . ' ' . $anno_selezionato); ?>)
                </div>
                <div class="small text-muted">
                    Sabati nel mese: <strong><?php echo count($sabatiNelMese); ?></strong> |
                    Totale turni P/STP OSS: <strong><?php echo $totaleSabatiPomeriggioOSS; ?></strong> |
                    Media per OSS: <strong><?php echo $mediaSabatiOSS; ?></strong>
                </div>
            </div>
            <?php if (empty($classificaSabatiOSS)) { ?>
                <div class="small text-muted">Nessun operatore con qualifica/ruolo OSS presente nella selezione corrente.</div>
            <?php } else { ?>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($classificaSabatiOSS as $posIdx => $ossItem) {
                        $numSab = $ossItem['sabati_pomeriggio'];
                        $badgeClasse = ($numSab > $mediaSabatiOSS) ? 'bg-warning text-dark' : (($numSab < $mediaSabatiOSS) ? 'bg-success text-white' : 'bg-primary text-white');
                        $detDate = !empty($ossItem['date_sabati']) ? ' (' . implode(', ', $ossItem['date_sabati']) . ')' : '';
                    ?>
                        <span class="badge <?php echo $badgeClasse; ?> p-2" style="font-size: 0.72rem;" title="Squadra: <?php echo htmlspecialchars($ossItem['squadra']); ?>">
                            #<?php echo ($posIdx + 1); ?> <?php echo htmlspecialchars($ossItem['nome']); ?>:
                            <strong><?php echo $numSab; ?></strong> sab. pom.<?php echo htmlspecialchars($detDate); ?>
                        </span>
                    <?php } ?>
                </div>
                <div class="small text-muted mt-2" style="font-size: 0.7rem;">
                    Ordinato dal minore al maggiore numero di sabato pomeriggio (<strong>P</strong> / <strong>STP</strong>) per agevolare la compensazione equa nei turni successivi.
                </div>
            <?php } ?>
        </div>

        <div class="card shadow-sm mb-4 p-3 border-start border-4 border-primary">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
                <div class="fw-bold small text-dark">
                    <i class="bi bi-bar-chart-steps text-primary me-1"></i>
                    Nota Equità RN / RDM / RDP per Squadra — Solo Infermieri (<?php echo htmlspecialchars($nomeMeseCorrente . ' ' . $anno_selezionato); ?>)
                </div>
                <div class="small text-muted">
                    Conteggio turni: <strong>RN</strong>, <strong>RDM</strong>, <strong>RDP</strong> (ordinato dal minore al maggiore per squadra)
                </div>
            </div>
            <?php if (empty($classificaInfermieriPerSquadra)) { ?>
                <div class="small text-muted">Nessun operatore con ruolo/qualifica Infermiere presente nella selezione corrente.</div>
            <?php } else { ?>
                <div class="row g-3">
                    <?php foreach ($classificaInfermieriPerSquadra as $sqNomeInf => $membriInfSq) {
                        $sommaSqInf = array_sum(array_column($membriInfSq, 'totale'));
                        $cntMembriSq = count($membriInfSq);
                        $mediaSqInf = $cntMembriSq > 0 ? round($sommaSqInf / $cntMembriSq, 2) : 0;
                    ?>
                        <div class="col-md-6 col-xl-4">
                            <div class="border rounded p-2 bg-light h-100">
                                <div class="d-flex justify-content-between align-items-center mb-2 pb-1 border-bottom">
                                    <span class="fw-bold small text-dark"><i class="bi bi-people-fill text-primary me-1"></i>Squadra: <?php echo htmlspecialchars($sqNomeInf); ?></span>
                                    <span class="badge bg-secondary" style="font-size: 0.68rem;">Tot: <?php echo $sommaSqInf; ?> | Media: <?php echo $mediaSqInf; ?></span>
                                </div>
                                <div class="d-flex flex-column gap-1">
                                    <?php foreach ($membriInfSq as $idxInf => $infRow) {
                                        $totRow = $infRow['totale'];
                                        $bClassInf = ($totRow > $mediaSqInf) ? 'bg-warning text-dark' : (($totRow < $mediaSqInf) ? 'bg-success text-white' : 'bg-primary text-white');
                                    ?>
                                        <div class="d-flex justify-content-between align-items-center bg-white border rounded px-2 py-1" style="font-size: 0.72rem;">
                                            <div class="text-truncate me-2">
                                                <strong>#<?php echo ($idxInf + 1); ?></strong> <?php echo htmlspecialchars($infRow['nome']); ?>
                                            </div>
                                            <div class="d-flex align-items-center gap-1 flex-shrink-0">
                                                <span class="badge bg-dark" style="font-size: 0.65rem;">RN: <?php echo $infRow['rn']; ?></span>
                                                <span class="badge bg-info text-dark" style="font-size: 0.65rem;">RDM: <?php echo $infRow['rdm']; ?></span>
                                                <span class="badge bg-secondary" style="font-size: 0.65rem;">RDP: <?php echo $infRow['rdp']; ?></span>
                                                <span class="badge <?php echo $bClassInf; ?>" style="font-size: 0.68rem;">Tot: <?php echo $totRow; ?></span>
                                            </div>
                                        </div>
                                    <?php } ?>
                                </div>
                            </div>
                        </div>
                    <?php } ?>
                </div>
            <?php } ?>
        </div>

        <div class="card shadow-sm mb-4 p-3">
            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="fw-bold small text-secondary">Legenda Turni:</span>
                    <?php foreach ($tipologieTurni as $tTip) {
                        $cBreve = strtoupper(trim($tTip['codice_breve'] ?? ''));
                        $cColore = $tTip['colore'] ?? '#6c757d';
                        $cNome = $tTip['nome_turno'] ?? $cBreve;
                    ?>
                        <span class="badge" style="background-color: <?php echo htmlspecialchars($cColore); ?>; font-size: 0.7rem;" title="<?php echo htmlspecialchars($cNome); ?>">
                            <?php echo htmlspecialchars($cBreve); ?>: <?php echo htmlspecialchars($cNome); ?>
                        </span>
                    <?php } ?>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <?php if ($is_coordinatore || $is_super_admin || $is_capo_personale) { ?>
                        <form method="POST" action="turni.php?<?php echo htmlspecialchars($redirectQueryTurni); ?>" class="d-inline m-0">
                            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf']); ?>">
                            <input type="hidden" name="azione" value="crea_turno_squadre_turnisti">
                            <button type="submit" class="btn btn-sm btn-success fw-bold" title="Genera il ciclo turnisti per le squadre assegnate partendo dal primo turno inserito al primo dipendente di ciascuna squadra">
                                <i class="bi bi-arrow-repeat"></i> Crea Turno
                            </button>
                        </form>

                        <button type="button" class="btn btn-sm btn-outline-danger fw-bold" data-bs-toggle="modal" data-bs-target="#modalPulisciTurni">
                            <i class="bi bi-trash3"></i> Pulisci Mese (Tranne Ferie/104)
                        </button>
                    <?php } ?>
                </div>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height: 70vh;">
                    <table class="table table-bordered table-turni m-0">
                        <thead class="table-dark sticky-top" style="z-index: 3;">
                            <tr>
                                <th class="col-operatore-sticky bg-dark text-white">Operatore / Giorno</th>
                                <?php for ($g = 1; $g <= $giorni_nel_mese; $g++) {
                                    $timestampG = mktime(0, 0, 0, $mese_selezionato, $g, $anno_selezionato);
                                    $nomeGiornoW = date('N', $timestampG);
                                    $isFestivo = ($nomeGiornoW == 7);
                                ?>
                                    <th class="<?php echo $isFestivo ? 'bg-danger text-white' : ''; ?>" style="width: 32px; min-width: 32px;">
                                        <div style="font-size: 0.65rem;"><?php echo date('D', $timestampG); ?></div>
                                        <div style="font-size: 0.8rem; font-weight: bold;"><?php echo $g; ?></div>
                                    </th>
                                <?php } ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($listaCollaboratori)) { ?>
                                <tr>
                                    <td colspan="<?php echo $giorni_nel_mese + 1; ?>" class="text-center text-muted py-4">
                                        Nessun operatore trovato con i filtri selezionati.
                                    </td>
                                </tr>
                            <?php } else { ?>
                                <?php
                                $ultimaSquadra = null;
                                foreach ($listaCollaboratori as $collab) {
                                    $uId = $collab['id'];
                                    $nomeCollab = $collab['nome'] ?? 'Operatore';
                                    $ruoloCollab = $collab['ruolo'] ?? $collab['qualifica'] ?? '';
                                    $squadraCollab = trim($collab['squadra'] ?? 'Senza Squadra');

                                    if ($ultimaSquadra !== $squadraCollab) {
                                        $ultimaSquadra = $squadraCollab;
                                ?>
                                    <tr class="tr-sezione-squadra">
                                        <td class="col-squadra-sticky">
                                            <i class="bi bi-people-fill me-1"></i> Squadra: <?php echo htmlspecialchars($squadraCollab); ?>
                                        </td>
                                        <?php for ($g = 1; $g <= $giorni_nel_mese; $g++) {
                                            $turnoSq = $turnoSquadraGiorno[$squadraCollab][$g] ?? '';
                                        ?>
                                            <td>
                                                <span class="testo-turno-squadra"><?php echo htmlspecialchars($turnoSq); ?></span>
                                            </td>
                                        <?php } ?>
                                    </tr>
                                <?php } ?>
                                    <tr>
                                        <td class="col-operatore-sticky" title="<?php echo htmlspecialchars($nomeCollab); ?>">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <div class="text-truncate fw-bold" style="max-width: 130px;"><?php echo htmlspecialchars($nomeCollab); ?></div>
                                                <?php if ($is_coordinatore || $is_super_admin || $is_capo_personale) { ?>
                                                    <button type="button" class="btn btn-xs btn-outline-danger p-0 px-1 btn-pulisci-singolo" style="font-size: 0.65rem;" data-uid="<?php echo htmlspecialchars($uId, ENT_QUOTES); ?>" data-nome="<?php echo htmlspecialchars($nomeCollab, ENT_QUOTES); ?>" title="Pulisci mese operatore">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                <?php } ?>
                                            </div>
                                            <div class="text-muted" style="font-size: 0.65rem;">
                                                <?php echo htmlspecialchars($ruoloCollab); ?>
                                            </div>
                                        </td>
                                        <?php for ($g = 1; $g <= $giorni_nel_mese; $g++) {
                                            $dataCellStr = sprintf('%04d-%02d-%02d', $anno_selezionato, $mese_selezionato, $g);
                                            $eventiGiorno = $mappaTurniGriglia[$uId][$g] ?? [];
                                            $eventiB64 = base64_encode(json_encode($eventiGiorno, JSON_UNESCAPED_UNICODE));
                                        ?>
                                            <td class="cella-interattiva" data-uid="<?php echo htmlspecialchars($uId, ENT_QUOTES); ?>" data-nome="<?php echo htmlspecialchars($nomeCollab, ENT_QUOTES); ?>" data-data="<?php echo $dataCellStr; ?>" data-eventi-b64="<?php echo htmlspecialchars($eventiB64, ENT_QUOTES); ?>">
                                                <div class="badge-container">
                                                    <?php if (!empty($eventiGiorno)) {
                                                        foreach ($eventiGiorno as $ev) {
                                                            $codEv = strtoupper(trim($ev['tipo_evento'] ?? ''));
                                                            $coloreBg = $mappaColoriTurni[$codEv] ?? '#6c757d';
                                                            $isInAttesa = (strcasecmp($ev['stato'] ?? '', 'Approvato') !== 0);
                                                            $isAssenza = (($ev['fonte'] ?? '') === 'assenze');
                                                    ?>
                                                        <span class="badge-turno <?php echo $isInAttesa ? 'badge-in-attesa' : ''; ?>" style="background-color: <?php echo htmlspecialchars($coloreBg); ?>;" title="<?php echo htmlspecialchars($codEv . ' (' . ($isAssenza ? 'Assenza' : 'Turno') . ' - ' . ($ev['stato'] ?? '') . ')'); ?>">
                                                            <?php echo htmlspecialchars($codEv); ?>
                                                        </span>
                                                    <?php
                                                        }
                                                    }
                                                    ?>
                                                </div>
                                            </td>
                                        <?php } ?>
                                    </tr>
                                <?php } ?>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-lg-6">
                <div class="card shadow-sm h-100 p-3">
                    <h5 class="card-title fs-6 fw-bold mb-3"><i class="bi bi-person-plus text-primary"></i> Assegnazione Singola</h5>
                    <form method="POST" action="turni.php?<?php echo htmlspecialchars($redirectQueryTurni); ?>">
                        <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf']); ?>">
                        <input type="hidden" name="azione" value="assegna_turno">
                        <div class="mb-2">
                            <label class="form-label small fw-bold">Collaboratore</label>
                            <select name="collaboratore_id" class="form-select form-select-sm" required>
                                <option value="">-- Seleziona Operatore --</option>
                                <?php foreach ($listaCollaboratori as $collab) { ?>
                                    <option value="<?php echo htmlspecialchars($collab['id']); ?>"><?php echo htmlspecialchars($collab['nome']); ?> (<?php echo htmlspecialchars($collab['squadra']); ?>)</option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold">Tipologia Turno</label>
                            <select name="tipologia_turno_id" class="form-select form-select-sm" required>
                                <option value="">-- Seleziona Turno --</option>
                                <?php foreach ($tipologieTurni as $tTip) {
                                    $cBr = strtoupper(trim($tTip['codice_breve'] ?? ''));
                                    $nTrn = $tTip['nome_turno'] ?? $cBr;
                                ?>
                                    <option value="<?php echo htmlspecialchars($cBr); ?>"><?php echo htmlspecialchars($cBr); ?> - <?php echo htmlspecialchars($nTrn); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold">Data Turno</label>
                            <input type="date" name="data_inizio" class="form-control form-control-sm" required value="<?php echo sprintf('%04d-%02d-01', $anno_selezionato, $mese_selezionato); ?>">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Note (Opzionale)</label>
                            <input type="text" name="note" class="form-control form-control-sm" placeholder="Eventuali annotazioni">
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary w-100 fw-bold"><i class="bi bi-check2-circle"></i> Assegna Turno</button>
                    </form>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card shadow-sm h-100 p-3">
                    <h5 class="card-title fs-6 fw-bold mb-3"><i class="bi bi-robot text-success"></i> Generazione Automatica Turni (AI)</h5>
                    <form method="POST" action="turni.php?<?php echo htmlspecialchars($redirectQueryTurni); ?>">
                        <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf']); ?>">
                        <input type="hidden" name="azione" value="genera_turni_ai">
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label small fw-bold">Data Inizio</label>
                                <input type="date" name="data_inizio_gen" class="form-control form-control-sm" required value="<?php echo sprintf('%04d-%02d-01', $anno_selezionato, $mese_selezionato); ?>">
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-bold">Data Fine</label>
                                <input type="date" name="data_fine_gen" class="form-control form-control-sm" required value="<?php echo sprintf('%04d-%02d-%d', $anno_selezionato, $mese_selezionato, $giorni_nel_mese); ?>">
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold">Target Operatore (Lascia vuoto per tutto il reparto)</label>
                            <select name="collaboratore_gen" class="form-select form-select-sm">
                                <option value="">-- Tutto il Reparto --</option>
                                <?php foreach ($listaCollaboratori as $collab) { ?>
                                    <option value="<?php echo htmlspecialchars($collab['id']); ?>"><?php echo htmlspecialchars($collab['nome']); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label small fw-bold">Turno di Partenza</label>
                                <input type="text" name="turno_partenza" class="form-control form-control-sm" placeholder="Es. M">
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-bold">Sequenza personalizzata</label>
                                <input type="text" name="sequenza_turni" class="form-control form-control-sm" placeholder="M, P, N, S, R">
                            </div>
                        </div>
                        <div class="mb-3 d-flex gap-3">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="riposo_domenicale" id="riposo_domenicale" value="1" checked>
                                <label class="form-check-label small" for="riposo_domenicale">Riposo Domenicale</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="rispetta_ferie" id="rispetta_ferie" value="1" checked>
                                <label class="form-check-label small" for="rispetta_ferie">Rispetta Ferie/Assenze</label>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-sm btn-success w-100 fw-bold"><i class="bi bi-cpu"></i> Avvia Generazione Turni</button>
                    </form>
                </div>
            </div>
        </div>

    </div>

    <!-- MODALE GESTIONE TURNO CELLA -->
    <div class="modal fade" id="modalGestioneTurno" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-dark text-white py-2">
                    <h5 class="modal-title fs-6 fw-bold" id="modaleTitolo">Gestione Turno</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" id="formGestioneTurno" action="turni.php?<?php echo htmlspecialchars($redirectQueryTurni); ?>">
                    <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf']); ?>">
                    <div class="modal-body small">
                        <input type="hidden" name="utente_id" id="modale_utente_id">
                        <input type="hidden" name="data" id="modale_data">
                        <input type="hidden" name="turno_id" id="modale_turno_id">
                        <input type="hidden" name="azione" id="modale_azione" value="aggiungi_turno_cella">

                        <div class="mb-3" id="wrapperSelectValore">
                            <label class="form-label fw-bold" id="labelTipoTurno">Seleziona Tipo Turno / Evento</label>
                            <select name="valore" id="modale_valore" class="form-select form-select-sm">
                                <option value="">-- Seleziona --</option>
                                <?php foreach ($tipologieTurni as $tTip) {
                                    $cBr = strtoupper(trim($tTip['codice_breve'] ?? ''));
                                    $nTrn = $tTip['nome_turno'] ?? $cBr;
                                ?>
                                    <option value="<?php echo htmlspecialchars($cBr); ?>"><?php echo htmlspecialchars($cBr); ?> - <?php echo htmlspecialchars($nTrn); ?></option>
                                <?php } ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold">Note / Annotazione</label>
                            <input type="text" name="nota_turno" id="modale_nota" class="form-control form-control-sm" placeholder="Eventuali note per questo turno">
                        </div>

                        <div id="avvisoAssenza" class="alert alert-warning py-2 mb-3" style="display: none; font-size: 0.8rem;">
                            <i class="bi bi-info-circle-fill"></i> Questo evento deriva dal modulo <strong>Assenze</strong>. La modifica o l'eliminazione diretta non è consentita da questa vista tabellare.
                        </div>

                        <div class="d-flex gap-2" id="containerBottoniAzione">
                            <button type="submit" id="btnElimina" class="btn btn-sm btn-outline-danger w-50 fw-bold" style="display: none;" onclick="impostaAzione('cancella_turno_cella')">
                                <i class="bi bi-trash"></i> Elimina Turno
                            </button>
                            <button type="submit" id="btnSalva" class="btn btn-sm btn-primary w-50 fw-bold" style="display: none;" onclick="impostaAzione('modifica_turno_cella')">
                                <i class="bi bi-check-lg"></i> Aggiorna
                            </button>
                            <button type="submit" id="btnAggiungi" class="btn btn-sm btn-success w-100 fw-bold" style="display: none;" onclick="impostaAzione('aggiungi_turno_cella')">
                                <i class="bi bi-plus-circle"></i> Assegna / Aggiungi Turno
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- MODALE PULIZIA MESE REPARTO -->
    <div class="modal fade" id="modalPulisciTurni" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white py-2">
                    <h5 class="modal-title fs-6 fw-bold">Conferma Pulizia Mese</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" action="turni.php?<?php echo htmlspecialchars($redirectQueryTurni); ?>">
                    <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf']); ?>">
                    <input type="hidden" name="azione" value="cancella_turni_tranne_ferie">
                    <div class="modal-body small">
                        <p>Stai per eliminare tutti i turni del mese di <strong><?php echo htmlspecialchars($nomeMeseCorrente . ' ' . $anno_selezionato); ?></strong> per la selezione attiva.</p>
                        <p class="text-success fw-bold mb-0"><i class="bi bi-shield-check"></i> Ferie, permessi, 104 e corsi protetti NON verranno cancellati.</p>
                    </div>
                    <div class="modal-footer py-1">
                        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Annulla</button>
                        <button type="submit" class="btn btn-sm btn-danger fw-bold">Conferma Pulizia</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- MODALE PULIZIA MESE SINGOLO OPERATORE -->
    <div class="modal fade" id="modalPulisciSingolo" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white py-2">
                    <h5 class="modal-title fs-6 fw-bold">Pulisci Turni Operatore</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" action="turni.php?<?php echo htmlspecialchars($redirectQueryTurni); ?>">
                    <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf']); ?>">
                    <input type="hidden" name="azione" value="cancella_turni_singolo_operatore">
                    <input type="hidden" name="utente_target_id" id="input_utente_target_id">
                    <div class="modal-body small">
                        <p>Stai per eliminare tutti i turni del mese di <strong><?php echo htmlspecialchars($nomeMeseCorrente . ' ' . $anno_selezionato); ?></strong> per <strong id="nomeOperatoreTarget"></strong>.</p>
                        <p class="text-success fw-bold mb-0"><i class="bi bi-shield-check"></i> Ferie, permessi, 104 e corsi protetti NON verranno cancellati.</p>
                    </div>
                    <div class="modal-footer py-1">
                        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Annulla</button>
                        <button type="submit" class="btn btn-sm btn-danger fw-bold">Conferma Pulizia</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function impostaAzione(nomeAzione) {
            document.getElementById('modale_azione').value = nomeAzione;
        }

        function decodificaEventiB64(b64Str) {
            if (!b64Str) return [];
            try {
                let binStr = atob(b64Str);
                let bytes = new Uint8Array(binStr.length);
                for (let i = 0; i < binStr.length; i++) {
                    bytes[i] = binStr.charCodeAt(i);
                }
                let jsonStr = new TextDecoder('utf-8').decode(bytes);
                let parsed = JSON.parse(jsonStr);
                return Array.isArray(parsed) ? parsed : [];
            } catch (e) {
                console.error("Errore decodifica eventi cella:", e);
                return [];
            }
        }

        function apriModaleTurno(utenteId, nomeOperatore, dataStr, eventi) {
            document.getElementById('modale_utente_id').value = utenteId;
            document.getElementById('modale_data').value = dataStr;
            document.getElementById('modale_nota').value = '';
            document.getElementById('modale_azione').value = 'aggiungi_turno_cella';

            let dataFmt = dataStr.split('-').reverse().join('/');
            if (!Array.isArray(eventi)) {
                eventi = [];
            }

            document.getElementById('modaleTitolo').textContent = `${nomeOperatore} — ${dataFmt}`;

            let selectVal = document.getElementById('modale_valore');
            let wrapperSelect = document.getElementById('wrapperSelectValore');
            let avvisoAss = document.getElementById('avvisoAssenza');
            let btnElimina = document.getElementById('btnElimina');
            let btnSalva = document.getElementById('btnSalva');
            let btnAggiungi = document.getElementById('btnAggiungi');

            avvisoAss.style.display = 'none';
            wrapperSelect.style.display = 'block';

            if (eventi.length === 0) {
                document.getElementById('modale_turno_id').value = '';
                selectVal.value = '';
                btnElimina.style.display = 'none';
                btnSalva.style.display = 'none';
                btnAggiungi.style.display = 'block';
                btnAggiungi.className = 'btn btn-sm btn-success w-100 fw-bold';
            } else {
                let primoEv = eventi[0];
                document.getElementById('modale_turno_id').value = primoEv.id || '';
                selectVal.value = (primoEv.tipo_evento || '').toUpperCase();
                document.getElementById('modale_nota').value = primoEv.note || '';

                if (primoEv.fonte === 'assenze') {
                    wrapperSelect.style.display = 'none';
                    avvisoAss.style.display = 'block';
                    btnElimina.style.display = 'none';
                    btnSalva.style.display = 'none';
                    btnAggiungi.style.display = 'none';
                } else {
                    btnElimina.style.display = 'block';
                    btnSalva.style.display = 'block';
                    btnAggiungi.style.display = 'block';
                    btnAggiungi.className = 'btn btn-sm btn-success w-50 fw-bold';
                }
            }

            let modalEl = document.getElementById('modalGestioneTurno');
            let modalInstance = bootstrap.Modal.getOrCreateInstance(modalEl);
            modalInstance.show();
        }

        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('.cella-interattiva').forEach(function(cella) {
                cella.addEventListener('click', function() {
                    let uid = this.getAttribute('data-uid') || '';
                    let nome = this.getAttribute('data-nome') || '';
                    let dataStr = this.getAttribute('data-data') || '';
                    let eventiB64 = this.getAttribute('data-eventi-b64') || '';
                    let eventi = decodificaEventiB64(eventiB64);
                    apriModaleTurno(uid, nome, dataStr, eventi);
                });
            });

            document.querySelectorAll('.btn-pulisci-singolo').forEach(function(btn) {
                btn.addEventListener('click', function(e) {
                    e.stopPropagation();
                    let uid = this.getAttribute('data-uid') || '';
                    let nome = this.getAttribute('data-nome') || '';
                    document.getElementById('input_utente_target_id').value = uid;
                    document.getElementById('nomeOperatoreTarget').textContent = nome;
                    let modalSingolo = bootstrap.Modal.getOrCreateInstance(document.getElementById('modalPulisciSingolo'));
                    modalSingolo.show();
                });
            });
        });
    </script>
</body>
</html>
