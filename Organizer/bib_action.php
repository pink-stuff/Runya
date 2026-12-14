<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/bib.php';
require_once __DIR__ . '/../Runner/includes/bib_format.php';
require_once __DIR__ . '/includes/stats.php';
require_once __DIR__ . '/includes/lists.php';
$me  = require_org();
$pdo = getDbConnection();
require_post();

$evId = (int)($_POST['event'] ?? 0);
$ev   = require_approved_event($evId, 'bibs.php');
$back = 'bibs.php?event=' . $evId;
$do   = (string)($_POST['do'] ?? '');


/** Registration IDs of the confirmed runners matching the Bib Generation filters (search + category) sent with the button. */
function filtered_bib_ids(PDO $pdo, int $evId, string $bibState): array
{
    $_GET = ['event' => $evId, 'q' => (string)($_POST['q'] ?? ''), 'cat' => (int)($_POST['cat'] ?? 0)];
    $extra = ['r.status = "confirmed"', $bibState === 'missing' ? 'r.bib_generated_at IS NULL' : 'r.bib_generated_at IS NOT NULL'];
    [$where, $args] = reg_where(['extra' => $extra, 'bib_in_q' => true]);
    $st = $pdo->prepare('SELECT r.registration_id' . REG_FROM . LATEST_PAYMENT_JOIN . " $where");
    $st->execute($args);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

if ($do === 'prefix') {
    bib_format_ensure($pdo);
    $prefix = trim((string)($_POST['prefix'] ?? ''));
    if (mb_strlen($prefix) > 8) { flash('The text before the bib number can be up to 8 characters. Leave it empty to show the number only.', 'error'); redirect($back); }
    $pdo->prepare('UPDATE marathon SET bib_prefix = ? WHERE marathon_id = ?')->execute([$prefix, $evId]);
    audit('bib.format', 'event', $evId, $evId, 'Bib number shown as ' . ($prefix === '' ? 'number only' : '"' . $prefix . '" + number') . ' for ' . $ev['marathon_name']);
    flash($prefix === '' ? 'Bibs now show the number only (no #).' : 'Bibs now show "' . $prefix . '" before the number.');
    redirect($back);
}

if ($do === 'renumber') {
    // give every participant (first to last, in their current bib order) a number from the new start; cancelled registrations keep theirs
    bib_format_ensure($pdo);
    $start = (int)($_POST['bib_start'] ?? 0);
    $endRaw = trim((string)($_POST['bib_end'] ?? ''));
    $end = $endRaw === '' ? null : (int)$endRaw;
    if ($start < 1 || $start > 9999999) { flash('The first bib number must be between 1 and 9,999,999.', 'error'); redirect($back); }
    if ($end !== null && ($end < $start || $end > 9999999)) { flash('The last bib number must be at least the first number, and at most 9,999,999.', 'error'); redirect($back); }
    try {
        $pdo->beginTransaction();
        $ids = $pdo->query("SELECT registration_id FROM registration WHERE marathon_id = $evId AND status <> 'cancelled' ORDER BY bib_number, registration_id FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
        $held = array_flip(array_map('intval', $pdo->query("SELECT bib_number FROM registration WHERE marathon_id = $evId AND status = 'cancelled'")->fetchAll(PDO::FETCH_COLUMN)));
        $n = count($ids);
        // numbers still free in the range (a cancelled runner's number is skipped)
        $nums = [];
        for ($x = $start; count($nums) < $n; $x++) {
            if ($x > 9999999 || ($end !== null && $x > $end)) break;
            if (!isset($held[$x])) $nums[] = $x;
        }
        if (count($nums) < $n) {
            $pdo->rollBack();
            flash('That range is too small: ' . number_format($n) . ' participant' . ($n === 1 ? '' : 's') . ' need numbers but only ' . number_format(count($nums)) . ' fit between ' . $start . ' and ' . ($end ?? 9999999) . '. Make the range larger.', 'error');
            redirect($back);
        }
        $pdo->exec("UPDATE registration SET bib_number = bib_number + 2000000000 WHERE marathon_id = $evId AND status <> 'cancelled'");   // park them so numbers never collide mid-way
        $up = $pdo->prepare('UPDATE registration SET bib_number = ? WHERE registration_id = ?');
        foreach ($ids as $i => $rid) $up->execute([$nums[$i], $rid]);
        $first = $nums[0] ?? $start; $last = $n ? $nums[$n - 1] : $start;
        $pdo->prepare('UPDATE marathon SET bib_start = ?, bib_end = ? WHERE marathon_id = ?')->execute([$start, $end, $evId]);
        audit('bib.renumber', 'event', $evId, $evId, 'Renumbered ' . $n . ' bib(s) to ' . $first . '–' . $last . ($end !== null ? ' (range ends at ' . $end . ')' : '') . ' for ' . $ev['marathon_name']);
        $pdo->commit();
        flash($n ? number_format($n) . ' bib' . ($n === 1 ? '' : 's') . ' renumbered: ' . $first . ' to ' . $last . '. Reprint any bibs you already printed.' : 'Bib range saved. New registrations will be numbered from ' . $start . '.');
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('Could not renumber the bibs. Please try again.', 'error');
    }
    redirect($back);
}

if ($do === 'design') {
    bib_design_ensure_table($pdo);
    [$path, $err] = save_image($_FILES['design'] ?? [], 'bib_designs', 3_000_000, 300);
    if (!$path && !$err) $err = 'Choose an image to upload.';
    if ($err) { flash($err, 'error'); redirect($back); }
    $old = bib_design_path($pdo, $evId);
    $name = mb_substr(basename((string)($_FILES['design']['name'] ?? '')), 0, 150);
    $pdo->prepare('INSERT INTO bib_design (marathon_id, file_path, original_name, uploaded_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE file_path = VALUES(file_path), original_name = VALUES(original_name), uploaded_by = VALUES(uploaded_by), uploaded_at = NOW()')->execute([$evId, $path, $name, $me['user_id']]);
    if ($old && $old !== $path) delete_upload($old);
    audit('bib.design', 'event', $evId, $evId, 'Uploaded bib design for ' . $ev['marathon_name']);
    flash('Bib design uploaded. Your bibs now use it in the preview and the print sheet.');
    redirect($back);
}

if ($do === 'design_pos') {
    bib_design_ensure_table($pdo);
    if (!bib_design_path($pdo, $evId)) { flash('Upload a bib design first, then you can move the bib number on it.', 'error'); redirect($back); }
    $x = max(5, min(95, (float)($_POST['num_x'] ?? 50)));
    $y = max(5, min(95, (float)($_POST['num_y'] ?? 50)));
    $pdo->prepare('UPDATE bib_design SET num_x = ?, num_y = ? WHERE marathon_id = ?')->execute([$x, $y, $evId]);
    audit('bib.design', 'event', $evId, $evId, 'Moved the bib number for ' . $ev['marathon_name']);
    flash('Bib number position saved. Printed and downloaded bibs, and runners\' bibs, use it too.');
    redirect($back);
}

if ($do === 'design_remove') {
    bib_design_ensure_table($pdo);
    $old = bib_design_path($pdo, $evId);
    $pdo->prepare('DELETE FROM bib_design WHERE marathon_id = ?')->execute([$evId]);
    if ($old) delete_upload($old);
    audit('bib.design', 'event', $evId, $evId, 'Removed bib design for ' . $ev['marathon_name']);
    flash('Bib design removed. Bibs use the standard look again.');
    redirect($back);
}

if ($do === 'regenerate') {
    // re-issue bibs that already exist so they pick up the current bib design (bib numbers stay the same)
    try {
        $ids = filtered_bib_ids($pdo, $evId, 'generated');
        $n = 0;
        if ($ids) {
            $st = $pdo->prepare("UPDATE registration SET bib_generated_at = NOW(), bib_generated_by = ? WHERE marathon_id = ? AND status = 'confirmed' AND bib_generated_at IS NOT NULL AND registration_id IN (" . implode(',', $ids) . ')');
            $st->execute([$me['user_id'], $evId]);
            $n = $st->rowCount();
        }
        audit('bib.regenerate', 'event', $evId, $evId, "Regenerated $n bib(s) for " . $ev['marathon_name']);
        flash($n ? "$n bib" . ($n > 1 ? 's' : '') . ' regenerated with the current design. Preview and print them again.' : 'No bibs to regenerate.', $n ? 'success' : 'error');
    } catch (Throwable $ex) {
        flash('Could not regenerate bibs. Please try again.', 'error');
    }
    redirect($back);
}

if ($do === 'generate') {
    // refuse to print while the event has duplicate bib numbers
    $dup = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT bib_number FROM registration WHERE marathon_id = $evId AND status <> 'cancelled' GROUP BY bib_number HAVING COUNT(*) > 1) d")->fetchColumn();
    if ($dup) { flash('Duplicate bib numbers exist in this event. Contact the Admin before generating bibs.', 'error'); redirect($back); }

    $sql = "SELECT registration_id FROM registration WHERE marathon_id = $evId AND status = 'confirmed' AND bib_generated_at IS NULL";
    if (empty($_POST['all'])) {
        $ids = array_filter(array_map('intval', (array)($_POST['ids'] ?? [])));
        if (!$ids) { flash('Select at least one runner.', 'error'); redirect($back); }
    } else {
        $ids = filtered_bib_ids($pdo, $evId, 'missing');   // everyone without a bib who matches the current filters
        if (!$ids) { flash('Nothing to generate. Those runners already have bibs, or are not confirmed.', 'error'); redirect($back); }
    }
    $sql .= ' AND registration_id IN (' . implode(',', $ids) . ')';
    try {
        $pdo->beginTransaction();
        $todo = $pdo->query($sql . ' ORDER BY bib_number FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
        $up = $pdo->prepare('UPDATE registration SET bib_generated_at = NOW(), bib_generated_by = ? WHERE registration_id = ? AND bib_generated_at IS NULL');
        $n = 0;
        foreach ($todo as $rid) { $up->execute([$me['user_id'], $rid]); $n += $up->rowCount(); }
        audit('bib.generate', 'event', $evId, $evId, "Generated $n bib(s) for " . $ev['marathon_name']);
        if ($n) notify_me('bib', "$n bib" . ($n > 1 ? 's' : '') . ' generated', $ev['marathon_name'], $evId, 'bibs.php?event=' . $evId);
        $pdo->commit();
        flash($n ? "$n bib" . ($n > 1 ? 's' : '') . ' generated. They are ready to preview and print.' : 'Nothing to generate. Those runners already have bibs, or are not confirmed.', $n ? 'success' : 'error');
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('Could not generate bibs. Please try again.', 'error');
    }
    redirect($back);
}

flash('Unknown action.', 'error');
redirect($back);