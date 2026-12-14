<?php
require_once __DIR__ . '/includes/stats.php';
require_once __DIR__ . '/includes/lists.php';
$me  = require_org();
$pdo = getDbConnection();
cert_ensure_table($pdo);
$events = my_events_simple($pdo);

$evId = chosen_event();
if (!$evId && $events) {   // open the approved event whose race day has arrived first
    $best = $pdo->query("SELECT m.marathon_id FROM marathon m WHERE " . scope('m') . " AND m.status IN ('published','cancelled') ORDER BY (m.date_tba = 0 AND DATE(m.event_datetime) <= CURDATE()) DESC, m.event_datetime DESC LIMIT 1")->fetchColumn();
    if ($best) redirect('certificates.php?event=' . (int)$best);
}
$ev = $evId ? require_approved_event($evId, 'events.php') : null;
$dayReached = $ev && empty($ev['date_tba']) && date('Y-m-d', strtotime($ev['event_datetime'])) <= date('Y-m-d');

// finishers = confirmed runners whose event day has arrived (same rule as the runner's Completed Fun Runs)
$state = in_array($_GET['state'] ?? '', ['uploaded', 'missing'], true) ? $_GET['state'] : '';
$extra = ['r.status = "confirmed"', '(m.date_tba = 0 AND DATE(m.event_datetime) <= CURDATE())'];
if ($state === 'uploaded') $extra[] = 'fc.registration_id IS NOT NULL';
if ($state === 'missing')  $extra[] = 'fc.registration_id IS NULL';
unset($_GET['kit'], $_GET['pay'], $_GET['bib']);
[$where, $args] = reg_where(['extra' => $extra, 'bib_in_q' => true]);

$FC = ' LEFT JOIN finisher_certificate fc ON fc.registration_id = r.registration_id ';
$tot = ['eligible' => 0, 'uploaded' => 0];
if ($evId) {
    $t = $pdo->query("SELECT COUNT(*) AS n, COUNT(fc.registration_id) AS u FROM registration r JOIN marathon m ON m.marathon_id = r.marathon_id $FC WHERE r.marathon_id = $evId AND r.status = 'confirmed' AND m.date_tba = 0 AND DATE(m.event_datetime) <= CURDATE()")->fetch();
    $tot = ['eligible' => (int)$t['n'], 'uploaded' => (int)$t['u']];
}
$missing = $tot['eligible'] - $tot['uploaded'];

$cnt = $pdo->prepare('SELECT COUNT(*)' . REG_FROM . $FC . LATEST_PAYMENT_JOIN . " $where");
$cnt->execute($args);
[$off, $pagerHtml] = pager((int)$cnt->fetchColumn(), 20);
$st = $pdo->prepare('SELECT ' . REG_COLS . ', fc.file_path, fc.file_type, fc.original_name, fc.uploaded_at' . REG_FROM . $FC . LATEST_PAYMENT_JOIN . " $where ORDER BY r.bib_number LIMIT 20 OFFSET $off");
$st->execute($args);
$rows = $st->fetchAll();
$cats = my_categories($pdo, $evId);
$qs = e($_SERVER['QUERY_STRING'] ?? '');
$accept = 'image/jpeg,image/png,image/webp,application/pdf';

$pageTitle = 'Finisher Certificates';
$active = 'certificates';
include __DIR__ . '/includes/header.php';
if (approval_gate($pdo, $events, $pageTitle)) { include __DIR__ . '/includes/footer.php'; exit; }
?>
<style>
.cert-event select{background-color:#e0f2fe;border:2px solid var(--cyan);color:#075985;font-weight:700;padding:.75rem 2.4rem .75rem 1.1rem;box-shadow:0 4px 14px rgba(44,174,226,.25);cursor:pointer;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' fill='none' stroke='%230284c7' stroke-width='2.5'%3E%3Cpath d='m1 1 5 5 5-5'/%3E%3C/svg%3E")}
.cert-event select:hover{background-color:#bae6fd}
.cert-event select:focus{background-color:#fff;border-color:#0284c7;box-shadow:0 0 0 4px rgba(44,174,226,.25)}
</style>
<div class="page-head">
    <div style="flex:1 1 100%"><div style="display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap"><h1 style="margin:0">Finisher certificates</h1></div><p>Upload a certificate photo or PDF for each finisher. Runners see it under <b>Race Bibs &amp; Finisher Certificates</b> in their profile and can download it.</p></div>
</div>

<?php if (!$ev): ?>
    <div class="panel"><div class="empty"><?php echo ico('event_busy'); ?><b>No events yet</b><p>Create an event first. Certificates are for runners who completed your event.</p><a class="btn btn-pink btn-sm" href="event_form.php">Create event</a></div></div>
<?php else: ?>

<section class="grid-3" style="grid-template-columns:repeat(3,minmax(0,1fr))">
    <div class="kpi"><span class="icon-chip"><?php echo ico('groups'); ?></span><b><?php echo num($tot['eligible']); ?></b><span>Finishers</span><small>Confirmed, event day reached</small></div>
    <div class="kpi"><span class="icon-chip green"><?php echo ico('task_alt'); ?></span><b><?php echo num($tot['uploaded']); ?></b><span>Certificates uploaded</span></div>
    <div class="kpi"><span class="icon-chip pink"><?php echo ico('donut_large'); ?></span><b><?php echo pct($tot['uploaded'], $tot['eligible']); ?>%</b><span>Done</span><div class="bar" style="margin-top:.3rem"><i style="width:<?php echo pct($tot['uploaded'], $tot['eligible']); ?>%"></i></div></div>
</section>

<?php if (!$dayReached): ?>
    <div class="warn"><?php echo ico('schedule'); ?><span>Certificates can be uploaded once the event day arrives (<?php echo !empty($ev['date_tba']) ? 'the date is still to be announced' : e(date('M j, Y', strtotime($ev['event_datetime']))); ?>).</span></div>
<?php endif; ?>

<?php if ($dayReached && $missing > 0): ?>
<div class="panel" style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:center;justify-content:space-between">
    <div style="flex:1 1 100%"><b style="font-family:var(--font-display)"><?php echo e($ev['marathon_name']); ?></b>
        <div style="color:var(--muted);font-size:13px">Have one certificate design for everyone? Apply the same photo or PDF to every finisher who has none yet. You can still replace any single runner's file afterwards.</div></div>
    <form method="post" action="certificate_action.php" enctype="multipart/form-data" style="margin-left:auto">
        <?php echo csrf_field(); ?><input type="hidden" name="do" value="bulk"><input type="hidden" name="event" value="<?php echo $evId; ?>"><input type="hidden" name="qs" value="<?php echo $qs; ?>">
        <label class="btn btn-pink"><?php echo ico('upload_file'); ?> Upload one file for all (<?php echo num($missing); ?>)
            <input type="file" name="certificate" accept="<?php echo $accept; ?>" hidden onchange="if(this.files.length){var f=this.form;if(window.Swal){Swal.fire({icon:'question',title:'Apply this file to <?php echo (int)$missing; ?> finisher<?php echo $missing > 1 ? 's' : ''; ?>?',text:'Finishers who already have a certificate are not changed.',showCancelButton:true,confirmButtonText:'Apply to all'}).then(function(r){if(r.isConfirmed)f.submit();else f.reset();});}else if(confirm('Apply this file to every finisher without a certificate?'))f.submit();else f.reset();}"></label>
    </form>
</div>
<?php endif; ?>

<form class="filters" method="get">
    <div class="grow"><input type="search" name="q" value="<?php echo e($_GET['q'] ?? ''); ?>" placeholder="Search name or bib no." aria-label="Search by name or bib number"></div>
    <select name="event" aria-label="Event" onchange="location.href='certificates.php?event='+encodeURIComponent(this.value)"><?php foreach ($events as $m): ?><option value="<?php echo (int)$m['marathon_id']; ?>"<?php echo $evId === (int)$m['marathon_id'] ? ' selected' : ''; ?>><?php echo e($m['marathon_name']); ?></option><?php endforeach; ?></select>
    <select name="cat" data-auto aria-label="Category" style="width:210px"><option value="">All categories</option>
        <?php foreach ($cats as $c): ?><option value="<?php echo (int)$c['category_id']; ?>"<?php echo (int)($_GET['cat'] ?? 0) === (int)$c['category_id'] ? ' selected' : ''; ?>><?php echo e($c['label']); ?></option><?php endforeach; ?></select>
    <select name="state" data-auto aria-label="Certificate status" style="margin-left:auto;width:210px"><option value="">All finishers</option><option value="missing"<?php echo $state === 'missing' ? ' selected' : ''; ?>>No certificate yet</option><option value="uploaded"<?php echo $state === 'uploaded' ? ' selected' : ''; ?>>Certificate uploaded</option></select>
    <button type="submit" hidden aria-hidden="true" tabindex="-1"></button>
</form>

<div class="panel flush" id="cert-results">
<?php if (!$rows): ?>
    <div class="empty"><?php echo ico('workspace_premium'); ?><b>No finishers here</b><p><?php echo $dayReached ? 'No confirmed runners match these filters.' : 'Finishers appear once the event day arrives.'; ?></p></div>
<?php else: ?>
    <div class="table-wrap"><table class="tbl">
        <thead><tr><th>Bib</th><th>Participant</th><th>Category</th><th>Certificate</th><th class="r"></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $has = !empty($r['file_path']); $nm = $r['first_name'] . ' ' . $r['last_name']; ?>
            <tr>
                <td class="mono" style="font-size:16px"><?php echo e($r['bib_number']); ?></td>
                <td><span class="name"><?php echo e($nm); ?></span><span class="sub"><?php echo e($r['order_ref']); ?></span></td>
                <td><?php echo e($r['cat']); ?></td>
                <td><?php if ($has): ?>
                    <a href="../Runner/<?php echo e($r['file_path']); ?>" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;gap:.6rem;text-decoration:none;color:inherit">
                        <?php if ($r['file_type'] === 'image'): ?><img src="../Runner/<?php echo e($r['file_path']); ?>" alt="" style="width:54px;height:40px;object-fit:cover;border-radius:6px;border:1px solid var(--line,#e5e7ef)"><?php else: ?><span class="icon-chip" style="width:40px;height:40px"><?php echo ico('picture_as_pdf'); ?></span><?php endif; ?>
                        <span><?php echo badge('Uploaded ' . ago($r['uploaded_at']), 'green'); ?><span class="sub" style="display:block"><?php echo e($r['original_name'] ?: ($r['file_type'] === 'pdf' ? 'PDF file' : 'Image')); ?></span></span></a>
                    <?php else: ?><?php echo badge('No certificate yet', 'amber'); ?><?php endif; ?></td>
                <td class="r" style="white-space:nowrap">
                    <form method="post" action="certificate_action.php" enctype="multipart/form-data" style="display:inline">
                        <?php echo csrf_field(); ?><input type="hidden" name="do" value="upload"><input type="hidden" name="event" value="<?php echo $evId; ?>"><input type="hidden" name="id" value="<?php echo (int)$r['registration_id']; ?>"><input type="hidden" name="qs" value="<?php echo $qs; ?>">
                        <label class="btn <?php echo $has ? 'btn-soft' : 'btn-pink'; ?> btn-sm" title="JPG, PNG, WebP or PDF, up to 5 MB"><?php echo ico('upload'); ?> <?php echo $has ? 'Replace' : 'Upload'; ?>
                            <input type="file" name="certificate" accept="<?php echo $accept; ?>" hidden onchange="if(this.files.length)this.form.submit()"></label>
                    </form>
                    <?php if ($has): ?>
                    <form method="post" action="certificate_action.php" style="display:inline" data-confirm="Are you sure you want to delete this certificate?" data-confirm-text="The certificate for <?php echo e($nm); ?> will be deleted and they will no longer see it in their profile. This cannot be undone." data-confirm-btn="Yes, delete" data-confirm-icon="warning">
                        <?php echo csrf_field(); ?><input type="hidden" name="do" value="remove"><input type="hidden" name="event" value="<?php echo $evId; ?>"><input type="hidden" name="id" value="<?php echo (int)$r['registration_id']; ?>"><input type="hidden" name="qs" value="<?php echo $qs; ?>">
                        <button class="icon-act" type="submit" title="Remove certificate" aria-label="Remove certificate for <?php echo e($nm); ?>"><?php echo ico('delete'); ?></button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php echo $pagerHtml; ?>
<?php endif; ?>
</div>
<?php endif; ?>
<script>
(function(){
    var form=document.querySelector('form.filters');
    if(!form||!window.fetch||!window.DOMParser)return;
    var timer=null,ctrl=null;
    function run(){
        var p=new URLSearchParams(new FormData(form));
        var url=location.pathname+'?'+p.toString();
        if(ctrl)ctrl.abort();
        ctrl=new AbortController();
        fetch(url,{signal:ctrl.signal,credentials:'same-origin'}).then(function(r){return r.text();}).then(function(html){
            var doc=new DOMParser().parseFromString(html,'text/html');
            var fresh=doc.getElementById('cert-results'),cur=document.getElementById('cert-results');
            if(fresh&&cur){cur.innerHTML=fresh.innerHTML;history.replaceState(null,'',url);}
        }).catch(function(e){if(e.name!=='AbortError')form.submit();});
    }
    ['q'].forEach(function(n){
        var el=form.elements[n];
        if(!el)return;
        el.addEventListener('input',function(){clearTimeout(timer);timer=setTimeout(run,250);});
    });
    form.addEventListener('submit',function(e){e.preventDefault();clearTimeout(timer);run();});
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>