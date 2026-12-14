<?php
require_once __DIR__ . '/includes/stats.php';
require_once __DIR__ . '/includes/lists.php';
require_once __DIR__ . '/includes/bib.php';
$me  = require_org();
$pdo = getDbConnection();
$events = my_events_simple($pdo);

$evId = chosen_event();
if (!$evId && $events) {   // bibs are made one event at a time: open the event that needs them most
    $best = $pdo->query('SELECT m.marathon_id FROM marathon m LEFT JOIN registration r ON r.marathon_id = m.marathon_id AND r.status = "confirmed" AND r.bib_generated_at IS NULL WHERE ' . scope('m') . ' AND ' . approved_clause('m') . ' GROUP BY m.marathon_id ORDER BY COUNT(r.registration_id) DESC, m.event_datetime ASC LIMIT 1')->fetchColumn();
    if ($best) redirect('bibs.php?event=' . (int)$best);
}
$ev = $evId ? require_approved_event($evId, 'bibs.php') : null;

$state = in_array($_GET['state'] ?? '', ['generated', 'missing'], true) ? $_GET['state'] : '';
$extra = ['r.status = "confirmed"'];
if ($state === 'generated') $extra[] = 'r.bib_generated_at IS NOT NULL';
if ($state === 'missing')   $extra[] = 'r.bib_generated_at IS NULL';
unset($_GET['kit'], $_GET['pay']);
[$where, $args] = reg_where(['extra' => $extra, 'bib_in_q' => true]);

$race = race_day_totals($pdo, $evId);
// the buttons follow the filters (search, category, bib status): count what they would act on
$filtered = trim((string)($_GET['q'] ?? '')) !== '' || (int)($_GET['cat'] ?? 0) > 0 || $state !== '';
$fc = $pdo->prepare('SELECT COALESCE(SUM(r.bib_generated_at IS NULL),0) AS missing, COALESCE(SUM(r.bib_generated_at IS NOT NULL),0) AS made' . REG_FROM . LATEST_PAYMENT_JOIN . " $where");
$fc->execute($args);
$fcnt = array_map('intval', $fc->fetch());
$fq = array_filter(['q' => trim((string)($_GET['q'] ?? '')), 'cat' => (int)($_GET['cat'] ?? 0) ?: ''], fn($v) => $v !== '');
$hidFilters = '';
foreach ($fq as $k => $v) $hidFilters .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
$dups = $evId ? $pdo->query("SELECT r.bib_number, COUNT(*) n FROM registration r WHERE r.marathon_id = $evId AND r.status <> 'cancelled' GROUP BY r.bib_number HAVING n > 1")->fetchAll() : [];
$noNumber = $evId ? (int)$pdo->query("SELECT COUNT(*) FROM registration WHERE marathon_id = $evId AND status = 'confirmed' AND (bib_number IS NULL OR bib_number < 1)")->fetchColumn() : 0;

$cnt = $pdo->prepare('SELECT COUNT(*)' . REG_FROM . LATEST_PAYMENT_JOIN . " $where");
$cnt->execute($args);
[$off, $pagerHtml] = pager((int)$cnt->fetchColumn(), 20);
$st = $pdo->prepare('SELECT ' . REG_COLS . REG_FROM . LATEST_PAYMENT_JOIN . " $where ORDER BY r.bib_number LIMIT 20 OFFSET $off");
$st->execute($args);
$rows = $st->fetchAll();

$prevSt = $pdo->prepare('SELECT ' . REG_COLS . REG_FROM . LATEST_PAYMENT_JOIN . " $where AND r.bib_generated_at IS NOT NULL ORDER BY r.bib_number LIMIT 6");
$prevSt->execute($args);
$preview = $prevSt->fetchAll();
$cats = my_categories($pdo, $evId);
$design = bib_design_path($pdo, $evId);
$numPos = bib_number_pos($pdo, $evId);
bib_format_ensure($pdo);
$bibPrefix = $evId ? bib_prefix_for($pdo, $evId) : '#';
$bibEnd = $evId ? bib_end_for($pdo, $evId) : null;
$numStats = $evId ? $pdo->query("SELECT COUNT(*) n, MIN(bib_number) lo, MAX(bib_number) hi FROM registration WHERE marathon_id = $evId AND status <> 'cancelled'")->fetch() : ['n' => 0, 'lo' => null, 'hi' => null];

$pageTitle = 'Bib Generation';
$active = 'bibs';
$pageJs = ['assets/js/bibs.js'];
include __DIR__ . '/includes/header.php';
if (approval_gate($pdo, $events, $pageTitle)) { include __DIR__ . '/includes/footer.php'; exit; }
?>
<div class="page-head">
    <div><h1>Bib generation</h1><p>Issue a bib to every confirmed runner, preview it, then print or download. Bib numbers run in order from the first number you set for the event.</p></div>
</div>

<?php if (!$ev): ?>
    <div class="panel"><div class="empty"><?php echo ico('event_busy'); ?><b>No events yet</b><p>Create an event first. Bibs are generated for confirmed registrations.</p><a class="btn btn-pink btn-sm" href="event_form.php">Create event</a></div></div>
<?php else: ?>

<section class="grid-3" style="grid-template-columns:repeat(4,minmax(0,1fr))">
    <div class="kpi"><span class="icon-chip"><?php echo ico('groups'); ?></span><b><?php echo num($race['eligible']); ?></b><span>Eligible runners</span><small>Confirmed and paid</small></div>
    <div class="kpi"><span class="icon-chip green"><?php echo ico('task_alt'); ?></span><b><?php echo num($race['bibs']); ?></b><span>Generated</span></div>
    <div class="kpi"><span class="icon-chip amber"><?php echo ico('pending'); ?></span><b><?php echo num($race['remaining']); ?></b><span>Remaining</span></div>
    <div class="kpi"><span class="icon-chip pink"><?php echo ico('donut_large'); ?></span><b><?php echo pct($race['bibs'], $race['eligible']); ?>%</b><span>Done</span><div class="bar" style="margin-top:.3rem"><i style="width:<?php echo pct($race['bibs'], $race['eligible']); ?>%"></i></div></div>
</section>

<?php if ($dups || $noNumber): ?>
    <div class="warn"><?php echo ico('error'); ?><span><?php if ($dups) echo 'Duplicate bib numbers found: ' . e(implode(', ', array_column($dups, 'bib_number'))) . '. Contact the Admin before printing. '; if ($noNumber) echo e($noNumber) . ' confirmed runner(s) have no bib number.'; ?></span></div>
<?php elseif ($race['remaining'] > 0): ?>
    <div class="warn"><?php echo ico('warning'); ?><span><?php echo num($race['remaining']); ?> eligible runner<?php echo $race['remaining'] > 1 ? 's have' : ' has'; ?> no bib yet. No duplicate or missing numbers were found.</span></div>
<?php endif; ?>

<div class="panel bib-bar">
    <div class="head-actions bib-filters">
        <form method="get" id="topFilters">
            <?php echo event_select($events, $evId, 'event', 'Choose event'); ?>
            <?php $qNow = trim((string)($_GET['q'] ?? '')); if ($qNow !== ''): ?><input type="hidden" name="q" value="<?php echo e($qNow); ?>"><?php endif; ?>
            <select name="cat" data-auto aria-label="Category"><option value="">All categories</option>
                <?php foreach ($cats as $c): ?><option value="<?php echo (int)$c['category_id']; ?>"<?php echo (int)($_GET['cat'] ?? 0) === (int)$c['category_id'] ? ' selected' : ''; ?>><?php echo e($c['label']); ?></option><?php endforeach; ?></select>
            <select name="state" data-auto aria-label="Bib status"><option value="">All eligible</option><option value="missing"<?php echo $state === 'missing' ? ' selected' : ''; ?>>No bib yet</option><option value="generated"<?php echo $state === 'generated' ? ' selected' : ''; ?>>Generated</option></select>
        </form>
        <script>document.querySelector('#topFilters select[name=event]').addEventListener('change', function () { document.querySelector('#topFilters select[name=cat]').value = ''; });</script>
    </div>
    <?php if ($fcnt['missing'] > 0 || $fcnt['made'] > 0): ?>
    <div class="bib-btns">
        <?php if ($fcnt['missing'] > 0): $n = $fcnt['missing']; ?>
        <form method="post" action="bib_action.php" data-confirm="Generate <?php echo $n; ?> bib<?php echo $n > 1 ? 's' : ''; ?>?" data-confirm-text="<?php echo $filtered ? 'Every runner without a bib who matches your filters gets one.' : 'Every eligible runner without a bib gets one.'; ?>" data-confirm-btn="Generate" data-confirm-icon="question">
            <?php echo csrf_field(); ?><input type="hidden" name="do" value="generate"><input type="hidden" name="event" value="<?php echo $evId; ?>"><input type="hidden" name="all" value="1"><?php echo $hidFilters; ?>
            <button class="btn btn-pink" type="submit" style="white-space:nowrap"><?php echo ico('auto_awesome'); ?> Generate bibs (<?php echo num($n); ?>)</button></form>
        <?php elseif ($fcnt['made'] > 0): $n = $fcnt['made']; ?>
        <form method="post" action="bib_action.php" data-confirm="Regenerate <?php echo $filtered ? $n . ' filtered' : 'all ' . $n; ?> bib<?php echo $n > 1 ? 's' : ''; ?>?" data-confirm-text="Bibs are re-issued with the current bib design. Bib numbers stay the same." data-confirm-btn="Regenerate" data-confirm-icon="question">
            <?php echo csrf_field(); ?><input type="hidden" name="do" value="regenerate"><input type="hidden" name="event" value="<?php echo $evId; ?>"><?php echo $hidFilters; ?>
            <button class="btn btn-pink" type="submit" style="white-space:nowrap"><?php echo ico('refresh'); ?> Regenerate bibs<?php echo $filtered ? ' (' . num($n) . ')' : ''; ?></button></form>
        <?php endif; ?>
        <?php $dlStyle = 'white-space:nowrap;background:var(--cyan);color:#fff;box-shadow:0 8px 24px -4px rgba(44,174,226,.45)'; $dlLabel = ($filtered ? 'Download filtered' : 'Download all') . ' (PDF)' . ($filtered && $fcnt['made'] > 0 ? ' (' . num($fcnt['made']) . ')' : ''); ?>
        <?php if ($fcnt['made'] > 0): ?><a class="btn" style="<?php echo $dlStyle; ?>" onmouseover="this.style.background='var(--cyan-deep)'" onmouseout="this.style.background='var(--cyan)'" href="bib_print.php?<?php echo e(http_build_query(['event' => $evId] + $fq + ['download' => 1])); ?>" target="_blank" rel="noopener"><?php echo ico('download'); ?> <?php echo e($dlLabel); ?></a>
        <?php else: ?><button class="btn" type="button" disabled title="Generate bibs first, then you can download them" style="<?php echo $dlStyle; ?>"><?php echo ico('download'); ?> <?php echo e($dlLabel); ?></button><?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<section class="panel">
    <div class="panel-head"><h2>Bib design</h2></div>
    <form method="post" action="bib_action.php" enctype="multipart/form-data" class="poster-drop" id="designForm">
        <?php echo csrf_field(); ?><input type="hidden" name="do" value="design"><input type="hidden" name="event" value="<?php echo $evId; ?>">
        <?php if ($design): ?><img src="<?php echo e(poster_url($design)); ?>" alt="Current bib design" style="width:132px;height:92px"><?php else: ?><span class="ph" style="width:132px;height:92px"><?php echo ico('image'); ?></span><?php endif; ?>
        <div style="flex:1;min-width:220px">
            <b style="font-family:var(--font-display)"><?php echo $design ? 'Your bib design is in use' : 'Using the standard bib look'; ?></b>
            <p class="hint" style="margin:.25rem 0 .6rem">Upload your own bib artwork (JPG, PNG or WebP, up to 3 MB, landscape about 1450 × 1000 px). Each runner's bib number is placed in the middle, so keep that area clear.</p>
            <div style="display:flex;gap:.5rem;flex-wrap:wrap">
                <label class="btn btn-ghost btn-sm" style="cursor:pointer"><?php echo ico('upload'); ?> <?php echo $design ? 'Replace design' : 'Upload design'; ?><input type="file" name="design" accept="image/jpeg,image/png,image/webp" hidden onchange="this.form.submit()"></label>
                <?php if ($design): ?><button class="btn btn-soft btn-sm" type="submit" form="designRemove"><?php echo ico('delete'); ?> Remove design</button><?php endif; ?>
            </div>
        </div>
    </form>
    <?php if ($design): ?><form method="post" action="bib_action.php" id="designRemove" data-confirm="Remove the bib design?" data-confirm-text="Bibs go back to the standard look." data-confirm-btn="Remove" data-confirm-icon="question"><?php echo csrf_field(); ?><input type="hidden" name="do" value="design_remove"><input type="hidden" name="event" value="<?php echo $evId; ?>"></form><?php endif; ?>
</section>

<section class="panel">
    <div class="panel-head"><h2>Bib numbering</h2><span style="color:var(--muted);font-size:13px"><?php echo num((int)$numStats['n']); ?> participant<?php echo (int)$numStats['n'] === 1 ? '' : 's'; ?><?php echo $numStats['n'] ? ' · now ' . (int)$numStats['lo'] . ' to ' . (int)$numStats['hi'] : ''; ?></span></div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:1rem">
        <form method="post" action="bib_action.php" data-confirm="Renumber the bibs?" data-confirm-text="Every participant, from the first to the last, gets a new number in the range you set. Reprint any bibs you already printed." data-confirm-btn="Renumber" data-confirm-icon="question"
              style="background:var(--ice);border:1.5px dashed var(--line);border-radius:var(--r);padding:1.1rem 1.2rem;display:flex;flex-direction:column;gap:.9rem">
            <?php echo csrf_field(); ?><input type="hidden" name="do" value="renumber"><input type="hidden" name="event" value="<?php echo $evId; ?>">
            <div><b style="font-family:var(--font-display);font-size:15px"><?php echo ico('format_list_numbered'); ?> Start and end number</b>
                <p class="hint" style="margin:.25rem 0 0">The first participant gets the start number and everyone after counts up, in their current order. The end number is optional: it caps the range, and new registrations stop when it is used up.</p></div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:.8rem">
                <div class="fld"><label for="bibStart">First number</label><input id="bibStart" type="number" name="bib_start" min="1" max="9999999" required value="<?php echo (int)($numStats['lo'] ?: $ev['bib_start']); ?>"></div>
                <div class="fld"><label for="bibEnd">Last number <span class="opt">(optional)</span></label><input id="bibEnd" type="number" name="bib_end" min="1" max="9999999" value="<?php echo $bibEnd ?: ''; ?>" placeholder="<?php echo $numStats['hi'] ? 'Now ' . (int)$numStats['hi'] : 'No limit'; ?>"></div>
            </div>
            <div style="margin-top:auto"><button class="btn btn-pink btn-sm" type="submit"><?php echo ico('check_circle'); ?> Apply numbering</button></div>
        </form>
        <form method="post" action="bib_action.php"
              style="background:var(--ice);border:1.5px dashed var(--line);border-radius:var(--r);padding:1.1rem 1.2rem;display:flex;flex-direction:column;gap:.9rem">
            <?php echo csrf_field(); ?><input type="hidden" name="do" value="prefix"><input type="hidden" name="event" value="<?php echo $evId; ?>">
            <div><b style="font-family:var(--font-display);font-size:15px"><?php echo ico('tag'); ?> Text before the number</b>
                <p class="hint" style="margin:.25rem 0 0">Shown in front of the bib number, for example <code>#</code> gives #1001. Leave it empty to show only the number (1001).</p></div>
            <div class="fld"><label for="bibPrefix">Prefix</label><input id="bibPrefix" type="text" name="prefix" maxlength="8" value="<?php echo e($bibPrefix); ?>" placeholder="None, number only"></div>
            <div style="margin-top:auto"><button class="btn btn-pink btn-sm" type="submit"><?php echo ico('save'); ?> Save prefix</button></div>
        </form>
    </div>
</section>

<?php if ($preview): ?>
<section class="panel">
    <div class="panel-head"><h2>Bib preview</h2><span style="color:var(--muted);font-size:13px">First <?php echo count($preview); ?> of <?php echo num($race['bibs']); ?> generated</span></div>
    <?php if ($design): ?>
    <div class="num-move" id="numMove">
        <span class="hint"><?php echo ico('open_with'); ?> Drag the bib number to where you want it. It applies to every bib of this event.</span>
        <form method="post" action="bib_action.php" id="numForm">
            <?php echo csrf_field(); ?><input type="hidden" name="do" value="design_pos"><input type="hidden" name="event" value="<?php echo $evId; ?>">
            <input type="hidden" name="num_x" id="numX" value="<?php echo e($numPos[0]); ?>"><input type="hidden" name="num_y" id="numY" value="<?php echo e($numPos[1]); ?>">
            <button class="btn btn-ghost btn-sm" type="button" id="numReset" data-x="50" data-y="50"><?php echo ico('center_focus_strong'); ?> Center</button>
            <button class="btn btn-pink btn-sm" type="submit" id="numSave" disabled><?php echo ico('save'); ?> Save position</button>
        </form>
    </div>
    <?php endif; ?>
    <div class="bib-grid<?php echo $design ? ' movable' : ''; ?>"><?php foreach ($preview as $r) echo bib_card($r, $design, $numPos, $bibPrefix); ?></div>
</section>
<?php endif; ?>

<form class="filters" method="get">
    <input type="hidden" name="event" value="<?php echo $evId; ?>">
    <div class="grow"><input type="search" name="q" value="<?php echo e($_GET['q'] ?? ''); ?>" placeholder="Search by name or bib no." aria-label="Search"></div>
    <select name="cat" data-auto aria-label="Category"><option value="">All categories</option>
        <?php foreach ($cats as $c): ?><option value="<?php echo (int)$c['category_id']; ?>"<?php echo (int)($_GET['cat'] ?? 0) === (int)$c['category_id'] ? ' selected' : ''; ?>><?php echo e($c['label']); ?></option><?php endforeach; ?></select>
    <select name="state" data-auto aria-label="Bib status"><option value="">All eligible</option><option value="missing"<?php echo $state === 'missing' ? ' selected' : ''; ?>>No bib yet</option><option value="generated"<?php echo $state === 'generated' ? ' selected' : ''; ?>>Generated</option></select>
    <button type="submit" hidden aria-hidden="true" tabindex="-1"></button>
</form>

<form method="post" action="bib_action.php" id="bibForm">
    <?php echo csrf_field(); ?><input type="hidden" name="do" value="generate"><input type="hidden" name="event" value="<?php echo $evId; ?>">
    <div class="sel-bar" id="selBar" hidden>
        <b><span id="selN">0</span> selected</b><span class="grow"></span>
        <button class="btn btn-pink btn-sm" type="submit"><?php echo ico('auto_awesome'); ?> Generate selected</button>
        <button class="btn btn-onDark btn-sm" type="button" id="printSel" data-event="<?php echo $evId; ?>"><?php echo ico('print'); ?> Print selected</button>
        <button class="btn btn-onDark btn-sm" type="button" id="dlSel" data-event="<?php echo $evId; ?>"><?php echo ico('download'); ?> Download selected</button>
    </div>
    <div class="panel flush" style="margin-top:<?php echo '0'; ?>">
    <?php if (!$rows): ?>
        <div class="empty"><?php echo ico('confirmation_number'); ?><b>No eligible runners here</b><p>Bibs are generated for confirmed and paid registrations.</p></div>
    <?php else: ?>
        <div class="table-wrap"><table class="tbl">
            <thead><tr><th style="width:36px"><input type="checkbox" data-all=".row-check" aria-label="Select all on this page"></th><th style="width:1%;white-space:nowrap">Bib</th><th>Participant</th><th style="width:1%;white-space:nowrap">Category</th><th style="width:1%;white-space:nowrap">Status</th><th class="r" style="width:1%;white-space:nowrap"></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $done = (bool)$r['bib_generated_at']; ?>
                <tr>
                    <td><input type="checkbox" class="row-check" name="ids[]" value="<?php echo (int)$r['registration_id']; ?>" aria-label="Select <?php echo e($r['first_name'] . ' ' . $r['last_name']); ?>"></td>
                    <td class="mono" style="font-size:16px;white-space:nowrap"><?php echo e($r['bib_number']); ?></td>
                    <td><span class="name"><?php echo e($r['first_name'] . ' ' . $r['last_name']); ?></span><span class="sub"><?php echo e($r['order_ref']); ?></span></td>
                    <td style="white-space:nowrap"><?php echo e($r['cat']); ?></td>
                    <td style="white-space:nowrap"><?php echo $done ? badge('Generated ' . ago($r['bib_generated_at']), 'green') : badge('No bib yet', 'amber'); ?></td>
                    <td class="r" style="white-space:nowrap"><?php if ($done): ?>
                        <a class="icon-act" href="bib_print.php?event=<?php echo $evId; ?>&ids=<?php echo (int)$r['registration_id']; ?>" target="_blank" rel="noopener" title="Print this bib" aria-label="Print bib <?php echo e($r['bib_number']); ?>"><?php echo ico('print'); ?></a>
                        <a class="icon-act" href="bib_print.php?event=<?php echo $evId; ?>&ids=<?php echo (int)$r['registration_id']; ?>&download=1" target="_blank" rel="noopener" title="Download this bib (PDF)" aria-label="Download bib <?php echo e($r['bib_number']); ?>"><?php echo ico('download'); ?></a>
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php echo $pagerHtml; ?>
    <?php endif; ?>
    </div>
</form>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>