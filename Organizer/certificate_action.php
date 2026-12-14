<?php
require_once __DIR__ . '/includes/bootstrap.php';
$me  = require_org();
$pdo = getDbConnection();
require_post();

$evId = (int)($_POST['event'] ?? 0);
$ev   = require_approved_event($evId, 'events.php');
$qs   = preg_replace('/[^A-Za-z0-9_=&%.\-]/', '', (string)($_POST['qs'] ?? ''));
$back = 'certificates.php?' . ($qs !== '' ? $qs : 'event=' . $evId);
$do   = (string)($_POST['do'] ?? '');
cert_ensure_table($pdo);

/** Finishers = confirmed runners of this event whose event day has arrived (same rule as the runner's Completed Fun Runs). */
const CERT_ELIGIBLE = "r.status = 'confirmed' AND m.date_tba = 0 AND DATE(m.event_datetime) <= CURDATE()";

if ($do === 'upload') {
    $rid = (int)($_POST['id'] ?? 0);
    $q = $pdo->prepare('SELECT r.registration_id, u.first_name, u.last_name FROM registration r JOIN marathon m ON m.marathon_id = r.marathon_id JOIN user u ON u.user_id = r.user_id WHERE r.registration_id = ? AND r.marathon_id = ? AND ' . CERT_ELIGIBLE);
    $q->execute([$rid, $evId]);
    $reg = $q->fetch();
    if (!$reg) { flash('That runner is not eligible for a certificate yet.', 'error'); redirect($back); }

    [$path, $type, $err] = save_certificate_file($_FILES['certificate'] ?? []);
    if ($err) { flash($err, 'error'); redirect($back); }

    $old = $pdo->prepare('SELECT file_path FROM finisher_certificate WHERE registration_id = ?');
    $old->execute([$rid]);
    $oldPath = $old->fetchColumn() ?: null;
    $name = mb_substr(basename((string)($_FILES['certificate']['name'] ?? '')), 0, 150);
    $pdo->prepare('REPLACE INTO finisher_certificate (registration_id, file_path, file_type, original_name, uploaded_by) VALUES (?,?,?,?,?)')
        ->execute([$rid, $path, $type, $name, $me['user_id']]);
    if ($oldPath && $oldPath !== $path) cert_release_file($pdo, $oldPath);
    audit('certificate.upload', 'registration', $rid, $evId, 'Uploaded finisher certificate for ' . $reg['first_name'] . ' ' . $reg['last_name']);
    flash('Certificate uploaded for ' . $reg['first_name'] . ' ' . $reg['last_name'] . '. The runner can now see it under Race Bibs & Finisher Certificates.');
    redirect($back);
}

if ($do === 'bulk') {
    $q = $pdo->prepare('SELECT r.registration_id FROM registration r JOIN marathon m ON m.marathon_id = r.marathon_id LEFT JOIN finisher_certificate fc ON fc.registration_id = r.registration_id WHERE r.marathon_id = ? AND fc.registration_id IS NULL AND ' . CERT_ELIGIBLE);
    $q->execute([$evId]);
    $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) { flash('Every finisher already has a certificate.', 'error'); redirect($back); }

    [$path, $type, $err] = save_certificate_file($_FILES['certificate'] ?? []);
    if ($err) { flash($err, 'error'); redirect($back); }
    $name = mb_substr(basename((string)($_FILES['certificate']['name'] ?? '')), 0, 150);
    $ins = $pdo->prepare('INSERT IGNORE INTO finisher_certificate (registration_id, file_path, file_type, original_name, uploaded_by) VALUES (?,?,?,?,?)');
    foreach ($ids as $id) $ins->execute([(int)$id, $path, $type, $name, $me['user_id']]);
    audit('certificate.bulk', 'event', $evId, $evId, 'Applied one certificate file to ' . count($ids) . ' finishers');
    flash('The certificate was added for ' . count($ids) . ' finisher' . (count($ids) === 1 ? '' : 's') . '.');
    redirect($back);
}

if ($do === 'remove') {
    $rid = (int)($_POST['id'] ?? 0);
    $q = $pdo->prepare('SELECT fc.file_path FROM finisher_certificate fc JOIN registration r ON r.registration_id = fc.registration_id WHERE fc.registration_id = ? AND r.marathon_id = ?');
    $q->execute([$rid, $evId]);
    $path = $q->fetchColumn();
    if ($path === false) { flash('No certificate to remove.', 'error'); redirect($back); }
    $pdo->prepare('DELETE FROM finisher_certificate WHERE registration_id = ?')->execute([$rid]);
    cert_release_file($pdo, $path);
    audit('certificate.remove', 'registration', $rid, $evId, 'Removed finisher certificate');
    flash('Certificate removed.');
    redirect($back);
}

flash('Unknown action.', 'error');
redirect($back);
