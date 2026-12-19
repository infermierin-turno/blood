<?php session_start(); if (!isset($_SESSION['utente'])) { header("Location: index.php"); exit; } ?>
<?php
$configCandidates = [
    __DIR__ . '/config.php',
    __DIR__ . '/../config.php',
    __DIR__ . '/../../config.php',
];
foreach ($configCandidates as $cfgPath) {
    if (is_file($cfgPath)) {
        require_once $cfgPath;
        break;
    }
}

date_default_timezone_set('Europe/Rome');

$utenteSession = $_SESSION['utente'];
$utenteId = '';
$utenteNome = '';
$sessionOrgId = '';
$sessionRepartoId = '';

if (is_array($utenteSession)) {
    $utenteId = trim((string)($utenteSession['id'] ?? $utenteSession['utente_id'] ?? ''));
    $utenteNome = trim((string)($utenteSession['nome_completo'] ?? $utenteSession['nome'] ?? $utenteSession['email'] ?? $utenteId));
    $sessionOrgId = trim((string)($utenteSession['organizzazione_id'] ?? $utenteSession['struttura_id'] ?? ''));
    $sessionRepartoId = trim((string)($utenteSession['reparto_id'] ?? ''));
} else {
    $utenteId = trim((string)$utenteSession);
    $utenteNome = $utenteId;
}

$organizzazioneId = isset($_GET['organizzazione_id']) && preg_match('/^[0-9a-fA-F-]{36}$/', $_GET['organizzazione_id'])
    ? $_GET['organizzazione_id']
    : $sessionOrgId;

$repartoId = isset($_GET['reparto_id']) && preg_match('/^[0-9a-fA-F-]{36}$/', $_GET['reparto_id'])
    ? $_GET['reparto_id']
    : $sessionRepartoId;

$supabaseUrl = '';
if (defined('SUPABASE_URL') && SUPABASE_URL !== '') {
    $supabaseUrl = (string)SUPABASE_URL;
} elseif (isset($supabase_url) && is_string($supabase_url) && $supabase_url !== '') {
    $supabaseUrl = $supabase_url;
} else {
    $supabaseUrl = (string)(getenv('SUPABASE_URL') ?: ($_ENV['SUPABASE_URL'] ?? ''));
}
$supabaseUrl = rtrim($supabaseUrl, '/');

$supabaseKey = '';
if (defined('SUPABASE_ANON_KEY') && SUPABASE_ANON_KEY !== '') {
    $supabaseKey = (string)SUPABASE_ANON_KEY;
} elseif (defined('SUPABASE_KEY') && SUPABASE_KEY !== '') {
    $supabaseKey = (string)SUPABASE_KEY;
} elseif (isset($supabase_anon_key) && is_string($supabase_anon_key) && $supabase_anon_key !== '') {
    $supabaseKey = $supabase_anon_key;
} elseif (isset($supabase_key) && is_string($supabase_key) && $supabase_key !== '') {
    $supabaseKey = $supabase_key;
} else {
    $supabaseKey = (string)(getenv('SUPABASE_ANON_KEY') ?: (getenv('SUPABASE_KEY') ?: ($_ENV['SUPABASE_ANON_KEY'] ?? ($_ENV['SUPABASE_KEY'] ?? ''))));
}

$mese = isset($_GET['mese']) && preg_match('/^\d{4}-\d{2}$/', $_GET['mese'])
    ? $_GET['mese']
    : date('Y-m');

$inizioMese = $mese . '-01';
$fineMese = date('Y-m-t', strtotime($inizioMese));
$primoGiornoSettimana = (int)date('N', strtotime($inizioMese));
$giorniNelMese = (int)date('t', strtotime($inizioMese));

$mesePrec = date('Y-m', strtotime($inizioMese . ' -1 month'));
$meseSucc = date('Y-m', strtotime($inizioMese . ' +1 month'));

function protur_fetch_pianificazione(
    string $url,
    string $apiKey,
    string $utenteId,
    string $startIso,
    string $endIso,
    string $orgId = '',
    string $repartoId = ''
): array {
    if ($url === '' || $apiKey === '' || $utenteId === '') {
        return [
            'ok' => false,
            'error' => 'Configurazione Supabase o sessione utente mancante (verifica config.php e $_SESSION[\'utente\']).',
            'data' => []
        ];
    }

    $params = [
        'select' => 'id,organizzazione_id,reparto_id,utente_id,data_inizio,data_fine,tipo_evento,stato,note',
        'utente_id' => 'eq.' . $utenteId,
        'data_inizio' => 'gte.' . $startIso,
        'order' => 'data_inizio.asc'
    ];

    $andFilters = ['data_inizio.lte.' . $endIso];
    if ($orgId !== '') {
        $andFilters[] = 'organizzazione_id.eq.' . $orgId;
    }
    if ($repartoId !== '') {
        $andFilters[] = 'reparto_id.eq.' . $repartoId;
    }
    $params['and'] = '(' . implode(',', $andFilters) . ')';

    $endpoint = $url . '/rest/v1/pianificazione?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'apikey: ' . $apiKey,
            'Authorization: Bearer ' . $apiKey,
            'Accept: application/json'
        ]
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($response === false || $curlErr !== '') {
        return ['ok' => false, 'error' => 'Errore cURL verso Supabase: ' . $curlErr, 'data' => []];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        return ['ok' => false, 'error' => 'Errore HTTP Supabase (' . $httpCode . '): ' . $response, 'data' => []];
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'error' => 'Risposta JSON non valida da Supabase.', 'data' => []];
    }

    return ['ok' => true, 'error' => null, 'data' => $decoded];
}

function protur_parse_event_times(array $row): array {
    $tz = new DateTimeZone('Europe/Rome');
    $inizioRaw = (string)($row['data_inizio'] ?? '');
    $fineRaw = (string)($row['data_fine'] ?? '');

    try {
        $dtStart = new DateTimeImmutable($inizioRaw);
        $dtStart = $dtStart->setTimezone($tz);
    } catch (Throwable $e) {
        $dtStart = null;
    }

    try {
        $dtEnd = $fineRaw !== '' ? (new DateTimeImmutable($fineRaw))->setTimezone($tz) : null;
    } catch (Throwable $e) {
        $dtEnd = null;
    }

    return [$dtStart, $dtEnd];
}

if (isset($_GET['format']) && $_GET['format'] === 'ics') {
    $rangeStart = (new DateTimeImmutable('-7 days 00:00:00', new DateTimeZone('Europe/Rome')))->format(DateTimeInterface::ATOM);
    $rangeEnd = (new DateTimeImmutable('+120 days 23:59:59', new DateTimeZone('Europe/Rome')))->format(DateTimeInterface::ATOM);

    $resIcs = protur_fetch_pianificazione(
        $supabaseUrl,
        $supabaseKey,
        $utenteId,
        $rangeStart,
        $rangeEnd,
        $organizzazioneId,
        $repartoId
    );

    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="protur_pianificazione_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $utenteId) . '.ics"');

    echo "BEGIN:VCALENDAR\r\n";
    echo "VERSION:2.0\r\n";
    echo "PRODID:-//Protur.it//Pianificazione Personale//IT\r\n";
    echo "CALSCALE:GREGORIAN\r\n";
    echo "METHOD:PUBLISH\r\n";

    if ($resIcs['ok']) {
        foreach ($resIcs['data'] as $row) {
            [$dtStart, $dtEnd] = protur_parse_event_times($row);
            if (!$dtStart instanceof DateTimeImmutable) {
                continue;
            }
            if (!$dtEnd instanceof DateTimeImmutable || $dtEnd <= $dtStart) {
                $dtEnd = $dtStart->modify('+6 hours');
            }

            $tipo = strtoupper(trim((string)($row['tipo_evento'] ?? 'TURNO')));
            $stato = trim((string)($row['stato'] ?? ''));
            $summary = 'Turno ' . $tipo . ($stato !== '' ? ' (' . $stato . ')' : '');
            $uid = md5((string)($row['id'] ?? ($utenteId . $dtStart->format('c')))) . '@protur.it';

            echo "BEGIN:VEVENT\r\n";
            echo "UID:" . $uid . "\r\n";
            echo "DTSTAMP:" . gmdate('Ymd\THis\Z') . "\r\n";
            echo "DTSTART;TZID=Europe/Rome:" . $dtStart->format('Ymd\THis') . "\r\n";
            echo "DTEND;TZID=Europe/Rome:" . $dtEnd->format('Ymd\THis') . "\r\n";
            echo "SUMMARY:" . addcslashes($summary, ",;\\") . "\r\n";
            echo "END:VEVENT\r\n";
        }
    }

    echo "END:VCALENDAR\r\n";
    exit;
}

$tzRome = new DateTimeZone('Europe/Rome');
$startMonthIso = (new DateTimeImmutable($inizioMese . ' 00:00:00', $tzRome))->format(DateTimeInterface::ATOM);
$endMonthIso = (new DateTimeImmutable($fineMese . ' 23:59:59', $tzRome))->format(DateTimeInterface::ATOM);

$turniPerGiorno = [];
$erroreCaricamento = null;

$res = protur_fetch_pianificazione(
    $supabaseUrl,
    $supabaseKey,
    $utenteId,
    $startMonthIso,
    $endMonthIso,
    $organizzazioneId,
    $repartoId
);

if (!$res['ok']) {
    $erroreCaricamento = $res['error'];
} else {
    foreach ($res['data'] as $row) {
        [$dtStart, $dtEnd] = protur_parse_event_times($row);
        if (!$dtStart instanceof DateTimeImmutable) {
            continue;
        }
        $dayKey = $dtStart->format('Y-m-d');
        $row['_dt_start'] = $dtStart;
        $row['_dt_end'] = $dtEnd;
        $turniPerGiorno[$dayKey][] = $row;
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

$queryBase = [
    'organizzazione_id' => $organizzazioneId,
    'reparto_id' => $repartoId,
];
$buildUrl = static function (array $extra) use ($queryBase): string {
    $merged = array_filter(array_merge($queryBase, $extra), static fn($v) => $v !== null && $v !== '');
    return '?' . http_build_query($merged);
};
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
      line-height: 1.25;
      cursor: pointer;
    }
  </style>
</head>
<body class="bg-light">
<div class="container py-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <h1 class="h4 mb-0">Turno personale — <?= htmlspecialchars($utenteNome, ENT_QUOTES, 'UTF-8') ?></h1>
      <small class="text-muted">
        Tabella <code>public.pianificazione</code>
        <?php if ($organizzazioneId !== ''): ?> | Struttura: <code><?= htmlspecialchars($organizzazioneId, ENT_QUOTES, 'UTF-8') ?></code><?php endif; ?>
        <?php if ($repartoId !== ''): ?> | Reparto: <code><?= htmlspecialchars($repartoId, ENT_QUOTES, 'UTF-8') ?></code><?php endif; ?>
      </small>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-outline-secondary btn-sm" href="tabellone.php">Tabellone reparto</a>
      <a class="btn btn-outline-secondary btn-sm" href="<?= htmlspecialchars($buildUrl(['mese' => $mesePrec]), ENT_QUOTES, 'UTF-8') ?>">Mese prec.</a>
      <span class="btn btn-primary btn-sm disabled"><?= htmlspecialchars($mese, ENT_QUOTES, 'UTF-8') ?></span>
      <a class="btn btn-outline-secondary btn-sm" href="<?= htmlspecialchars($buildUrl(['mese' => $meseSucc]), ENT_QUOTES, 'UTF-8') ?>">Mese succ.</a>
      <a class="btn btn-success btn-sm" href="<?= htmlspecialchars($buildUrl(['format' => 'ics']), ENT_QUOTES, 'UTF-8') ?>">Esporta / Abbona .ICS</a>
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
            $tipo = strtoupper(trim((string)($ev['tipo_evento'] ?? '')));
            $cls = $badgeMap[$tipo] ?? 'bg-secondary text-white';
            $stato = (string)($ev['stato'] ?? '');
            $note = (string)($ev['note'] ?? '');
            $orgRow = (string)($ev['organizzazione_id'] ?? '');
            $repRow = (string)($ev['reparto_id'] ?? '');
            /** @var DateTimeImmutable $dtS */
            $dtS = $ev['_dt_start'];
            /** @var ?DateTimeImmutable $dtE */
            $dtE = $ev['_dt_end'];
            $orarioStr = $dtS->format('H:i') . ($dtE instanceof DateTimeImmutable ? ' - ' . $dtE->format('H:i') : '');
          ?>
          <div class="turno-chip <?= $cls ?>"
               data-bs-toggle="modal"
               data-bs-target="#dettaglioTurnoModal"
               data-data="<?= htmlspecialchars($dtS->format('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>"
               data-tipo="<?= htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8') ?>"
               data-orario="<?= htmlspecialchars($orarioStr, ENT_QUOTES, 'UTF-8') ?>"
               data-stato="<?= htmlspecialchars($stato, ENT_QUOTES, 'UTF-8') ?>"
               data-org="<?= htmlspecialchars($orgRow, ENT_QUOTES, 'UTF-8') ?>"
               data-reparto="<?= htmlspecialchars($repRow, ENT_QUOTES, 'UTF-8') ?>"
               data-note="<?= htmlspecialchars($note, ENT_QUOTES, 'UTF-8') ?>">
            <strong><?= htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8') ?></strong>
            <span><?= htmlspecialchars($dtS->format('H:i'), ENT_QUOTES, 'UTF-8') ?></span>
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
        <p class="mb-1"><strong>Stato:</strong> <span id="mStato"></span></p>
        <p class="mb-1"><strong>Struttura (organizzazione_id):</strong> <span id="mOrg"></span></p>
        <p class="mb-1"><strong>Reparto (reparto_id):</strong> <span id="mReparto"></span></p>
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
  document.getElementById('modalTitolo').textContent = 'Turno ' + (target.dataset.tipo || '');
  document.getElementById('mData').textContent = target.dataset.data || '';
  document.getElementById('mOrario').textContent = target.dataset.orario || '';
  document.getElementById('mStato').textContent = target.dataset.stato || '-';
  document.getElementById('mOrg').textContent = target.dataset.org || '-';
  document.getElementById('mReparto').textContent = target.dataset.reparto || '-';
  document.getElementById('mNote').textContent = target.dataset.note || '-';
});
</script>
</body>
</html>
