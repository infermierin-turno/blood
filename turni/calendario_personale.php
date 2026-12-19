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

$vista = (isset($_GET['vista']) && in_array($_GET['vista'], ['lista', 'griglia'], true))
    ? $_GET['vista']
    : 'lista';

$queryBase = [
    'organizzazione_id' => $org_selezionata,
    'reparto_id' => $reparto_selezionato,
];
$buildUrl = static function (array $extra) use ($queryBase, $vista): string {
    $merged = array_filter(array_merge(['vista' => $vista], $queryBase, $extra), static fn($v) => $v !== null && $v !== '');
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
$conteggiCodici = [];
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
    $codStat = strtoupper(trim((string)($tip['codice_breve'] ?? $row['tipo_evento'] ?? 'T')));
    $conteggiCodici[$codStat] = ($conteggiCodici[$codStat] ?? 0) + 1;
}

$giorniSettimanaIt = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Gio', 5 => 'Ven', 6 => 'Sab', 7 => 'Dom'];
$nomeOperatore = (string)($utente_corrente_info['nome'] ?? ($_SESSION['utente']['nome'] ?? $utente_id));
$ruoloOperatore = (string)($utente_corrente_info['ruolo'] ?? $ruolo_raw);
$nomeStrutturaHeader = $org_selezionata !== '' ? ($mappaOrganizzazioni[$org_selezionata] ?? 'Struttura non censita') : 'Non assegnata';
$nomeRepartoHeader = $reparto_selezionato !== '' ? ($mappaReparti[$reparto_selezionato] ?? 'Reparto non censito') : 'Non assegnato';
$puoProporreCambio = (!$is_coordinatore && !$is_super_admin && !$is_capo_personale);
$oggiStr = date('Y-m-d');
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
        :root { --surface: #ffffff; --bg: #f1f5f9; --text: #0f172a; --muted: #64748b; }
        body { background-color: var(--bg); color: var(--text); padding-bottom: 84px; -webkit-tap-highlight-color: transparent; }
        .card { border: none; border-radius: 14px; box-shadow: 0 2px 12px rgba(15, 23, 42, 0.06); background: var(--surface); }
        .kpi-strip { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 4px; scrollbar-width: none; }
        .kpi-strip::-webkit-scrollbar { display: none; }
        .kpi-pill { flex: 0 0 auto; background: #fff; border: 1px solid #e2e8f0; border-radius: 999px; padding: 6px 12px; font-size: 0.8rem; font-weight: 600; white-space: nowrap; }

        /* Vista mobile-first: agenda giornaliera touch-friendly */
        .agenda-row { display: flex; align-items: center; gap: 12px; padding: 12px 14px; border-bottom: 1px solid #e2e8f0; cursor: pointer; transition: background 0.15s; }
        .agenda-row:last-child { border-bottom: none; }
        .agenda-row:active { background: #f8fafc; }
        .agenda-row.is-today { background: #eff6ff; border-left: 4px solid #0d6efd; padding-left: 10px; }
        .agenda-row.is-empty { opacity: 0.65; }
        .agenda-date { width: 52px; flex-shrink: 0; text-align: center; }
        .agenda-day-num { font-size: 1.15rem; font-weight: 700; line-height: 1.1; }
        .agenda-day-name { font-size: 0.72rem; text-transform: uppercase; color: var(--muted); font-weight: 600; }
        .agenda-chips { display: flex; flex-wrap: wrap; gap: 6px; flex: 1; min-width: 0; }

        /* Vista griglia mensile (tablet/desktop o switch esplicito) */
        .cal-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 5px; }
        .cal-head { font-weight: 600; text-align: center; padding: 6px 2px; background: #e2e8f0; border-radius: 6px; font-size: 0.78rem; }
        .cal-cell { min-height: 96px; border: 1px solid #e2e8f0; border-radius: 8px; padding: 5px; background: #fff; display: flex; flex-direction: column; gap: 4px; }
        .cal-cell.empty { background: #f8fafc; border-style: dashed; }
        .cal-cell.today { border-color: #0d6efd; box-shadow: inset 0 0 0 1px #0d6efd; }
        .cal-day-num { font-size: 0.78rem; font-weight: 700; color: #334155; }

        .turno-chip { display: inline-flex; align-items: center; gap: 5px; font-size: 0.8rem; padding: 5px 9px; border-radius: 8px; line-height: 1.2; cursor: pointer; color: #fff; font-weight: 600; border: 0; text-align: left; }
        .cal-cell .turno-chip { width: 100%; padding: 4px 6px; font-size: 0.76rem; }

        /* Bottom bar mobile per navigazione mese veloce */
        .mobile-month-bar { position: fixed; bottom: 0; left: 0; right: 0; z-index: 1030; background: rgba(255,255,255,0.96); backdrop-filter: blur(8px); border-top: 1px solid #cbd5e1; padding: 8px 12px env(safe-area-inset-bottom); }
        @media (min-width: 768px) {
            .mobile-month-bar { display: none; }
            body { padding-bottom: 40px; }
        }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-3 sticky-top">
    <div class="container-fluid">
        <a class="navbar-brand fw-bold fs-6" href="dashboard.php"><i class="bi bi-hospital"></i> PRO-TUR</a>
        <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-label="Menu">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="navbarNav">
            <ul class="navbar-nav ms-auto">
                <li class="nav-item"><a class="nav-link" href="dashboard.php">Dashboard</a></li>
                <li class="nav-item"><a class="nav-link" href="planner.php">Planner Mensile</a></li>
                <li class="nav-item"><a class="nav-link active" href="calendario_personale.php">Turno Personale</a></li>
                <li class="nav-item"><a class="nav-link" href="ferie.php">Ferie e Assenze</a></li>
                <li class="nav-item"><a class="nav-link" href="cambi_turno.php">Cambi Turno</a></li>
                <li class="nav-item"><a class="nav-link text-danger" href="logout.php">Logout</a></li>
            </ul>
        </div>
    </div>
</nav>

<div class="container-fluid px-3 px-md-4">
    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'cambio_inviato'): ?>
        <div class="alert alert-success py-2 small shadow-sm">Proposta di cambio turno inviata con successo al collega.</div>
    <?php endif; ?>
    <?php if ($messaggio !== ''): ?>
        <div class="alert alert-<?php echo htmlspecialchars($tipo_alert); ?> py-2 small shadow-sm"><?php echo htmlspecialchars($messaggio); ?></div>
    <?php endif; ?>
    <?php if ($filtroApplicatoConEsitoVuoto): ?>
        <div class="alert alert-info py-2 small shadow-sm">
            Nessun turno nel mese con i filtri attuali, ma risultano turni su altro reparto.
            <a class="alert-link ms-1" href="?mese=<?php echo urlencode($mese); ?>&vista=<?php echo urlencode($vista); ?>">Mostra tutti</a>
        </div>
    <?php endif; ?>

    <div class="card p-3 mb-3">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
            <div>
                <h1 class="h5 mb-1 fw-bold text-dark"><i class="bi bi-calendar3 text-primary"></i> <?php echo htmlspecialchars($nomeOperatore); ?></h1>
                <div class="small text-muted">
                    <span><?php echo htmlspecialchars($ruoloOperatore ?: '-'); ?></span> ·
                    <span><?php echo htmlspecialchars($nomeRepartoHeader); ?></span> ·
                    <span class="d-none d-sm-inline"><?php echo htmlspecialchars($nomeStrutturaHeader); ?></span>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <div class="btn-group btn-group-sm" role="group" aria-label="Vista calendario">
                    <a class="btn <?php echo $vista === 'lista' ? 'btn-dark' : 'btn-outline-dark'; ?>" href="<?php echo htmlspecialchars($buildUrl(['mese' => $mese, 'vista' => 'lista'])); ?>">
                        <i class="bi bi-list-ul"></i> Agenda
                    </a>
                    <a class="btn <?php echo $vista === 'griglia' ? 'btn-dark' : 'btn-outline-dark'; ?>" href="<?php echo htmlspecialchars($buildUrl(['mese' => $mese, 'vista' => 'griglia'])); ?>">
                        <i class="bi bi-grid-3x3"></i> Mese
                    </a>
                </div>
                <a class="btn btn-outline-secondary btn-sm d-none d-md-inline-flex align-items-center" href="<?php echo htmlspecialchars($buildUrl(['mese' => $mesePrec])); ?>"><i class="bi bi-chevron-left"></i></a>
                <span class="btn btn-primary btn-sm disabled"><?php echo htmlspecialchars($mese); ?></span>
                <a class="btn btn-outline-secondary btn-sm d-none d-md-inline-flex align-items-center" href="<?php echo htmlspecialchars($buildUrl(['mese' => $meseSucc])); ?>"><i class="bi bi-chevron-right"></i></a>
                <a class="btn btn-success btn-sm" href="<?php echo htmlspecialchars($buildUrl(['format' => 'ics'])); ?>"><i class="bi bi-calendar-plus"></i> .ICS</a>
            </div>
        </div>

        <?php if (!empty($conteggiCodici)): ?>
            <div class="kpi-strip mt-3">
                <?php foreach ($conteggiCodici as $cod => $cnt): ?>
                    <span class="kpi-pill"><?php echo htmlspecialchars($cod); ?>: <?php echo (int)$cnt; ?></span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($vista === 'lista'): ?>
        <div class="card overflow-hidden">
            <div class="d-flex justify-content-between align-items-center px-3 py-2 bg-light border-bottom small">
                <span class="fw-semibold text-muted">Tocca un turno per dettagli o cambio</span>
                <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" id="btnToggleEmpty">Nascondi giorni vuoti</button>
            </div>
            <?php for ($day = 1; $day <= $giorniNelMese; $day++): ?>
                <?php
                    $dataStr = sprintf('%s-%02d', $mese, $day);
                    $dow = (int)date('N', strtotime($dataStr));
                    $isToday = ($dataStr === $oggiStr);
                    $eventi = $turniPerGiorno[$dataStr] ?? [];
                    $isEmpty = empty($eventi);
                ?>
                <div class="agenda-row <?php echo $isToday ? 'is-today' : ''; ?> <?php echo $isEmpty ? 'is-empty empty-day-row' : ''; ?>">
                    <div class="agenda-date">
                        <div class="agenda-day-num <?php echo $dow === 7 ? 'text-danger' : ''; ?>"><?php echo $day; ?></div>
                        <div class="agenda-day-name"><?php echo $giorniSettimanaIt[$dow]; ?></div>
                    </div>
                    <div class="agenda-chips">
                        <?php if ($isEmpty): ?>
                            <span class="text-muted small">Nessun turno</span>
                        <?php else: ?>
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
                                <button type="button"
                                        class="turno-chip"
                                        style="background-color: <?php echo htmlspecialchars($colore); ?>;"
                                        data-bs-toggle="modal"
                                        data-bs-target="#dettaglioTurnoModal"
                                        data-pianificazione-id="<?php echo htmlspecialchars((string)$ev['id']); ?>"
                                        data-scambiabile="<?php echo $scambiabile ? '1' : '0'; ?>"
                                        data-data="<?php echo htmlspecialchars($dtS->format('Y-m-d')); ?>"
                                        data-titolo="<?php echo htmlspecialchars($nomeTurno !== '' ? $nomeTurno : $labelChip); ?>"
                                        data-codice="<?php echo htmlspecialchars($labelChip); ?>"
                                        data-orario="<?php echo htmlspecialchars($orarioStr); ?>"
                                        data-stato="<?php echo htmlspecialchars((string)($ev['stato'] ?? '')); ?>"
                                        data-org="<?php echo htmlspecialchars($orgLabel); ?>"
                                        data-reparto="<?php echo htmlspecialchars($repLabel); ?>"
                                        data-note="<?php echo htmlspecialchars((string)($ev['note'] ?? '')); ?>">
                                    <span><?php echo htmlspecialchars($labelChip); ?></span>
                                    <span class="opacity-75 fw-normal"><?php echo htmlspecialchars($orarioStr); ?></span>
                                </button>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endfor; ?>
        </div>
    <?php else: ?>
        <div class="card p-2 p-md-3">
            <div class="cal-grid mb-2">
                <?php foreach (['Lun', 'Mar', 'Mer', 'Gio', 'Ven', 'Sab', 'Dom'] as $d): ?>
                    <div class="cal-head"><?php echo $d; ?></div>
                <?php endforeach; ?>
            </div>
            <div class="cal-grid">
                <?php for ($i = 1; $i < $primoGiornoSettimana; $i++): ?>
                    <div class="cal-cell empty"></div>
                <?php endfor; ?>
                <?php for ($day = 1; $day <= $giorniNelMese; $day++): ?>
                    <?php
                        $dataStr = sprintf('%s-%02d', $mese, $day);
                        $isToday = ($dataStr === $oggiStr);
                        $eventi = $turniPerGiorno[$dataStr] ?? [];
                    ?>
                    <div class="cal-cell <?php echo $isToday ? 'today' : ''; ?>">
                        <div class="cal-day-num"><?php echo $day; ?></div>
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
                            <button type="button"
                                    class="turno-chip"
                                    style="background-color: <?php echo htmlspecialchars($colore); ?>;"
                                    data-bs-toggle="modal"
                                    data-bs-target="#dettaglioTurnoModal"
                                    data-pianificazione-id="<?php echo htmlspecialchars((string)$ev['id']); ?>"
                                    data-scambiabile="<?php echo $scambiabile ? '1' : '0'; ?>"
                                    data-data="<?php echo htmlspecialchars($dtS->format('Y-m-d')); ?>"
                                    data-titolo="<?php echo htmlspecialchars($nomeTurno !== '' ? $nomeTurno : $labelChip); ?>"
                                    data-codice="<?php echo htmlspecialchars($labelChip); ?>"
                                    data-orario="<?php echo htmlspecialchars($orarioStr); ?>"
                                    data-stato="<?php echo htmlspecialchars((string)($ev['stato'] ?? '')); ?>"
                                    data-org="<?php echo htmlspecialchars($orgLabel); ?>"
                                    data-reparto="<?php echo htmlspecialchars($repLabel); ?>"
                                    data-note="<?php echo htmlspecialchars((string)($ev['note'] ?? '')); ?>">
                                <?php echo htmlspecialchars($labelChip); ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                <?php endfor; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<div class="mobile-month-bar d-flex justify-content-between align-items-center gap-2">
    <a class="btn btn-outline-secondary btn-sm flex-fill" href="<?php echo htmlspecialchars($buildUrl(['mese' => $mesePrec])); ?>">
        <i class="bi bi-chevron-left"></i> Prec
    </a>
    <span class="fw-bold small px-2"><?php echo htmlspecialchars($mese); ?></span>
    <a class="btn btn-outline-secondary btn-sm flex-fill" href="<?php echo htmlspecialchars($buildUrl(['mese' => $meseSucc])); ?>">
        Succ <i class="bi bi-chevron-right"></i>
    </a>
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
                <p class="mb-3"><strong>Note:</strong> <span id="mNote"></span></p>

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
const modalEl = document.getElementById('dettaglioTurnoModal');
modalEl.addEventListener('show.bs.modal', (event) => {
    const target = event.relatedTarget;
    if (!target) return;
    const titolo = target.dataset.titolo || target.dataset.codice || '';
    document.getElementById('modalTitolo').textContent = 'Dettaglio ' + titolo;
    document.getElementById('mTurno').textContent = titolo + (target.dataset.codice ? ' (' + target.dataset.codice + ')' : '');
    document.getElementById('mData').textContent = target.dataset.data || '';
    document.getElementById('mOrario').textContent = target.dataset.orario || '-';
    document.getElementById('mStato').textContent = target.dataset.stato || '-';
    document.getElementById('mOrg').textContent = target.dataset.org || '-';
    document.getElementById('mReparto').textContent = target.dataset.reparto || '-';
    document.getElementById('mNote').textContent = target.dataset.note || '-';

    const scambiabile = target.dataset.scambiabile === '1';
    const boxForm = document.getElementById('boxCambioTurno');
    const boxMsg = document.getElementById('boxCambioNonDisponibile');
    document.getElementById('cambioPianificazioneId').value = target.dataset.pianificazioneId || '';

    if (scambiabile) {
        boxForm.classList.remove('d-none');
        boxMsg.classList.add('d-none');
    } else {
        boxForm.classList.add('d-none');
        boxMsg.classList.remove('d-none');
    }
});

const btnEmpty = document.getElementById('btnToggleEmpty');
if (btnEmpty) {
    let hiddenEmpty = false;
    btnEmpty.addEventListener('click', () => {
        hiddenEmpty = !hiddenEmpty;
        document.querySelectorAll('.empty-day-row').forEach((row) => {
            row.classList.toggle('d-none', hiddenEmpty);
        });
        btnEmpty.textContent = hiddenEmpty ? 'Mostra giorni vuoti' : 'Nascondi giorni vuoti';
    });
}
</script>
</body>
</html>
