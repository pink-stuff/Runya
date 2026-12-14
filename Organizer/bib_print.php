<?php
require_once __DIR__ . '/includes/stats.php';
require_once __DIR__ . '/includes/lists.php';
require_once __DIR__ . '/includes/bib.php';
$me  = require_org();
$pdo = getDbConnection();
$evId = (int)($_GET['event'] ?? 0);
$ev = require_approved_event($evId, 'bibs.php');
$design = bib_design_path($pdo, $evId);
$numPos = bib_number_pos($pdo, $evId);

$extra = ['r.status = "confirmed"', 'r.bib_generated_at IS NOT NULL', 'm.marathon_id = ' . $evId];
if (!empty($_GET['ids'])) {
    $ids = array_filter(array_map('intval', explode(',', (string)$_GET['ids'])));
    if ($ids) $extra[] = 'r.registration_id IN (' . implode(',', $ids) . ')';
}
unset($_GET['event'], $_GET['ids'], $_GET['download']);
[$where, $args] = reg_where(['extra' => $extra, 'bib_in_q' => true]);   // q + cat filters from the Bib Generation page carry through
$st = $pdo->prepare('SELECT ' . REG_COLS . REG_FROM . LATEST_PAYMENT_JOIN . " $where ORDER BY c.distance_km, r.bib_number");
$st->execute($args);
$rows = $st->fetchAll();
audit('bib.print', 'event', $evId, $evId, 'Opened print sheet for ' . count($rows) . ' bib(s)');
$v = fn($p) => $p . '?v=' . (@filemtime(__DIR__ . '/' . $p) ?: 1);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Bibs · <?php echo e($ev['marathon_name']); ?></title>
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@600;800;900&amp;display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?php echo e(RUNNER_URL); ?>assets/css/runya.css">
<link rel="stylesheet" href="<?php echo e($v('assets/css/organizer.css')); ?>">
<style>
  body.org { background: #fff; }
  .sheet-bar { position: sticky; top: 0; z-index: 5; display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; padding: .9rem 1.5rem; background: #fff; border-bottom: 1px solid var(--line); }
  .sheet { display: grid; grid-template-columns: repeat(2, 1fr); gap: 8mm; width: 210mm; max-width: 100%; margin: 1.5rem auto; padding: 0 10mm; }
  .sheet .bib { aspect-ratio: auto; height: 62mm; break-inside: avoid; border-radius: 14px; background: #fff; }
  .sheet .bib-head { font-size: 9pt; padding: 2.5mm 3mm; }
  .sheet .bib-no { font-size: 48pt; }
  @page { size: A4; margin: 10mm 0; }
  @media print { body.org { background: #fff; } .sheet-bar { display: none; } .sheet { margin: 0 auto; } }
</style>
</head>
<body class="org">
<div class="sheet-bar">
    <div><b style="font-family:var(--font-display)"><?php echo e($ev['marathon_name']); ?></b> · <?php echo count($rows); ?> bib<?php echo count($rows) === 1 ? '' : 's'; ?> · 8 per A4 page</div>
    <div style="display:flex;gap:.6rem"><a class="btn btn-ghost btn-sm" href="bibs.php?event=<?php echo $evId; ?>">Back</a><button class="btn btn-ghost btn-sm" onclick="window.print()">Print</button><button class="btn btn-pink btn-sm" id="dlPdf" type="button">Download PDF</button></div>
</div>
<?php if (!$rows): ?><p style="text-align:center;margin:3rem;color:var(--muted)">No generated bibs to print. Generate them first on the Bib Generation page.</p><?php endif; ?>
<main class="sheet"><?php foreach ($rows as $r) echo bib_card($r, $design, $numPos, bib_prefix_for($pdo, $evId)); ?></main>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
(function () {
  var btn = document.getElementById('dlPdf'), busy = false;
  var file = <?php echo json_encode('bibs-' . trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($ev['marathon_name'])), '-') . '.pdf'); ?>;
  function download() {
    if (busy || !document.querySelector('.sheet .bib')) return;
    if (!window.html2pdf) { window.print(); return; }   // library could not load (offline): fall back to the browser's print / save as PDF
    busy = true; btn.disabled = true; btn.textContent = 'Preparing PDF…';
    window.scrollTo(0, 0);
    html2pdf().set({
      margin: [10, 0, 10, 0], filename: file, image: { type: 'jpeg', quality: 0.97 },
      html2canvas: { scale: 2, useCORS: true, backgroundColor: '#ffffff' },
      jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' },
      pagebreak: { mode: ['css', 'legacy'], avoid: '.bib' }
    }).from(document.querySelector('.sheet')).save().catch(function () { window.print(); }).then(function () {
      busy = false; btn.disabled = false; btn.textContent = 'Download PDF';
    });
  }
  btn.addEventListener('click', download);
  if (/[?&]download=1/.test(location.search)) window.addEventListener('load', function () { setTimeout(download, 400); });   // opened from "Download all"/"Download selected"
})();
</script>
</body>
</html>