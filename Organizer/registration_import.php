<?php
/**
 * Registrations: sample CSV download + CSV import (walk-in / offline registrations).
 *   GET  ?sample=1  -> a sample CSV filled with one of your published events and one of its categories
 *   POST            -> imports the uploaded CSV (max 500 rows, 1 MB)
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/lists.php';
require_once __DIR__ . '/../Runner/includes/bib_format.php';
$me  = require_org();
$pdo = getDbConnection();

const IMPORT_HEADERS = ['Event', 'Category', 'First name', 'Last name', 'Email', 'Contact', 'Gender', 'Birth date', 'Emergency contact name', 'Emergency contact phone', 'Team', 'Payment status', 'Payment method', 'Payment reference'];

/* ---------- sample file ---------- */
if (isset($_GET['sample'])) {
    $evName = 'Your Event Name';
    $catLabel = '5K Fun Run';
    $ev = $pdo->query("SELECT m.marathon_id, m.marathon_name FROM marathon m WHERE " . scope('m') . " AND " . approved_clause('m') . " ORDER BY m.event_datetime DESC LIMIT 1")->fetch();
    if ($ev) {
        $evName = $ev['marathon_name'];
        $c = $pdo->prepare('SELECT label FROM category WHERE marathon_id = ? ORDER BY distance_km LIMIT 1');
        $c->execute([$ev['marathon_id']]);
        $catLabel = $c->fetchColumn() ?: $catLabel;
    }
    csv_download('registrations-import-sample.csv', IMPORT_HEADERS, [
        [$evName, $catLabel, 'Juan', 'Dela Cruz', 'juan.delacruz.sample@example.com', '09171234567', 'male', '1995-06-15', 'Maria Dela Cruz', '09181234567', 'Sogod Runners', 'paid', 'cash', 'CASH-0001'],
    ]);
}

require_post();
$back = 'registrations.php';

if (empty($_FILES['csv']['name']) || ($_FILES['csv']['error'] ?? 0) !== UPLOAD_ERR_OK) { flash('Choose a CSV file to import.', 'error'); redirect($back); }
if ($_FILES['csv']['size'] > 1_000_000) { flash('The CSV must be under 1 MB.', 'error'); redirect($back); }
if (strtolower(pathinfo($_FILES['csv']['name'], PATHINFO_EXTENSION)) !== 'csv') { flash('Upload a .csv file.', 'error'); redirect($back); }

$fh = fopen($_FILES['csv']['tmp_name'], 'r');
$first = fgets($fh);
if ($first === false) { flash('The file is empty.', 'error'); redirect($back); }
$first = preg_replace('/^\xEF\xBB\xBF/', '', $first);
$delim = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
rewind($fh);
$head = fgetcsv($fh, 0, $delim);
$norm = fn($s) => preg_replace('/[^a-z0-9]/', '', strtolower(preg_replace('/^\xEF\xBB\xBF/', '', (string)$s)));
$col = [];
foreach ($head as $i => $h) $col[$norm($h)] = $i;
foreach (['category', 'firstname', 'lastname', 'email', 'emergencycontactname', 'emergencycontactphone'] as $need) {
    if (!isset($col[$need])) { flash('Missing column. Download the sample CSV and keep its header row.', 'error'); redirect($back); }
}
$get = function (array $row, string $key) use ($col): string { return isset($col[$key], $row[$col[$key]]) ? trim((string)$row[$col[$key]]) : ''; };

// my approved events (by lowercase name) and an optional event picked in the form
$events = [];
foreach ($pdo->query("SELECT m.marathon_id, m.marathon_name, m.bib_start, m.status FROM marathon m WHERE " . scope('m') . " AND m.status = 'published'")->fetchAll() as $m) {
    $events[mb_strtolower($m['marathon_name'])] = $m;
}
$picked = (int)($_POST['marathon_id'] ?? 0);
$pickedEv = null;
foreach ($events as $m) if ((int)$m['marathon_id'] === $picked) $pickedEv = $m;
if (!$events) { flash('You have no published events to import registrations into.', 'error'); redirect($back); }

$canPay = (int)$me['can_record_payments'] === 1;
$done = 0; $newUsers = 0; $payDowngraded = 0; $errors = []; $line = 1;
$catCache = [];

while (($row = fgetcsv($fh, 0, $delim)) !== false) {
    $line++;
    if (!array_filter($row, fn($v) => trim((string)$v) !== '')) continue;
    if ($line - 1 > 500) { $errors[] = 'Stopped at row 500 (limit).'; break; }
    $fail = function (string $why) use (&$errors, $line) { if (count($errors) < 8) $errors[] = "Row $line: $why"; else $errors[count($errors) - 1] = '…and more rows with errors'; };

    $evName = $get($row, 'event');
    $ev = $pickedEv ?: ($events[mb_strtolower($evName)] ?? null);
    if (!$ev) { $fail($evName === '' ? 'no event (pick one above or fill the Event column).' : '"' . $evName . '" is not one of your published events.'); continue; }
    $evId = (int)$ev['marathon_id'];

    if (!isset($catCache[$evId])) {
        $cs = $pdo->prepare('SELECT category_id, label, title, reg_fee FROM category WHERE marathon_id = ?');
        $cs->execute([$evId]);
        $catCache[$evId] = $cs->fetchAll();
    }
    $catName = mb_strtolower($get($row, 'category'));
    $cat = null;
    foreach ($catCache[$evId] as $c) if (mb_strtolower($c['label']) === $catName || mb_strtolower((string)$c['title']) === $catName) $cat = $c;
    if (!$cat) { $fail('category "' . $get($row, 'category') . '" not found in ' . $ev['marathon_name'] . '.'); continue; }

    $fn = mb_substr($get($row, 'firstname'), 0, 50); $ln = mb_substr($get($row, 'lastname'), 0, 50);
    $email = mb_strtolower($get($row, 'email'));
    $emN = mb_substr($get($row, 'emergencycontactname'), 0, 100); $emP = $get($row, 'emergencycontactphone');
    $phone = $get($row, 'contact');
    $gender = mb_strtolower($get($row, 'gender'));
    $birth = $get($row, 'birthdate');
    if ($fn === '' || $ln === '') { $fail('first and last name are required.'); continue; }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) { $fail('invalid email.'); continue; }
    if ($emN === '' || !preg_match('/^[0-9+\-\s]{7,20}$/', $emP)) { $fail('emergency contact name and a valid phone are required.'); continue; }
    if ($phone !== '' && !preg_match('/^[0-9+\-\s]{7,20}$/', $phone)) { $fail('invalid contact number.'); continue; }
    if (!in_array($gender, ['male', 'female', 'undisclosed'], true)) $gender = null;
    $birthSql = null;
    if ($birth !== '') {
        $t = strtotime($birth);
        if (!$t || $t > time()) { $fail('invalid birth date (use YYYY-MM-DD).'); continue; }
        $birthSql = date('Y-m-d', $t);
    }
    $payStatus = mb_strtolower($get($row, 'paymentstatus')) === 'paid' ? 'paid' : 'pending';
    $method = in_array(mb_strtolower($get($row, 'paymentmethod')), ['gcash', 'cash', 'bank', 'other'], true) ? mb_strtolower($get($row, 'paymentmethod')) : 'cash';
    $ref = mb_substr($get($row, 'paymentreference'), 0, 60);
    $team = mb_substr($get($row, 'team'), 0, 100);

    try {
        $pdo->beginTransaction();
        $u = $pdo->prepare('SELECT user_id, role FROM user WHERE email = ? FOR UPDATE');
        $u->execute([$email]);
        $user = $u->fetch();
        if ($user && $user['role'] !== 'user') { $pdo->rollBack(); $fail($email . ' belongs to a non-runner account.'); continue; }
        if (!$user) {
            $pdo->prepare("INSERT INTO user (first_name, last_name, email, password, role, gender, birth_date, contact_number, account_status) VALUES (?,?,?,?, 'user', ?,?,?, 'active')")
                ->execute([$fn, $ln, $email, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), $gender, $birthSql, $phone !== '' ? $phone : null]);
            $uid = (int)$pdo->lastInsertId();
            $newUsers++;
        } else {
            $uid = (int)$user['user_id'];
        }
        $dup = $pdo->prepare('SELECT 1 FROM registration WHERE user_id = ? AND marathon_id = ?');
        $dup->execute([$uid, $evId]);
        if ($dup->fetchColumn()) { $pdo->rollBack(); if ($user === false) $newUsers--; $fail($email . ' is already registered for ' . $ev['marathon_name'] . '.'); continue; }

        if ($payStatus === 'paid' && !$canPay) { $payStatus = 'pending'; $payDowngraded++; }
        if ($payStatus === 'paid' && $ref !== '') {
            $r = $pdo->prepare('SELECT 1 FROM payment WHERE reference_no = ? AND status = "paid" LIMIT 1');
            $r->execute([$ref]);
            if ($r->fetchColumn()) { $pdo->rollBack(); if ($user === false) $newUsers--; $fail('payment reference "' . $ref . '" is already used.'); continue; }
        }

        $bib = $pdo->prepare('SELECT COALESCE(MAX(bib_number), ' . ((int)$ev['bib_start'] - 1) . ') + 1 FROM registration WHERE marathon_id = ? FOR UPDATE');
        $bib->execute([$evId]);
        $bibNo = (int)$bib->fetchColumn();
        $bibCap = bib_end_for($pdo, $evId);
        if ($bibCap !== null && $bibNo > $bibCap) { $pdo->rollBack(); if ($user === false) $newUsers--; $fail('no bib numbers left (the last number ' . $bibCap . ' is used).'); continue; }
        $fee = (float)$cat['reg_fee'];
        $paid = $payStatus === 'paid';
        $pdo->prepare("INSERT INTO registration (order_ref, user_id, marathon_id, category_id, bib_number, team_name, kit_method, delivery_fee, emergency_name, emergency_phone, amount_due, status, waiver_at, paid_at, payment_method, payment_ref)
                       VALUES (?,?,?,?,?,?, 'onsite', 0, ?,?,?, ?, NOW(), " . ($paid ? 'NOW()' : 'NULL') . ", ?, ?)")
            ->execute(['RUN-' . $evId . '-' . $bibNo, $uid, $evId, $cat['category_id'], $bibNo, $team !== '' ? $team : null, $emN, $emP, $fee, $paid ? 'confirmed' : 'pending', $paid ? $method : null, $paid && $ref !== '' ? $ref : null]);
        $regId = (int)$pdo->lastInsertId();
        if ($paid) {
            $pdo->prepare('INSERT INTO payment (registration_id, marathon_id, amount, method, reference_no, status, paid_at, recorded_by, notes) VALUES (?,?,?,?,?,"paid",NOW(),?,?)')
                ->execute([$regId, $evId, $fee, $method, $ref !== '' ? $ref : null, $me['user_id'], 'Imported from CSV']);
        }
        $pdo->commit();
        $done++;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $fail('could not be saved.');
    }
}
fclose($fh);

if ($done) audit('import.registrations', 'event', $pickedEv ? (int)$pickedEv['marathon_id'] : null, $pickedEv ? (int)$pickedEv['marathon_id'] : null, "Imported $done registration(s) from CSV");
$msg = $done . ' registration' . ($done === 1 ? '' : 's') . ' imported.';
if ($newUsers) $msg .= ' ' . $newUsers . ' new runner account' . ($newUsers === 1 ? '' : 's') . ' created (they can set a password with "Forgot password").';
if ($payDowngraded) $msg .= ' ' . $payDowngraded . ' marked paid but saved as pending because you cannot record payments.';
flash($msg, $done ? 'success' : 'error');
if ($errors) flash('Skipped: ' . implode(' ', $errors), 'error');
redirect($back);