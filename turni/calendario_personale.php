<?php
session_start();
if (!isset($_SESSION['utente'])) {
    header("Location: index.php");
    exit;
}
require_once 'config.php';

if (!function_exists('supabase_ct_request')) {
    function supabase_ct_request($endpoint, $method = 'GET', $data = null) {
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
            if ($data) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            }
            $headers[] = 'Prefer: return=representation';
        } elseif ($method === 'PATCH') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
            if ($data) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            }
            $headers[] = 'Prefer: return=representation';
        } elseif ($method === 'DELETE') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        }

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            return json_decode($response, true);
        }
        return $method === 'GET' ? [] : false;
    }
}

if (!function_exists('normalizza_ruolo')) {
    function normalizza_ruolo($str) {
        $str = strtolower(trim((string)$str));
        if (in_array($str, ['cpsi', 'infermiere', 'infermiera', 'inf', 'cps_infermiere'], true)) {
            return 'INFERMIERE';
        }
        if (in_array($str, ['oss', 'o.s.s.', 'operatore socio sanitario', 'operatore_socio_sanitario'], true)) {
            return 'OSS';
        }
        return strtoupper($str);
    }
}

date_default_timezone_set('Europe/Rome');

$utente_id = $_SESSION['utente_id'] ?? $_SESSION['utente']['id'] ?? null;
$org_id_utente = $_SESSION['organizzazione_id'] ?? $_SESSION['utente']['organizzazione_id'] ?? null;
$reparto_id_utente = $_SESSION['reparto_id'] ?? $_SESSION['utente']['reparto_id'] ?? null;

$ruolo_raw = trim($_SESSION['ruolo'] ?? $_SESSION['utente']['ruolo'] ?? '');
$ruolo_lower = strtolower(str_replace([' ', '-'], '_', $ruolo_raw));

$is_super_admin = $_SESSION['is_super_admin'] ?? $_SESSION['utente']['is_super_admin'] ?? false;
if (!$is_super_admin && in_array($ruolo_lower, ['super_admin', 'admin', 'superadmin'], true)) {
    $is_super_admin = true;
}
$is_capo_personale = in_array($ruolo_lower, ['capo_personale', 'capopersonale'], true);
$is_coordinatore = ($ruolo_lower === 'coordinatore');

if (empty($utente_id)) {
    header("Location: index.php");
    exit;
}

$utente_corrente_info = [];
$resUCorr = supabase_ct_request("staging_utenti?id=eq." . urlencode((string)$utente_id) . "&select=id,organizzazione_id,reparto_id,ruolo,squadra,nome");
if (!empty($resUCorr) && is_array($resUCorr)) {
    $org_id_utente = $resUCorr[0]['organizzazione_id'] ?? $org_id_utente;
    $reparto_id_utente = $resUCorr[0]['reparto_id'] ?? $reparto_id_utente;
    $utente_corrente_info = $resUCorr[0];
}

$org_selezionata = (isset($_GET['organizzazione_id']) && preg_match('/^[0-9a-fA-F-]{36}$/', $_GET['organizzazione_id']))
    ? $_GET['organizzazione_id']
    : (string)$org_id_utente;

$reparto_selezionato = (isset($_GET['reparto_id']) && preg_match('/^[0-9a-fA-F-]{36}$/', $_GET['reparto_id']))
    ? $_GET['reparto_id']
    : (string)$reparto_id_utente;

$mese = (isset($_GET['mese']) && preg_match('/^\d{4}-\d{2}$/', $_GET['mese']))
    ? $_GET['mese']
    : date('Y-m');

$queryBase = [
    'organizzazione_id' => $org_selezionata,
    'reparto_id' => $reparto_selezionato,
];
$buildUrl = static function (array $extra) use ($queryBase): string {
    $merged = array_filter(array_merge($queryBase, $extra), static fn($v) => $v !== null && $v !== '');
    return '?' . http_build_query($merged);
};

$messaggio = '';
$tipo_alert = '';

// Proposta di cambio turno dalla modale (stesse regole di cambi_turno.php)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['azione'] ?? '') === 'proponi_cambio') {
    $pianificazione_prop_id = trim($_POST['pianificazione_id'] ?? '');
    $utente_dest_id = trim($_POST['utente_destinatario_id'] ?? '');
    $note_proposta = trim($_POST['note'] ?? '');

    if ($pianificazione_prop_id !== '' && $utente_dest_id !== '') {
        $resTurnoProp = supabase_ct_request("pianificazione?id=eq." . urlencode($pianificazione_prop_id) . "&utente_id=eq." . urlencode((string)$utente_id) . "&select=*");
        if (!empty($resTurnoProp)) {
            $turnoProp = $resTurnoProp[0];
            $dataTurnoInizio = substr((string)$turnoProp['data_inizio'], 0, 10);

            $conflittoAssenzaDestinatario = false;
            $dettaglioAssenzaDest = '';

            $resAssenzeDest = supabase_ct_request("assenze?utente_id=eq." . urlencode($utente_dest_id) . "&stato=eq.approvato&select=*");
            if (is_array($resAssenzeDest)) {
                foreach ($resAssenzeDest as $ass) {
                    $dInizio = substr((string)($ass['data_inizio'] ?? ''), 0, 10);
                    $dFine = substr((string)($ass['data_fine'] ?? ''), 0, 10);
                    if ($dInizio !== '' && $dFine !== '' && $dataTurnoInizio >= $dInizio && $dataTurnoInizio <= $dFine) {
                        $conflittoAssenzaDestinatario = true;
                        $tipoAss = $ass['tipo_assenza'] ?? $ass['tipo'] ?? 'assenza';
                        $dettaglioAssenzaDest = ucfirst((string)$tipoAss) . " (dal " . date('d/m/Y', strtotime($dInizio)) . " al " . date('d/m/Y', strtotime($dFine)) . ")";
                        break;
                    }
                }
            }

            if ($conflittoAssenzaDestinatario) {
                $messaggio = "Impossibile inviare la proposta: nel giorno del turno ($dataTurnoInizio) il collega ha già un'assenza approvata: $dettaglioAssenzaDest.";
                $tipo_alert = "danger";
            } else {
                $datiCambio = [
                    'organizzazione_id' => $turnoProp['organizzazione_id'] ?? $org_id_utente,
                    'reparto_id' => $turnoProp['reparto_id'] ?? $reparto_id_utente,
                    'utente_proponente_id' => $utente_id,
                    'pianificazione_proponente_id' => $pianificazione_prop_id,
                    'utente_destinatario_id' => $utente_dest_id,
                    'stato' => 'in_attesa_collega',
                    'note' => $note_proposta !== '' ? $note_proposta : 'Proposta di cambio turno da calendario personale'
                ];
                $respIns = supabase_ct_request("cambi_turno", 'POST', $datiCambio);
                if ($respIns !== false) {
                    header("Location: calendario_personale.php" . $buildUrl(['mese' => $mese, 'msg' => 'cambio_inviato']));
                    exit;
                }
                $messaggio = "Errore durante l'inserimento nella tabella cambi_turno su Supabase.";
                $tipo_alert = "danger";
            }
        } else {
            $messaggio = "Turno non trovato o non appartenente al tuo utente.";
            $tipo_alert = "danger";
        }
    } else {
        $messaggio = "Seleziona un collega destinatario per proporre il cambio.";
        $tipo_alert = "danger";
    }
}

// Lookup organizzazioni (nome_struttura)
$mappaOrganizzazioni = [];
$resOrg = supabase_ct_request("organizzazioni?select=id,nome_struttura");
if (is_array($resOrg)) {
    foreach ($resOrg as $org) {
        if (!empty($org['id'])) {
            $nomeOrg = trim((string)($org['nome_struttura'] ?? ''));
            if ($nomeOrg !== '') {
                $mappaOrganizzazioni[(string)$org['id']] = $nomeOrg;
            }
        }
    }
}

// Lookup reparti (nome_reparto, nome_struttura)
$mappaReparti = [];
$resRep = supabase_ct_request("reparti?select=id,organizzazione_id,nome_reparto,nome_struttura");
if (is_array($resRep)) {
    foreach ($resRep as $rep) {
        if (!empty($rep['id'])) {
            $nomeRep = trim((string)($rep['nome_reparto'] ?? ''));
            if ($nomeRep !== '') {
                $mappaReparti[(string)$rep['id']] = $nomeRep;
            }
            $orgRepId = (string)($rep['organizzazione_id'] ?? '');
            $nomeStrRep = trim((string)($rep['nome_struttura'] ?? ''));
            if ($orgRepId !== '' && !isset($mappaOrganizzazioni[$orgRepId]) && $nomeStrRep !== '') {
                $mappaOrganizzazioni[$orgRepId] = $nomeStrRep;
            }
        }
    }
}

// Lookup tipologie_turno
$tipologieById = [];
$tipologieByCode = [];
$resTip = supabase_ct_request("tipologie_turno?select=id,organizzazione_id,reparto_id,nome_turno,codice_breve,orario_inizio,orario_fine,colore");
if (is_array($resTip)) {
    foreach ($resTip as $tip) {
        $tid = (string)($tip['id'] ?? '');
        if ($tid !== '') {
            $tipologieById[$tid] = $tip;
        }
        $cod = strtoupper(trim((string)($tip['codice_breve'] ?? '')));
        if ($cod !== '') {
            $tipologieByCode[$cod] = $tip;
        }
        $nomeT = strtoupper(trim((string)($tip['nome_turno'] ?? '')));
        if ($nomeT !== '') {
            $tipologieByCode[$nomeT] = $tip;
        }
    }
}

// Colleghi compatibili per ruolo nello stesso reparto
$rawRuoloUtente = $utente_corrente_info['ruolo'] ?? $ruolo_raw;
$mioRuoloNorm = normalizza_ruolo($rawRuoloUtente);
$colleghiCompatibili = [];
if (!empty($reparto_id_utente)) {
    $resColl = supabase_ct_request("staging_utenti?reparto_id=eq." . urlencode((string)$reparto_id_utente) . "&id=neq." . urlencode((string)$utente_id) . "&select=id,nome,ruolo,squadra&order=nome.asc");
    if (is_array($resColl)) {
        foreach ($resColl as $col) {
            if ($mioRuoloNorm !== '' && normalizza_ruolo($col['ruolo'] ?? '') === $mioRuoloNorm) {
                $colleghiCompatibili[] = $col;
            }
        }
    }
}

$inizioMese = $mese . '-01';
$fineMese = date('Y-m-t', strtotime($inizioMese));
$primoGiornoSettimana = (int)date('N', strtotime($inizioMese));
$giorniNelMese = (int)date('t', strtotime($inizioMese));

$mesePrec = date('Y-m', strtotime($inizioMese . ' -1 month'));
$meseSucc = date('Y-m', strtotime($inizioMese . ' +1 month'));

function protur_parse_dt($raw) {
    if (empty($raw)) {
        return null;
    }
    try {
        return (new DateTimeImmutable((string)$raw))->setTimezone(new DateTimeZone('Europe/Rome'));
    } catch (Throwable $e) {
        return null;
    }
}

function protur_risolvi_tipologia(array $row, array $byId, array $byCode): array {
    $tipoRaw = trim((string)($row['tipo_evento'] ?? ''));
    $tipoUpper = strtoupper($tipoRaw);
    if ($tipoRaw !== '' && isset($byId[$tipoRaw])) {
        return $byId[$tipoRaw];
    }
    if ($tipoUpper !== '' && isset($byCode[$tipoUpper])) {
        return $byCode[$tipoUpper];
    }
    return [
        'nome_turno' => $tipoRaw !== '' ? $tipoRaw : 'Turno',
        'codice_breve' => $tipoUpper !== '' ? $tipoUpper : 'T',
        'orario_inizio' => null,
        'orario_fine' => null,
        'colore' => '#64748b'
    ];
}

function protur_fetch_pianificazione_utente($utenteId, $startIso, $endIso, $orgId = '', $repartoId = '') {
    $query = "pianificazione?utente_id=eq." . urlencode((string)$utenteId)
        . "&data_inizio=gte." . urlencode($startIso)
        . "&data_inizio=lte." . urlencode($endIso);

    if ($orgId !== '') {
        $query .= "&organizzazione_id=eq." . urlencode($orgId);
    }
    if ($repartoId !== '') {
        $query .= "&reparto_id=eq." . urlencode($repartoId);
    }
    $query .= "&select=id,organizzazione_id,reparto_id,utente_id,data_inizio,data_fine,tipo_evento,stato,note&order=data_inizio.asc";

    $res = supabase_ct_request($query);
    return is_array($res) ? $res : [];
}

if (isset($_GET['format']) && $_GET['format'] === 'ics') {
    $tzRome = new DateTimeZone('Europe/Rome');
    $rangeStart = (new DateTimeImmutable('-7 days 00:00:00', $tzRome))->format(DateTimeInterface::ATOM);
    $rangeEnd = (new DateTimeImmutable('+120 days 23:59:59', $tzRome))->format(DateTimeInterface::ATOM);
    $rowsIcs = protur_fetch_pianificazione_utente($utente_id, $rangeStart, $rangeEnd, $org_selezionata, $reparto_selezionato);

    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="protur_turno_' . preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$utente_id) . '.ics"');

    echo "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//PRO-TUR//Turno Personale//IT\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\n";
    foreach ($rowsIcs as $row) {
        $dtS = protur_parse_dt($row['data_inizio'] ?? '');
        if (!$dtS instanceof DateTimeImmutable) {
            continue;
        }
        $dtE = protur_parse_dt($row['data_fine'] ?? '');
        $tip = protur_risolvi_tipologia($row, $tipologieById, $tipologieByCode);
        if (!$dtE instanceof DateTimeImmutable || $dtE <= $dtS) {
            $dtE = $dtS->modify('+6 hours');
        }
        $repRow = (string)($row['reparto_id'] ?? '');
        $nomeRepEv = $repRow !== '' ? ($mappaReparti[$repRow] ?? '') : '';
        $summary = ($tip['nome_turno'] ?? $tip['codice_breve'] ?? 'Turno') . ($nomeRepEv !== '' ? ' - ' . $nomeRepEv : '');
        $uid = md5((string)($row['id'] ?? ($utente_id . $dtS->format('c')))) . '@protur.it';

        echo "BEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTAMP:" . gmdate('Ymd\THis\Z') . "\r\n";
        echo "DTSTART;TZID=Europe/Rome:" . $dtS->format('Ymd\THis') . "\r\n";
        echo "DTEND;TZID=Europe/Rome:" . $dtE->format('Ymd\THis') . "\r\n";
        echo "SUMMARY:" . addcslashes($summary, ",;\\") . "\r\nEND:VEVENT\r\n";
    }
    echo "END:VCALENDAR\r\n";
    exit;
}

$tzRome = new DateTimeZone('Europe/Rome');
$startMonthIso = (new DateTimeImmutable($inizioMese . ' 00:00:00', $tzRome))->format(DateTimeInterface::ATOM);
$endMonthIso = (new DateTimeImmutable($fineMese . ' 23:59:59', $tzRome))->format(DateTimeInterface::ATOM);

$rowsMese = protur_fetch_pianificazione_utente($utente_id, $startMonthIso, $endMonthIso, $org_selezionata, $reparto_selezionato);

$filtroApplicatoConEsitoVuoto = false;
if (empty($rowsMese) && ($org_selezionata !== '' || $reparto_selezionato !== '')) {
    $rowsFallback = protur_fetch_pianificazione_utente($utente_id, $startMonthIso, $endMonthIso, '', '');
    if (!empty($rowsFallback)) {
        $filtroApplicatoConEsitoVuoto = true;
    }
}

$turniPerGiorno = [];
foreach ($rowsMese as $row) {
    $dtS = protur_parse_dt($row['data_inizio'] ?? '');
    if (!$dtS instanceof DateTimeImmutable) {
        continue;
    }
    $dtE = protur_parse_dt($row['data_fine'] ?? '');
    $tip = protur_risolvi_tipologia($row, $tipologieById, $tipologieByCode);
    $row['_dt_start'] = $dtS;
    $row['_dt_end'] = $dtE;
    $row['_tipologia'] = $tip;
    $turniPerGiorno[$dtS->format('Y-m-d')][] = $row;
}

$mesiIt = [
    '01' => 'Gennaio', '02' => 'Febbraio', '03' => 'Marzo', '04' => 'Aprile',
    '05' => 'Maggio', '06' => 'Giugno', '07' => 'Luglio', '08' => 'Agosto',
    '09' => 'Settembre', '10' => 'Ottobre', '11' => 'Novembre', '12' => 'Dicembre',
];
[$annoSel, $meseSel] = explode('-', $mese);
$titoloMeseIt = ($mesiIt[$meseSel] ?? $meseSel) . ' ' . $annoSel;

$nomeOperatore = (string)($utente_corrente_info['nome'] ?? ($_SESSION['utente']['nome'] ?? $utente_id));
$ruoloOperatore = (string)($utente_corrente_info['ruolo'] ?? $ruolo_raw);
$nomeStrutturaHeader = $org_selezionata !== '' ? ($mappaOrganizzazioni[$org_selezionata] ?? 'Struttura non censita') : 'Non assegnata';
$nomeRepartoHeader = $reparto_selezionato !== '' ? ($mappaReparti[$reparto_selezionato] ?? 'Reparto non censito') : 'Non assegnato';
$puoProporreCambio = (!$is_coordinatore && !$is_super_admin && !$is_capo_personale);
$oggiStr = date('Y-m-d');
$giornoDefault = (substr($oggiStr, 0, 7) === $mese) ? $oggiStr : ($mese . '-01');
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Turno Personale - PRO-TUR</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        :root {
            --gcal-bg: #ffffff;
            --gcal-border: #dadce0;
            --gcal-text: #1f1f1f;
            --gcal-muted: #5f6368;
            --gcal-blue: #1a73e8;
            --gcal-blue-soft: #e8f0fe;
        }
        body { background-color: var(--gcal-bg); color: var(--gcal-text); padding-bottom: 72px; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }

        /* Top bar stile Google Calendar */
        .gcal-topbar { position: sticky; top: 0; z-index: 1020; background: #fff; border-bottom: 1px solid var(--gcal-border); padding: 8px 12px; }
        .gcal-month-btn { font-weight: 600; font-size: 1rem; color: var(--gcal-text); text-decoration: none; display: inline-flex; align-items: center; gap: 6px; padding: 4px 8px; border-radius: 8px; }
        .gcal-month-btn:hover { background: #f1f3f4; }

        /* Griglia mensile compatta stile Google Calendar mobile */
        .gcal-weekdays { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); text-align: center; font-size: 0.72rem; font-weight: 600; color: var(--gcal-muted); padding: 6px 4px; border-bottom: 1px solid var(--gcal-border); }
        .gcal-month-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); border-bottom: 1px solid var(--gcal-border); }
        .gcal-day-cell { min-height: 66px; border-right: 1px solid #f1f3f4; border-bottom: 1px solid #f1f3f4; padding: 3px 2px; display: flex; flex-direction: column; align-items: center; gap: 2px; cursor: pointer; background: #fff; transition: background 0.12s; }
        .gcal-day-cell:nth-child(7n) { border-right: none; }
        .gcal-day-cell.empty { background: #fafafa; cursor: default; }
        .gcal-day-num { width: 26px; height: 26px; border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; font-size: 0.8rem; font-weight: 600; color: var(--gcal-text); }
        .gcal-day-cell.is-today .gcal-day-num { background: var(--gcal-blue); color: #fff; }
        .gcal-day-cell.is-selected:not(.is-today) .gcal-day-num { background: var(--gcal-blue-soft); color: var(--gcal-blue); }

        /* Pillole colorate piene stile Google Calendar */
        .gcal-pill { width: 100%; border-radius: 4px; padding: 1px 4px; font-size: 0.68rem; font-weight: 600; color: #fff; line-height: 1.3; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; text-align: center; }

        /* Pannello giornaliero sottostante (stile agenda Google Calendar mobile) */
        .gcal-day-sheet { background: #fff; padding: 12px 14px; }
        .gcal-event-card { display: flex; align-items: stretch; gap: 12px; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--gcal-border); background: #fff; cursor: pointer; }
        .gcal-event-bar { width: 5px; border-radius: 999px; flex-shrink: 0; }

        @media (min-width: 768px) {
            body { background: #f8fafc; padding-bottom: 32px; }
            .gcal-wrap { max-width: 1120px; margin: 16px auto; border: 1px solid var(--gcal-border); border-radius: 12px; overflow: hidden; background: #fff; }
            .gcal-day-cell { min-height: 108px; align-items: stretch; padding: 5px; }
            .gcal-day-num { margin-bottom: 2px; }
            .gcal-pill { font-size: 0.78rem; padding: 3px 7px; text-align: left; border-radius: 6px; }
        }
    </style>
</head>
<body>

<div class="gcal-topbar d-flex justify-content-between align-items-center gap-2">
    <div class="d-flex align-items-center gap-1">
        <a class="btn btn-sm btn-light border-0" href="dashboard.php" title="Dashboard"><i class="bi bi-hospital"></i></a>
        <a class="btn btn-sm btn-light rounded-circle" href="<?php echo htmlspecialchars($buildUrl(['mese' => $mesePrec])); ?>" aria-label="Mese precedente"><i class="bi bi-chevron-left"></i></a>
        <span class="gcal-month-btn"><?php echo htmlspecialchars($titoloMeseIt); ?></span>
        <a class="btn btn-sm btn-light rounded-circle" href="<?php echo htmlspecialchars($buildUrl(['mese' => $meseSucc])); ?>" aria-label="Mese successivo"><i class="bi bi-chevron-right"></i></a>
    </div>
    <div class="d-flex align-items-center gap-1">
        <a class="btn btn-sm btn-outline-secondary" href="planner.php" title="Planner reparto"><i class="bi bi-table"></i></a>
        <a class="btn btn-sm btn-outline-success" href="<?php echo htmlspecialchars($buildUrl(['format' => 'ics'])); ?>" title="Esporta ICS"><i class="bi bi-calendar-plus"></i></a>
        <button class="btn btn-sm btn-outline-dark" type="button" data-bs-toggle="offcanvas" data-bs-target="#infoMenu" aria-label="Info operatore"><i class="bi bi-person-badge"></i></button>
    </div>
</div>

<div class="gcal-wrap">
    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'cambio_inviato'): ?>
        <div class="alert alert-success rounded-0 mb-0 py-2 small">Proposta di cambio turno inviata con successo al collega.</div>
    <?php endif; ?>
    <?php if ($messaggio !== ''): ?>
        <div class="alert alert-<?php echo htmlspecialchars($tipo_alert); ?> rounded-0 mb-0 py-2 small"><?php echo htmlspecialchars($messaggio); ?></div>
    <?php endif; ?>
    <?php if ($filtroApplicatoConEsitoVuoto): ?>
        <div class="alert alert-info rounded-0 mb-0 py-2 small">
            Nessun turno con i filtri attuali; risultano turni su altro reparto.
            <a class="alert-link ms-1" href="?mese=<?php echo urlencode($mese); ?>">Mostra tutti</a>
        </div>
    <?php endif; ?>

    <div class="gcal-weekdays">
        <div>LUN</div><div>MAR</div><div>MER</div><div>GIO</div><div>VEN</div><div>SAB</div><div>DOM</div>
    </div>

    <div class="gcal-month-grid" id="gcalGrid">
        <?php for ($i = 1; $i < $primoGiornoSettimana; $i++): ?>
            <div class="gcal-day-cell empty"></div>
        <?php endfor; ?>

        <?php for ($day = 1; $day <= $giorniNelMese; $day++): ?>
            <?php
                $dataStr = sprintf('%s-%02d', $mese, $day);
                $isToday = ($dataStr === $oggiStr);
                $isSelected = ($dataStr === $giornoDefault);
                $eventi = $turniPerGiorno[$dataStr] ?? [];
            ?>
            <div class="gcal-day-cell <?php echo $isToday ? 'is-today' : ''; ?> <?php echo $isSelected ? 'is-selected' : ''; ?>"
                 data-date="<?php echo htmlspecialchars($dataStr); ?>">
                <span class="gcal-day-num"><?php echo $day; ?></span>
                <?php foreach ($eventi as $ev): ?>
                    <?php
                        /** @var DateTimeImmutable $dtS */
                        $dtS = $ev['_dt_start'];
                        /** @var ?DateTimeImmutable $dtE */
                        $dtE = $ev['_dt_end'];
                        $tip = $ev['_tipologia'];
                        $codiceBreve = trim((string)($tip['codice_breve'] ?? ''));
                        $nomeTurno = trim((string)($tip['nome_turno'] ?? ''));
                        $colore = trim((string)($tip['colore'] ?? '#64748b'));
                        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $colore)) {
                            $colore = '#64748b';
                        }
                        $orarioTipIni = !empty($tip['orario_inizio']) ? substr((string)$tip['orario_inizio'], 0, 5) : '';
                        $orarioTipFin = !empty($tip['orario_fine']) ? substr((string)$tip['orario_fine'], 0, 5) : '';
                        $orarioStr = ($orarioTipIni !== '' && $orarioTipFin !== '')
                            ? $orarioTipIni . ' - ' . $orarioTipFin
                            : $dtS->format('H:i') . ($dtE instanceof DateTimeImmutable ? ' - ' . $dtE->format('H:i') : '');
                        $orgRow = (string)($ev['organizzazione_id'] ?? '');
                        $repRow = (string)($ev['reparto_id'] ?? '');
                        $orgLabel = $orgRow !== '' ? ($mappaOrganizzazioni[$orgRow] ?? 'Struttura non censita') : '-';
                        $repLabel = $repRow !== '' ? ($mappaReparti[$repRow] ?? 'Reparto non censito') : '-';
                        $labelChip = $codiceBreve !== '' ? $codiceBreve : ($nomeTurno !== '' ? $nomeTurno : 'TURNO');
                        $scambiabile = $puoProporreCambio && !in_array(strtoupper($codiceBreve), ['R', 'RP', 'F', 'MAL', '104', 'PE'], true);
                    ?>
                    <div class="gcal-pill"
                         style="background-color: <?php echo htmlspecialchars($colore); ?>;"
                         data-ev-id="<?php echo htmlspecialchars((string)$ev['id']); ?>"
                         data-scambiabile="<?php echo $scambiabile ? '1' : '0'; ?>"
                         data-data="<?php echo htmlspecialchars($dtS->format('Y-m-d')); ?>"
                         data-titolo="<?php echo htmlspecialchars($nomeTurno !== '' ? $nomeTurno : $labelChip); ?>"
                         data-codice="<?php echo htmlspecialchars($labelChip); ?>"
                         data-colore="<?php echo htmlspecialchars($colore); ?>"
                         data-orario="<?php echo htmlspecialchars($orarioStr); ?>"
                         data-stato="<?php echo htmlspecialchars((string)($ev['stato'] ?? '')); ?>"
                         data-org="<?php echo htmlspecialchars($orgLabel); ?>"
                         data-reparto="<?php echo htmlspecialchars($repLabel); ?>"
                         data-note="<?php echo htmlspecialchars((string)($ev['note'] ?? '')); ?>">
                        <?php echo htmlspecialchars($labelChip); ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endfor; ?>
    </div>

    <div class="gcal-day-sheet">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <span class="fw-bold small text-uppercase text-muted" id="selectedDayLabel">Giorno <?php echo htmlspecialchars($giornoDefault); ?></span>
            <a class="small text-decoration-none" href="cambi_turno.php">Bacheca cambi</a>
        </div>
        <div id="selectedDayEvents" class="d-flex flex-column gap-2"></div>
    </div>
</div>

<div class="offcanvas offcanvas-end" tabindex="-1" id="infoMenu">
    <div class="offcanvas-header border-bottom">
        <h5 class="offcanvas-title fw-bold">PRO-TUR</h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
    </div>
    <div class="offcanvas-body">
        <p class="mb-1"><strong>Operatore:</strong> <?php echo htmlspecialchars($nomeOperatore); ?></p>
        <p class="mb-1"><strong>Ruolo:</strong> <?php echo htmlspecialchars($ruoloOperatore ?: '-'); ?></p>
        <p class="mb-1"><strong>Struttura:</strong> <?php echo htmlspecialchars($nomeStrutturaHeader); ?></p>
        <p class="mb-3"><strong>Reparto:</strong> <?php echo htmlspecialchars($nomeRepartoHeader); ?></p>
        <hr>
        <div class="d-grid gap-2">
            <a class="btn btn-outline-secondary btn-sm" href="dashboard.php">Dashboard</a>
            <a class="btn btn-outline-secondary btn-sm" href="planner.php">Planner Mensile</a>
            <a class="btn btn-outline-secondary btn-sm" href="ferie.php">Ferie e Assenze</a>
            <a class="btn btn-outline-secondary btn-sm" href="cambi_turno.php">Cambi Turno</a>
            <a class="btn btn-outline-danger btn-sm" href="logout.php">Logout</a>
        </div>
    </div>
</div>

<div class="modal fade" id="dettaglioTurnoModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-fullscreen-sm-down">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modalTitolo">Dettaglio turno</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body">
                <p class="mb-1"><strong>Turno:</strong> <span id="mTurno"></span></p>
                <p class="mb-1"><strong>Data:</strong> <span id="mData"></span></p>
                <p class="mb-1"><strong>Orario:</strong> <span id="mOrario"></span></p>
                <p class="mb-1"><strong>Stato:</strong> <span id="mStato"></span></p>
                <p class="mb-1"><strong>Struttura:</strong> <span id="mOrg"></span></p>
                <p class="mb-1"><strong>Reparto:</strong> <span id="mReparto"></span></p>
                <div class="mb-3">
                    <strong>Note:</strong>
                    <div id="mNote" class="p-2 mt-1 rounded bg-light border small text-break">-</div>
                </div>

                <hr>
                <div id="boxCambioTurno" class="d-none">
                    <h6 class="fw-bold mb-2"><i class="bi bi-arrow-left-right"></i> Proponi cambio turno</h6>
                    <form method="POST" action="<?php echo htmlspecialchars($buildUrl(['mese' => $mese])); ?>">
                        <input type="hidden" name="azione" value="proponi_cambio">
                        <input type="hidden" name="pianificazione_id" id="cambioPianificazioneId" value="">
                        <div class="mb-2">
                            <label for="utente_destinatario_id" class="form-label small fw-bold">Collega di pari ruolo (<?php echo htmlspecialchars($mioRuoloNorm); ?>)</label>
                            <select class="form-select" id="utente_destinatario_id" name="utente_destinatario_id" required>
                                <option value="">-- Seleziona collega --</option>
                                <?php foreach ($colleghiCompatibili as $c): ?>
                                    <option value="<?php echo htmlspecialchars((string)$c['id']); ?>">
                                        <?php echo htmlspecialchars((string)$c['nome']); ?> (<?php echo htmlspecialchars(normalizza_ruolo($c['ruolo'] ?? '')); ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="note_cambio" class="form-label small fw-bold">Motivazione / Note</label>
                            <input type="text" class="form-control" id="note_cambio" name="note" placeholder="Es. Motivi personali">
                        </div>
                        <button type="submit" class="btn btn-primary w-100 fw-bold">
                            <i class="bi bi-send"></i> Invia proposta di cambio
                        </button>
                    </form>
                </div>
                <div id="boxCambioNonDisponibile" class="small text-muted d-none">
                    Cambio non disponibile per questo turno o per il tuo ruolo.
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
const modalInstance = new bootstrap.Modal(document.getElementById('dettaglioTurnoModal'));
const eventsContainer = document.getElementById('selectedDayEvents');
const labelEl = document.getElementById('selectedDayLabel');

function openTurnoModal(ev) {
    const titolo = ev.dataset.titolo || ev.dataset.codice || '';
    document.getElementById('modalTitolo').textContent = 'Dettaglio ' + titolo;
    document.getElementById('mTurno').textContent = titolo + (ev.dataset.codice ? ' (' + ev.dataset.codice + ')' : '');
    document.getElementById('mData').textContent = ev.dataset.data || '';
    document.getElementById('mOrario').textContent = ev.dataset.orario || '-';
    document.getElementById('mStato').textContent = ev.dataset.stato || '-';
    document.getElementById('mOrg').textContent = ev.dataset.org || '-';
    document.getElementById('mReparto').textContent = ev.dataset.reparto || '-';
    document.getElementById('mNote').textContent = (ev.dataset.note && ev.dataset.note.trim() !== '') ? ev.dataset.note : '-';
    document.getElementById('cambioPianificazioneId').value = ev.dataset.evId || '';

    const boxForm = document.getElementById('boxCambioTurno');
    const boxMsg = document.getElementById('boxCambioNonDisponibile');
    if (ev.dataset.scambiabile === '1') {
        boxForm.classList.remove('d-none');
        boxMsg.classList.add('d-none');
    } else {
        boxForm.classList.add('d-none');
        boxMsg.classList.remove('d-none');
    }
    modalInstance.show();
}

function renderDaySheet(cell) {
    const dateStr = cell.dataset.date;
    if (!dateStr) return;
    document.querySelectorAll('.gcal-day-cell.is-selected').forEach(c => c.classList.remove('is-selected'));
    cell.classList.add('is-selected');
    labelEl.textContent = 'Turni del ' + dateStr;

    const pills = Array.from(cell.querySelectorAll('.gcal-pill'));
    eventsContainer.innerHTML = '';
    if (!pills.length) {
        eventsContainer.innerHTML = '<div class="text-muted small py-2">Nessun turno pianificato.</div>';
        return;
    }
    pills.forEach(p => {
        const card = document.createElement('div');
        card.className = 'gcal-event-card';
        const bar = document.createElement('div');
        bar.className = 'gcal-event-bar';
        bar.style.backgroundColor = p.dataset.colore || '#64748b';

        const info = document.createElement('div');
        info.className = 'flex-grow-1';
        const titolo = p.dataset.titolo || '';
        const codice = p.dataset.codice || '';
        const orario = p.dataset.orario || '-';
        const reparto = p.dataset.reparto || '-';
        const struttura = p.dataset.org || '-';
        const note = (p.dataset.note || '').trim();

        const titleEl = document.createElement('div');
        titleEl.className = 'fw-bold small';
        titleEl.textContent = codice ? `${titolo} (${codice})` : titolo;

        const metaEl = document.createElement('div');
        metaEl.className = 'text-muted small';
        metaEl.textContent = `${orario} · ${reparto} · ${struttura}`;

        info.appendChild(titleEl);
        info.appendChild(metaEl);

        if (note !== '') {
            const noteEl = document.createElement('div');
            noteEl.className = 'small text-dark mt-1 text-break';
            noteEl.textContent = `Note: ${note}`;
            info.appendChild(noteEl);
        }

        card.appendChild(bar);
        card.appendChild(info);
        card.addEventListener('click', () => openTurnoModal(p));
        eventsContainer.appendChild(card);
    });
}

document.querySelectorAll('.gcal-day-cell:not(.empty)').forEach(cell => {
    cell.addEventListener('click', (e) => {
        renderDaySheet(cell);
        const pill = e.target.closest('.gcal-pill');
        if (pill && window.innerWidth >= 768) {
            openTurnoModal(pill);
        }
    });
});

const initialCell = document.querySelector('.gcal-day-cell.is-selected') || document.querySelector('.gcal-day-cell:not(.empty)');
if (initialCell) renderDaySheet(initialCell);
</script>
</body>
</html>
