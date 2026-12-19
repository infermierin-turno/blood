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

date_default_timezone_set('Europe/Rome');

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

// Lookup tipologie_turno (per id e per codice_breve/nome_turno)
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

$mese = (isset($_GET['mese']) && preg_match('/^\d{4}-\d{2}$/', $_GET['mese']))
    ? $_GET['mese']
    : date('Y-m');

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

    echo "BEGIN:VCALENDAR\r\n";
    echo "VERSION:2.0\r\n";
    echo "PRODID:-//PRO-TUR//Turno Personale//IT\r\n";
    echo "CALSCALE:GREGORIAN\r\n";
    echo "METHOD:PUBLISH\r\n";

    foreach ($rowsIcs as $row) {
        $dtS = protur_parse_dt($row['data_inizio'] ?? '');
        if (!$dtS instanceof DateTimeImmutable) {
            continue;
        }
        $dtE = protur_parse_dt($row['data_fine'] ?? '');
        $tip = protur_risolvi_tipologia($row, $tipologieById, $tipologieByCode);
        $cod = trim((string)($tip['codice_breve'] ?? 'TURNO'));
        $nomeT = trim((string)($tip['nome_turno'] ?? ''));

        if (!$dtE instanceof DateTimeImmutable || $dtE <= $dtS) {
            if (!empty($tip['orario_inizio']) && !empty($tip['orario_fine'])) {
                $iniH = substr((string)$tip['orario_inizio'], 0, 5);
                $finH = substr((string)$tip['orario_fine'], 0, 5);
                $dtS = DateTimeImmutable::createFromFormat('Y-m-d H:i', $dtS->format('Y-m-d') . ' ' . $iniH, $tzRome) ?: $dtS;
                $dtE = DateTimeImmutable::createFromFormat('Y-m-d H:i', $dtS->format('Y-m-d') . ' ' . $finH, $tzRome) ?: $dtS->modify('+6 hours');
                if ($dtE <= $dtS) {
                    $dtE = $dtE->modify('+1 day');
                }
            } else {
                $dtE = $dtS->modify('+6 hours');
            }
        }

        $repRow = (string)($row['reparto_id'] ?? '');
        $nomeRepEv = $repRow !== '' ? ($mappaReparti[$repRow] ?? '') : '';
        $summary = ($nomeT !== '' ? $nomeT : $cod) . ($nomeRepEv !== '' ? ' - ' . $nomeRepEv : '');
        $uid = md5((string)($row['id'] ?? ($utente_id . $dtS->format('c')))) . '@protur.it';

        echo "BEGIN:VEVENT\r\n";
        echo "UID:" . $uid . "\r\n";
        echo "DTSTAMP:" . gmdate('Ymd\THis\Z') . "\r\n";
        echo "DTSTART;TZID=Europe/Rome:" . $dtS->format('Ymd\THis') . "\r\n";
        echo "DTEND;TZID=Europe/Rome:" . $dtE->format('Ymd\THis') . "\r\n";
        echo "SUMMARY:" . addcslashes($summary, ",;\\") . "\r\n";
        echo "END:VEVENT\r\n";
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

$nomeOperatore = (string)($utente_corrente_info['nome'] ?? ($_SESSION['utente']['nome'] ?? $utente_id));
$ruoloOperatore = (string)($utente_corrente_info['ruolo'] ?? $ruolo_raw);

$nomeStrutturaHeader = $org_selezionata !== ''
    ? ($mappaOrganizzazioni[$org_selezionata] ?? 'Struttura non censita')
    : 'Non assegnata';

$nomeRepartoHeader = $reparto_selezionato !== ''
    ? ($mappaReparti[$reparto_selezionato] ?? 'Reparto non censito')
    : 'Non assegnato';

$queryBase = [
    'organizzazione_id' => $org_selezionata,
    'reparto_id' => $reparto_selezionato,
];
$buildUrl = static function (array $extra) use ($queryBase): string {
    $merged = array_filter(array_merge($queryBase, $extra), static fn($v) => $v !== null && $v !== '');
    return '?' . http_build_query($merged);
};
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Turno Personale - PRO-TUR</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        body { background-color: #f8fafc; padding-bottom: 70px; color: #334155; }
        .card { border: none; border-radius: 10px; box-shadow: 0 4px 20px -2px rgba(0, 0, 0, 0.05); background: #ffffff; }
        .cal-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 6px; }
        .cal-head { font-weight: 600; text-align: center; padding: 8px 4px; background: #e2e8f0; border-radius: 6px; font-size: 0.85rem; }
        .cal-cell { min-height: 112px; border: 1px solid #e2e8f0; border-radius: 8px; padding: 6px; background: #ffffff; display: flex; flex-direction: column; gap: 4px; }
        .cal-cell.empty { background: #f1f5f9; border-style: dashed; }
        .cal-cell.today { border-color: #0d6efd; box-shadow: inset 0 0 0 1px #0d6efd; }
        .cal-day-num { font-size: 0.82rem; font-weight: 600; color: #334155; }
        .turno-chip { font-size: 0.8rem; padding: 4px 7px; border-radius: 6px; line-height: 1.2; cursor: pointer; color: #ffffff; font-weight: 600; }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4">
    <div class="container-fluid">
        <a class="navbar-brand fw-bold" href="dashboard.php"><i class="bi bi-hospital"></i> PRO-TUR | Turno Personale</a>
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

<div class="container-fluid px-4">
    <div class="card p-3 mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h2 class="h4 mb-1 fw-bold text-dark"><i class="bi bi-calendar3 text-primary"></i> Turno Personale — <?php echo htmlspecialchars($nomeOperatore); ?></h2>
                <small class="text-muted">
                    Ruolo: <strong><?php echo htmlspecialchars($ruoloOperatore ?: '-'); ?></strong>
                    | Struttura: <strong><?php echo htmlspecialchars($nomeStrutturaHeader); ?></strong>
                    | Reparto: <strong><?php echo htmlspecialchars($nomeRepartoHeader); ?></strong>
                </small>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn btn-outline-secondary btn-sm" href="planner.php">Planner reparto</a>
                <a class="btn btn-outline-secondary btn-sm" href="<?php echo htmlspecialchars($buildUrl(['mese' => $mesePrec])); ?>">Mese prec.</a>
                <span class="btn btn-primary btn-sm disabled"><?php echo htmlspecialchars($mese); ?></span>
                <a class="btn btn-outline-secondary btn-sm" href="<?php echo htmlspecialchars($buildUrl(['mese' => $meseSucc])); ?>">Mese succ.</a>
                <a class="btn btn-success btn-sm" href="<?php echo htmlspecialchars($buildUrl(['format' => 'ics'])); ?>">Esporta / Abbona .ICS</a>
            </div>
        </div>
    </div>

    <?php if ($filtroApplicatoConEsitoVuoto): ?>
        <div class="alert alert-info py-2 small shadow-sm" role="alert">
            Nessun turno trovato nel mese con i filtri struttura/reparto correnti, ma risultano turni assegnati al tuo utente su altro reparto o senza filtro.
            <a class="alert-link ms-1" href="?mese=<?php echo urlencode($mese); ?>">Mostra tutti i miei turni del mese</a>
        </div>
    <?php endif; ?>

    <div class="card p-3">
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
                    $isToday = ($dataStr === date('Y-m-d'));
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
                            if ($orarioTipIni !== '' && $orarioTipFin !== '') {
                                $orarioStr = $orarioTipIni . ' - ' . $orarioTipFin;
                            } else {
                                $orarioStr = $dtS->format('H:i') . ($dtE instanceof DateTimeImmutable ? ' - ' . $dtE->format('H:i') : '');
                            }

                            $stato = (string)($ev['stato'] ?? '');
                            $note = (string)($ev['note'] ?? '');
                            $orgRow = (string)($ev['organizzazione_id'] ?? '');
                            $repRow = (string)($ev['reparto_id'] ?? '');
                            $orgLabel = $orgRow !== '' ? ($mappaOrganizzazioni[$orgRow] ?? 'Struttura non censita') : '-';
                            $repLabel = $repRow !== '' ? ($mappaReparti[$repRow] ?? 'Reparto non censito') : '-';
                            $labelChip = $codiceBreve !== '' ? $codiceBreve : ($nomeTurno !== '' ? $nomeTurno : 'TURNO');
                        ?>
                        <div class="turno-chip"
                             style="background-color: <?php echo htmlspecialchars($colore); ?>;"
                             data-bs-toggle="modal"
                             data-bs-target="#dettaglioTurnoModal"
                             data-data="<?php echo htmlspecialchars($dtS->format('Y-m-d')); ?>"
                             data-titolo="<?php echo htmlspecialchars($nomeTurno !== '' ? $nomeTurno : $labelChip); ?>"
                             data-codice="<?php echo htmlspecialchars($labelChip); ?>"
                             data-orario="<?php echo htmlspecialchars($orarioStr); ?>"
                             data-stato="<?php echo htmlspecialchars($stato); ?>"
                             data-org="<?php echo htmlspecialchars($orgLabel); ?>"
                             data-reparto="<?php echo htmlspecialchars($repLabel); ?>"
                             data-note="<?php echo htmlspecialchars($note); ?>">
                            <?php echo htmlspecialchars($labelChip); ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endfor; ?>
        </div>
    </div>
</div>

<div class="modal fade" id="dettaglioTurnoModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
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
                <p class="mb-0"><strong>Note:</strong> <span id="mNote"></span></p>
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
});
</script>
</body>
</html>
