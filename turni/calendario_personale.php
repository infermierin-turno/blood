<?php
session_start();
if (!isset($_SESSION['utente'])) {
    header("Location: index.php");
    exit;
}

$utente = $_SESSION['utente'];
$utenteId = is_array($utente) ? (string)($utente['id'] ?? '') : (string)$utente;
$utenteNome = is_array($utente) ? (string)($utente['nome'] ?? $utenteId) : (string)$utente;

$supabaseUrl = rtrim((string)(getenv('SUPABASE_URL') ?: ($_ENV['SUPABASE_URL'] ?? '')), '/');
$supabaseAnonKey = (string)(getenv('SUPABASE_ANON_KEY') ?: ($_ENV['SUPABASE_ANON_KEY'] ?? ''));

$mese = isset($_GET['mese']) && preg_match('/^\d{4}-\d{2}$/', $_GET['mese'])
    ? $_GET['mese']
    : date('Y-m');

$inizioMese = $mese . '-01';
$fineMese = date('Y-m-t', strtotime($inizioMese));
$primoGiornoSettimana = (int)date('N', strtotime($inizioMese)); // 1=Lun .. 7=Dom
$giorniNelMese = (int)date('t', strtotime($inizioMese));

$mesePrec = date('Y-m', strtotime($inizioMese . ' -1 month'));
$meseSucc = date('Y-m', strtotime($inizioMese . ' +1 month'));

$turniPerGiorno = [];
$erroreCaricamento = null;

function protur_fetch_turni_supabase(string $url, string $anonKey, string $utenteId, string $startDate, string $endDate): array {
    if ($url === '' || $anonKey === '' || $utenteId === '') {
        return ['ok' => false, 'error' => 'Configurazione Supabase o sessione utente mancante.', 'data' => []];
    }

    $query = http_build_query([
        'select' => 'id,data_turno,codice_turno,orario_inizio,orario_fine,reparto,note',
        'utente_id' => 'eq.' . $utenteId,
        'data_turno' => 'gte.' . $startDate,
        'and' => '(data_turno.lte.' . $endDate . ')',
        'order' => 'data_turno.asc,orario_inizio.asc'
    ]);

    $endpoint = $url . '/rest/v1/turni?' . $query;

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'apikey: ' . $anonKey,
            'Authorization: Bearer ' . $anonKey,
            'Accept: application/json'
        ]
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($response === false || $curlErr !== '') {
        return ['ok' => false, 'error' => 'Errore di rete verso Supabase: ' . $curlErr, 'data' => []];
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        return ['ok' => false, 'error' => 'Risposta Supabase HTTP ' . $httpCode, 'data' => []];
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'error' => 'JSON non valido da Supabase.', 'data' => []];
    }

    return ['ok' => true, 'error' => null, 'data' => $decoded];
}

if (isset($_GET['format']) && $_GET['format'] === 'ics') {
    $resIcs = protur_fetch_turni_supabase(
        $supabaseUrl,
        $supabaseAnonKey,
        $utenteId,
        date('Y-m-d', strtotime('-7 days')),
        date('Y-m-d', strtotime('+120 days'))
    );

    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="protur_turni_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $utenteId) . '.ics"');

    echo "BEGIN:VCALENDAR\r\n";
    echo "VERSION:2.0\r\n";
    echo "PRODID:-//Protur.it//Turno Personale//IT\r\n";
    echo "CALSCALE:GREGORIAN\r\n";
    echo "METHOD:PUBLISH\r\n";

    if ($resIcs['ok']) {
        foreach ($resIcs['data'] as $row) {
            $dataTurno = (string)($row['data_turno'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataTurno)) {
                continue;
            }
            $codice = strtoupper(trim((string)($row['codice_turno'] ?? 'TURNO')));
            $inizio = (string)($row['orario_inizio'] ?? '07:00:00');
            $fine = (string)($row['orario_fine'] ?? '13:00:00');
            $reparto = (string)($row['reparto'] ?? 'Reparto');

            $dtStart = str_replace('-', '', $dataTurno) . 'T' . str_replace(':', '', substr($inizio, 0, 5)) . '00';
            $dtEndRaw = str_replace('-', '', $dataTurno) . 'T' . str_replace(':', '', substr($fine, 0, 5)) . '00';
            if (substr($fine, 0, 5) <= substr($inizio, 0, 5)) {
                $nextDay = date('Y-m-d', strtotime($dataTurno . ' +1 day'));
                $dtEndRaw = str_replace('-', '', $nextDay) . 'T' . str_replace(':', '', substr($fine, 0, 5)) . '00';
            }

            $uid = md5($utenteId . '|' . $dataTurno . '|' . $codice . '|' . ($row['id'] ?? '')) . '@protur.it';
            $summary = 'Turno ' . $codice . ' - ' . $reparto;

            echo "BEGIN:VEVENT\r\n";
            echo "UID:" . $uid . "\r\n";
            echo "DTSTAMP:" . gmdate('Ymd\THis\Z') . "\r\n";
            echo "DTSTART:" . $dtStart . "\r\n";
            echo "DTEND:" . $dtEndRaw . "\r\n";
            echo "SUMMARY:" . addcslashes($summary, ",;\\") . "\r\n";
            echo "END:VEVENT\r\n";
        }
    }

    echo "END:VCALENDAR\r\n";
    exit;
}

$res = protur_fetch_turni_supabase($supabaseUrl, $supabaseAnonKey, $utenteId, $inizioMese, $fineMese);
if (!$res['ok']) {
    $erroreCaricamento = $res['error'];
} else {
    foreach ($res['data'] as $turno) {
        $g = (string)($turno['data_turno'] ?? '');
        if ($g !== '') {
            $turniPerGiorno[$g][] = $turno;
        }
    }
}

$badgeMap = [
    'M'  => 'bg-primary text-white',
    'P'  => 'bg-warning text-dark',
    'N'  => 'bg-dark text-white',
    'S'  => 'bg-info text-dark',
    'R'  => 'bg-success text-white',
    'RP' => 'bg-secondary text-white',
];
?>
<!doctype html>
<html lang="it">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Protur.it — Turno Personale</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    .cal-grid {
      display: grid;
      grid-template-columns: repeat(7, minmax(0, 1fr));
      gap: 6px;
    }
    .cal-head {
      font-weight: 600;
      text-align: center;
      padding: 8px 4px;
      background: #f1f5f9;
      border-radius: 6px;
      font-size: 0.85rem;
    }
    .cal-cell {
      min-height: 112px;
      border: 1px solid #e2e8f0;
      border-radius: 8px;
      padding: 6px;
      background: #ffffff;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    .cal-cell.empty {
      background: #f8fafc;
      border-style: dashed;
    }
    .cal-cell.today {
      border-color: #0d6efd;
      box-shadow: inset 0 0 0 1px #0d6efd;
    }
    .cal-day-num {
      font-size: 0.82rem;
      font-weight: 600;
      color: #334155;
    }
    .turno-chip {
      font-size: 0.78rem;
      padding: 3px 6px;
      border-radius: 5px;
      line-height: 1.2;
      cursor: pointer;
    }
  </style>
</head>
<body class="bg-light">
<div class="container py-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <h1 class="h4 mb-0">Turno personale — <?= htmlspecialchars($utenteNome, ENT_QUOTES, 'UTF-8') ?></h1>
      <small class="text-muted">Vista calendario (complementare al tabellone di reparto)</small>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-outline-secondary btn-sm" href="tabellone.php">Tabellone reparto</a>
      <a class="btn btn-outline-secondary btn-sm" href="?mese=<?= htmlspecialchars($mesePrec, ENT_QUOTES, 'UTF-8') ?>">Mese prec.</a>
      <span class="btn btn-primary btn-sm disabled"><?= htmlspecialchars($mese, ENT_QUOTES, 'UTF-8') ?></span>
      <a class="btn btn-outline-secondary btn-sm" href="?mese=<?= htmlspecialchars($meseSucc, ENT_QUOTES, 'UTF-8') ?>">Mese succ.</a>
      <a class="btn btn-success btn-sm" href="?format=ics">Esporta / Abbona .ICS</a>
    </div>
  </div>

  <?php if ($erroreCaricamento !== null): ?>
    <div class="alert alert-warning" role="alert">
      <?= htmlspecialchars($erroreCaricamento, ENT_QUOTES, 'UTF-8') ?>
    </div>
  <?php endif; ?>

  <div class="cal-grid mb-2">
    <?php foreach (['Lun', 'Mar', 'Mer', 'Gio', 'Ven', 'Sab', 'Dom'] as $d): ?>
      <div class="cal-head"><?= $d ?></div>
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
      <div class="cal-cell <?= $isToday ? 'today' : '' ?>">
        <div class="cal-day-num"><?= $day ?></div>
        <?php foreach ($eventi as $ev): ?>
          <?php
            $cod = strtoupper((string)($ev['codice_turno'] ?? ''));
            $cls = $badgeMap[$cod] ?? 'bg-secondary text-white';
            $ini = substr((string)($ev['orario_inizio'] ?? ''), 0, 5);
            $fin = substr((string)($ev['orario_fine'] ?? ''), 0, 5);
            $rep = (string)($ev['reparto'] ?? '');
            $note = (string)($ev['note'] ?? '');
          ?>
          <div class="turno-chip <?= $cls ?>"
               data-bs-toggle="modal"
               data-bs-target="#dettaglioTurnoModal"
               data-data="<?= htmlspecialchars($dataStr, ENT_QUOTES, 'UTF-8') ?>"
               data-codice="<?= htmlspecialchars($cod, ENT_QUOTES, 'UTF-8') ?>"
               data-orario="<?= htmlspecialchars($ini . ' - ' . $fin, ENT_QUOTES, 'UTF-8') ?>"
               data-reparto="<?= htmlspecialchars($rep, ENT_QUOTES, 'UTF-8') ?>"
               data-note="<?= htmlspecialchars($note, ENT_QUOTES, 'UTF-8') ?>">
            <strong><?= htmlspecialchars($cod, ENT_QUOTES, 'UTF-8') ?></strong>
            <?php if ($ini !== '' && $fin !== ''): ?>
              <span><?= htmlspecialchars($ini . '-' . $fin, ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endfor; ?>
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
        <p class="mb-1"><strong>Data:</strong> <span id="mData"></span></p>
        <p class="mb-1"><strong>Orario:</strong> <span id="mOrario"></span></p>
        <p class="mb-1"><strong>Reparto:</strong> <span id="mReparto"></span></p>
        <p class="mb-0"><strong>Note:</strong> <span id="mNote"></span></p>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
const modalEl = document.getElementById('dettaglioTurnoModal');
modalEl.addEventListener('show.bs.modal', (event) => {
  const target = event.relatedTarget;
  if (!target) return;
  document.getElementById('modalTitolo').textContent = 'Turno ' + (target.dataset.codice || '');
  document.getElementById('mData').textContent = target.dataset.data || '';
  document.getElementById('mOrario').textContent = target.dataset.orario || '';
  document.getElementById('mReparto').textContent = target.dataset.reparto || '-';
  document.getElementById('mNote').textContent = target.dataset.note || '-';
});
</script>
</body>
</html>
