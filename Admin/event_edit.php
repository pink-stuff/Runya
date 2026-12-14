<?php
/**
 * Admin: edit any event in full, including events organizers submitted for review.
 * Covers the same fields as the organizer's own form (details, location and dates, registration settings, kit,
 * categories with prizes, schedule, page content, poster / schedule photo / official posters).
 * Saving does not change the event's status: use the review buttons on event_view.php for that.
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../Runner/includes/geo.php';
require_admin();
$pdo = getDbConnection();
$id  = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$isNew = !$id;                                   // no id = the admin is creating a new event
$self = $isNew ? 'event_edit.php?new=1' : 'event_edit.php?id=' . $id;

if ($isNew) {
    $ev = ['marathon_id' => 0, 'barangay_id' => 0, 'status' => 'draft', 'organizer_id' => null, 'poster_image' => null, 'schedule_image' => null,
           'event_datetime' => null, 'bib_start' => 1001, 'marathon_name' => ''];
} else {
    $q = $pdo->prepare('SELECT * FROM marathon WHERE marathon_id = ?');
    $q->execute([$id]);
    $ev = $q->fetch();
    if (!$ev) { flash('That event was not found.'); header('Location: events.php'); exit; }
}
$publish = $isNew && ($_POST['action'] ?? '') === 'publish';

/* ---------- lookups ---------- */
$allInc = $pdo->query('SELECT inclusion_id, inclusion_name FROM inclusion ORDER BY inclusion_name')->fetchAll();
$typeSuggest = ['Fun Run', 'Trail Run', 'Color Dash', 'Charity Run', 'Half Marathon', 'Marathon', 'Anniversary Run'];
$hasSchedImg = (bool)$pdo->query("SHOW COLUMNS FROM marathon LIKE 'schedule_image'")->fetch();
$hasRouteMap = (bool)$pdo->query("SHOW COLUMNS FROM marathon LIKE 'route_image'")->fetch();   // needs Admin/db/migration_course_map.sql
$iconChoices = ['' => 'Automatic', 'star' => 'Star', 'directions_run' => 'Runner', 'emoji_events' => 'Trophy', 'timer' => 'Timer', 'celebration' => 'Celebration', 'icecream' => 'Treats',
    'redeem' => 'Gift', 'workspace_premium' => 'Medal', 'sell' => 'Tag / bib', 'checkroom' => 'Shirt / singlet', 'water_drop' => 'Water / hydration', 'local_hospital' => 'Medical',
    'favorite' => 'Heart', 'groups' => 'Group', 'restaurant' => 'Food', 'photo_camera' => 'Photos'];
$secTypes = ['highlight' => true, 'entitlement' => true, 'award' => false, 'aid' => true, 'policy' => false];   // type => has icon
$secTitles = ['highlight' => 'Highlights ("Why you can\'t miss this stride")', 'entitlement' => 'Race kit entitlements', 'award' => 'Special awards', 'aid' => 'Aid stations', 'policy' => 'Safety and race rules'];
$blankCat = ['category_id' => 0, 'label' => '', 'distance_km' => '', 'reg_fee' => '', 'slots' => '', 'singlet_mode' => 'none', 'singlet_fee' => '', 'shirt_mode' => 'none', 'shirt_fee' => '', 'regs' => 0,
    'tier_label' => '', 'title' => '', 'summary' => '', 'gun_start' => '', 'wave_no' => '', 'is_popular' => 0, 'resident_fee' => '', 'regular_fee' => '', 'slots_offline' => 0,
    'prizes' => ['overall' => ['', '', ''], 'female' => ['', '', ''], 'male' => ['', '', '']]];
$money = fn($x) => ($x === null || $x === '' || (float)$x == 0) ? '' : rtrim(rtrim(number_format((float)$x, 2, '.', ''), '0'), '.');
$ps  = fn(string $k, int $max = 255) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);
$gs  = fn($x) => is_scalar($x) ? trim((string)$x) : '';

/* ---------- current values ---------- */
$v = ['marathon_name' => '', 'event_type' => '', 'tagline' => '', 'description' => '', 'organizer' => '', 'contact_email' => '', 'contact_phone' => '',
      'venue_name' => '', 'start_location' => '', 'event_datetime' => '', 'date_tba' => 0, 'time_tba' => 0, 'reg_opens' => '', 'reg_deadline' => '',
      'bib_start' => 1001, 'shirt_sizes' => 'XS,S,M,L,XL,XXL', 'requirements' => '', 'payment_instructions' => '', 'kit_claim_note' => '',
      'singlet_label' => 'Event singlet', 'shirt_label' => 'Finisher shirt', 'facebook_url' => '', 'register_note' => '', 'assembly_note' => '', 'bag_drop_note' => '',
      'route_title' => '', 'route_km' => '', 'resident_label' => '', 'route_description' => ''];
foreach ($v as $k => $_) if (array_key_exists($k, $ev) && $ev[$k] !== null) $v[$k] = $ev[$k];
if ($isNew) { $v['event_type'] = 'Fun Run'; }
$g = $isNew ? ['province_id' => 0, 'municipality_id' => 0, 'barangay_id' => 0] : geo_ids_for_barangay($pdo, (int)$ev['barangay_id']);
$evProvIds    = geo_event_province_ids($pdo);                 // events are held in Southern Leyte only, same as the organizer form
$keepProvince = $isNew ? 0 : (int)$g['province_id'];          // an older event elsewhere keeps its province
if ($isNew && $evProvIds) $g['province_id'] = $evProvIds[0];  // Southern Leyte is pre-selected
$v['province_id'] = $g['province_id']; $v['municipality_id'] = $g['municipality_id']; $v['barangay_id'] = $g['barangay_id'];
foreach (['event_datetime', 'reg_opens', 'reg_deadline'] as $k) $v[$k] = !empty($ev[$k]) ? date('Y-m-d\TH:i', strtotime($ev[$k])) : '';
if ($v['route_km'] !== '') $v['route_km'] = rtrim(rtrim(number_format((float)$v['route_km'], 2, '.', ''), '0'), '.');

$cs = $pdo->prepare('SELECT c.*, (SELECT COUNT(*) FROM registration r WHERE r.category_id = c.category_id) AS regs FROM category c WHERE c.marathon_id = ? ORDER BY c.distance_km, c.category_id');
$cs->execute([$id]);
$cats = $cs->fetchAll() ?: [$blankCat];
foreach ($cats as &$c) {
    $c = $c + $blankCat;
    foreach (['tier_label', 'title', 'summary', 'wave_no', 'slots'] as $k) if ($c[$k] === null) $c[$k] = '';
    $c['gun_start'] = $c['gun_start'] ? substr($c['gun_start'], 0, 5) : '';
    $c['distance_km'] = $c['distance_km'] === '' ? '' : (string)(int)round((float)$c['distance_km']);
    foreach (['singlet_fee', 'shirt_fee', 'resident_fee', 'regular_fee'] as $k) $c[$k] = ((float)$c[$k] == 0 ? '' : (string)(int)round((float)$c[$k]));
    $c['reg_fee'] = $c['reg_fee'] !== '' ? (string)(int)round((float)$c['reg_fee']) : '0';
    if ($c['reg_fee'] === '') $c['reg_fee'] = '0';
    $c['prizes'] = $blankCat['prizes'];
}
unset($c);
$catIdx = [];
foreach ($cats as $ix => $c) $catIdx[(int)$c['category_id']] = $ix;
$pzq = $pdo->prepare('SELECT p.category_id, p.division, p.cash_amount, r.rank_place FROM prize p JOIN `rank` r ON r.rank_id = p.rank_id JOIN category c ON c.category_id = p.category_id WHERE c.marathon_id = ? AND p.cash_amount IS NOT NULL');
$pzq->execute([$id]);
foreach ($pzq as $pz) if (isset($catIdx[(int)$pz['category_id']]) && $pz['rank_place'] >= 1 && $pz['rank_place'] <= 3 && isset($blankCat['prizes'][$pz['division']]))
    $cats[$catIdx[(int)$pz['category_id']]]['prizes'][$pz['division']][$pz['rank_place'] - 1] = ((float)$pz['cash_amount'] == 0 ? '' : (string)(int)round((float)$pz['cash_amount']));

$secs = array_fill_keys(array_keys($secTypes), []);
$sq = $pdo->prepare('SELECT section_type, title, body, icon FROM marathon_section WHERE marathon_id = ? ORDER BY section_type, sort_order, section_id');
$sq->execute([$id]);
foreach ($sq as $r) if (isset($secs[$r['section_type']])) $secs[$r['section_type']][] = ['title' => $r['title'], 'body' => $r['body'], 'icon' => (string)$r['icon']];
$sched = [];
$sc = $pdo->prepare('SELECT start_time, title, body, tag, is_highlight FROM marathon_schedule WHERE marathon_id = ? ORDER BY start_time, schedule_id');
$sc->execute([$id]);
foreach ($sc as $r) $sched[] = ['time' => substr($r['start_time'], 0, 5), 'title' => $r['title'], 'body' => (string)$r['body'], 'tag' => (string)$r['tag'], 'hl' => (int)$r['is_highlight']];
$mediaSlots = array_fill(0, 4, ['id' => 0, 'path' => '', 'caption' => '']);
$mq = $pdo->prepare('SELECT media_id, image_path, caption FROM marathon_media WHERE marathon_id = ? ORDER BY sort_order, media_id LIMIT 4');
$mq->execute([$id]);
foreach ($mq->fetchAll() as $mi => $r) $mediaSlots[$mi] = ['id' => (int)$r['media_id'], 'path' => $r['image_path'], 'caption' => (string)$r['caption']];
$ci = $pdo->prepare('SELECT DISTINCT ci.inclusion_id FROM category_inclusion ci JOIN category c ON c.category_id = ci.category_id WHERE c.marathon_id = ?');
$ci->execute([$id]);
$incSel = array_map('intval', $ci->fetchAll(PDO::FETCH_COLUMN));
$incOther = '';

/* ---------- save ---------- */
$errors = []; $catErr = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_guard($self);

    foreach (['marathon_name' => 150, 'event_type' => 40, 'tagline' => 120, 'organizer' => 100, 'contact_email' => 100, 'contact_phone' => 30, 'venue_name' => 150, 'start_location' => 150,
              'kit_claim_note' => 255, 'singlet_label' => 60, 'shirt_label' => 60, 'facebook_url' => 255, 'register_note' => 500, 'assembly_note' => 120, 'bag_drop_note' => 255,
              'route_title' => 120, 'route_km' => 10, 'resident_label' => 60] as $k => $max) $v[$k] = $ps($k, $max);
    $v['description'] = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 4000);
    $v['route_description'] = mb_substr(trim((string)($_POST['route_description'] ?? '')), 0, 1000);
    $v['requirements'] = mb_substr(trim((string)($_POST['requirements'] ?? '')), 0, 2000);
    $v['payment_instructions'] = mb_substr(trim((string)($_POST['payment_instructions'] ?? '')), 0, 2000);
    $v['province_id'] = (int)($_POST['province_id'] ?? 0); $v['municipality_id'] = (int)($_POST['municipality_id'] ?? 0); $v['barangay_id'] = (int)($_POST['barangay_id'] ?? 0);
    $v['date_tba'] = !empty($_POST['date_tba']) ? 1 : 0; $v['time_tba'] = !empty($_POST['time_tba']) ? 1 : 0;
    foreach (['event_datetime', 'reg_opens', 'reg_deadline'] as $k) $v[$k] = trim((string)($_POST[$k] ?? ''));
    $v['bib_start'] = (int)($_POST['bib_start'] ?? 1001);
    $sz = array_values(array_intersect(['XS', 'S', 'M', 'L', 'XL', 'XXL'], (array)($_POST['shirt_sizes'] ?? [])));
    $v['shirt_sizes'] = implode(',', $sz);
    $incSel = array_map('intval', (array)($_POST['inc'] ?? []));
    $incOther = mb_substr((string)($_POST['inc_other'] ?? ''), 0, 1000);
    $extraInc = array_filter(array_map(fn($s) => mb_substr(trim($s), 0, 80), preg_split('/[\r\n,]+/', $incOther)));

    // categories (prizes are read by position BEFORE blank rows are skipped, so the flat arrays stay aligned)
    $cats = [];
    $rows = count((array)($_POST['cat_label'] ?? []));
    for ($i = 0; $i < $rows; $i++) {
        $lbl = mb_substr(trim((string)$_POST['cat_label'][$i]), 0, 50);
        $km  = $gs($_POST['cat_km'][$i] ?? ''); $fee = $gs($_POST['cat_fee'][$i] ?? '');
        $mode = fn($x) => in_array($x, ['none', 'included', 'optional'], true) ? $x : 'none';
        $pzv = ['overall' => [], 'female' => [], 'male' => []];
        foreach ($pzv as $dv => $_) for ($pl = 0; $pl < 3; $pl++) $pzv[$dv][$pl] = $gs($_POST['pz_' . $dv][$i * 3 + $pl] ?? '');
        if ($lbl === '' && $km === '' && $fee === '') continue;
        $cats[] = [
            'category_id' => (int)($_POST['cat_id'][$i] ?? 0), 'label' => $lbl, 'distance_km' => $km, 'reg_fee' => $fee, 'slots' => $gs($_POST['cat_slots'][$i] ?? ''),
            'singlet_mode' => $mode($_POST['cat_singlet'][$i] ?? 'none'), 'singlet_fee' => $gs($_POST['cat_singlet_fee'][$i] ?? ''),
            'shirt_mode' => $mode($_POST['cat_shirt'][$i] ?? 'none'), 'shirt_fee' => $gs($_POST['cat_shirt_fee'][$i] ?? ''), 'regs' => 0,
            'tier_label' => mb_substr($gs($_POST['cat_tier'][$i] ?? ''), 0, 40), 'title' => mb_substr($gs($_POST['cat_title'][$i] ?? ''), 0, 100), 'summary' => mb_substr($gs($_POST['cat_summary'][$i] ?? ''), 0, 255),
            'gun_start' => $gs($_POST['cat_gun'][$i] ?? ''), 'wave_no' => $gs($_POST['cat_wave'][$i] ?? ''), 'is_popular' => ($_POST['cat_popular'][$i] ?? '0') === '1' ? 1 : 0,
            'resident_fee' => $gs($_POST['cat_resident_fee'][$i] ?? ''), 'regular_fee' => $gs($_POST['cat_regular_fee'][$i] ?? ''), 'slots_offline' => $gs($_POST['cat_offline'][$i] ?? ''),
            'prizes' => $pzv,
        ];
    }
    $cnt = $pdo->prepare('SELECT category_id, COUNT(*) FROM registration WHERE marathon_id = ? GROUP BY category_id'); $cnt->execute([$id]);
    $counts = $cnt->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($cats as &$c) $c['regs'] = (int)($counts[$c['category_id']] ?? 0);
    unset($c);
    if (!$cats) $cats = [$blankCat];

    // page content blocks
    $sp = is_array($_POST['sec'] ?? null) ? $_POST['sec'] : [];
    foreach ($secTypes as $t => $hasIcon) {
        $secs[$t] = [];
        $st = is_array($sp[$t] ?? null) ? $sp[$t] : [];
        $T = is_array($st['title'] ?? null) ? array_values($st['title']) : [];
        foreach ($T as $j => $tt) {
            $tt = mb_substr($gs($tt), 0, 120);
            $bb = mb_substr($gs(is_array($st['body'] ?? null) ? ($st['body'][$j] ?? '') : ''), 0, 500);
            $ic = $hasIcon ? preg_replace('/[^a-z0-9_]/', '', strtolower($gs(is_array($st['icon'] ?? null) ? ($st['icon'][$j] ?? '') : ''))) : '';
            if ($tt === '' && $bb === '') continue;
            $secs[$t][] = ['title' => $tt, 'body' => $bb, 'icon' => mb_substr($ic, 0, 40)];
            if (count($secs[$t]) >= 20) break;
        }
    }
    // schedule of activities
    $sched = [];
    foreach ((array)($_POST['sch_time'] ?? []) as $j => $tm) {
        $row = ['time' => $gs($tm), 'title' => mb_substr($gs($_POST['sch_title'][$j] ?? ''), 0, 120), 'body' => mb_substr($gs($_POST['sch_body'][$j] ?? ''), 0, 255),
                'tag' => mb_substr($gs($_POST['sch_tag'][$j] ?? ''), 0, 30), 'hl' => ($_POST['sch_hl'][$j] ?? '0') === '1' ? 1 : 0];
        if ($row['time'] === '' && $row['title'] === '' && $row['body'] === '') continue;
        $sched[] = $row;
        if (count($sched) >= 40) break;
    }
    $removeSched = !empty($_POST['remove_schedule_image']);
    $removeRoute = !empty($_POST['remove_route_image']);
    $mediaRemove = array_map('intval', (array)($_POST['media_remove'] ?? []));
    $mediaId  = (array)($_POST['media_id'] ?? []);
    $mediaCap = (array)($_POST['media_caption'] ?? []);
    for ($mi = 0; $mi < 4; $mi++) $mediaSlots[$mi]['caption'] = mb_substr($gs($mediaCap[$mi] ?? ''), 0, 150);

    // validation
    if ($v['marathon_name'] === '') $errors['marathon_name'] = 'Give the event a name.';
    $place = null;
    if (!$v['province_id']) $errors['province_id'] = 'Choose the province.';
    elseif (!$v['municipality_id']) $errors['municipality_id'] = 'Choose the city or municipality.';
    elseif (!$v['barangay_id']) $errors['barangay_id'] = 'Choose the barangay.';
    elseif (!($place = geo_resolve($pdo, $v['province_id'], $v['municipality_id'], $v['barangay_id']))) $errors['barangay_id'] = 'That barangay is not in the city or municipality you chose. Please pick again.';
    elseif ($evProvIds && !in_array($place['province_id'], $evProvIds, true) && !(!$isNew && $place['province_id'] === $keepProvince)) {
        $place = null; $errors['province_id'] = 'Runya events can only be held in ' . GEO_EVENT_PROVINCE . '.';
    }
    if ($v['venue_name'] === '') $errors['venue_name'] = 'Enter the venue.';
    if ($v['contact_email'] !== '' && !filter_var($v['contact_email'], FILTER_VALIDATE_EMAIL)) $errors['contact_email'] = 'Enter a valid email address.';
    $dt = $v['event_datetime'] !== '' ? strtotime($v['event_datetime']) : false;
    if (!$v['date_tba'] && !$dt) $errors['event_datetime'] = 'Set the event date and time, or mark the date as not announced.';
    // a NEW event can be as early as tomorrow (not today or earlier)
    if ($isNew && $dt && !$v['date_tba'] && $dt < strtotime('tomorrow'))
        $errors['event_datetime'] = 'The event must be tomorrow or later. Pick a date on or after ' . date('M j, Y', strtotime('tomorrow')) . '.';
    $rdl = $v['reg_deadline'] !== '' ? strtotime($v['reg_deadline']) : false;
    $rop = $v['reg_opens'] !== '' ? strtotime($v['reg_opens']) : false;
    $rop = $rop ? (int)(floor($rop / 60) * 60) : false;
    $rdl = $rdl ? (int)(floor($rdl / 60) * 60) : false;
    $evt = ($dt && !$v['date_tba']) ? (int)(floor($dt / 60) * 60) : false;
    if ($rdl && $evt && $rdl >= $evt) $errors['reg_deadline'] = 'The deadline must be before the event start date and time.';
    if ($rop && $evt && $rop >= $evt) $errors['reg_opens'] = 'Registration must open before the event start date and time.';
    if ($rop && $rdl && $rop >= $rdl) $errors['reg_opens'] = $errors['reg_opens'] ?? 'Registration must open before the deadline.';
    if ($v['bib_start'] < 1 || $v['bib_start'] > 9999999) $errors['bib_start'] = 'Use a number between 1 and 9,999,999.';
    if (!$isNew && $v['bib_start'] != $ev['bib_start']) {
        $has = $pdo->prepare('SELECT COUNT(*) FROM registration WHERE marathon_id = ?'); $has->execute([$id]);
        if ((int)$has->fetchColumn() > 0) { $errors['bib_start'] = 'The first bib number is locked once runners have registered.'; $v['bib_start'] = $ev['bib_start']; }
    }
    if (!$sz) $errors['shirt_sizes'] = 'Pick at least one shirt size.';
    $labels = [];
    foreach ($cats as $i => $c) {
        if ($c['label'] === '' && $c['distance_km'] === '' && $c['reg_fee'] === '') continue;   // the blank placeholder card
        if ($c['label'] === '') $catErr[$i][] = 'Name the category (for example 5KM).';
        elseif (isset($labels[strtolower($c['label'])])) $catErr[$i][] = 'Two categories share the same name.';
        $labels[strtolower($c['label'])] = 1;
        if (!preg_match('/^\d{1,3}$/', (string)$c['distance_km']) || (int)$c['distance_km'] < 1 || (int)$c['distance_km'] > 500) $catErr[$i][] = 'Enter the distance as a whole number of km (1 to 500).';
        if (!preg_match('/^\d{1,5}$/', (string)$c['reg_fee'])) $catErr[$i][] = 'Enter the registration fee as a whole number (0 for free).';
        if ($c['slots'] !== '' && (!ctype_digit($c['slots']) || (int)$c['slots'] < 1 || (int)$c['slots'] > 60000)) $catErr[$i][] = 'Slots must be a whole number, or empty for unlimited.';
        if ($c['slots'] !== '' && ctype_digit($c['slots']) && $c['regs'] > (int)$c['slots']) $catErr[$i][] = 'This category already has ' . $c['regs'] . ' registrations.';
        foreach (['singlet', 'shirt'] as $k)
            if ($c[$k . '_mode'] === 'optional' && (!preg_match('/^\d{1,5}$/', (string)$c[$k . '_fee']) || (int)$c[$k . '_fee'] < 1)) $catErr[$i][] = 'Enter the add-on price for the optional ' . $k . ' as a whole number.';
        if ($c['gun_start'] !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $c['gun_start'])) $catErr[$i][] = 'Gun start must be a valid time.';
        if ($c['wave_no'] !== '' && (!ctype_digit($c['wave_no']) || (int)$c['wave_no'] < 1 || (int)$c['wave_no'] > 50)) $catErr[$i][] = 'Wave must be a number from 1 to 50.';
        foreach (['resident_fee' => 'resident fee', 'regular_fee' => 'regular price'] as $k => $nm)
            if ($c[$k] !== '' && !preg_match('/^\d{1,5}$/', (string)$c[$k])) $catErr[$i][] = 'Enter the ' . $nm . ' as a whole number or leave it empty.';
        if ($c['resident_fee'] !== '' && $v['resident_label'] === '') $catErr[$i][] = 'Fill in the resident rate label under Registration settings to use a resident fee.';
        if ($c['slots_offline'] !== '' && !ctype_digit($c['slots_offline'])) $catErr[$i][] = 'Registered offline must be a whole number.';
        foreach ($c['prizes'] as $list) foreach ($list as $amt)
            if ($amt !== '' && !preg_match('/^\d{1,6}$/', (string)$amt)) { $catErr[$i][] = 'Prize amounts must be whole numbers.'; break 2; }
    }
    if ($v['facebook_url'] !== '' && !preg_match('#^https?://#i', $v['facebook_url'])) $errors['facebook_url'] = 'Start the link with https://';
    if ($v['route_km'] !== '' && (!is_numeric($v['route_km']) || (float)$v['route_km'] <= 0 || (float)$v['route_km'] > 500)) $errors['route_km'] = 'Enter the course length in km.';
    foreach ($sched as $row) if ($row['title'] === '' || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $row['time'])) { $errors['sched'] = 'Every schedule row needs a time and an activity title.'; break; }
    foreach ($secs as $rowsT) foreach ($rowsT as $r) if ($r['title'] === '') { $errors['secs'] = 'Every highlight, entitlement, award, aid station and rule needs a title.'; break 2; }
    if ($catErr) $errors['cats'] = true;
    $keep = array_filter(array_column($cats, 'category_id'));
    $ex = $pdo->prepare('SELECT c.category_id, c.label, (SELECT COUNT(*) FROM registration r WHERE r.category_id = c.category_id) n FROM category c WHERE c.marathon_id = ?'); $ex->execute([$id]);
    foreach ($ex as $row) if (!in_array((int)$row['category_id'], $keep, true) && $row['n'] > 0) $errors['cats_global'] = 'The ' . $row['label'] . ' category has registrations and cannot be removed.';

    if ($publish) {   // publishing straight away needs the same things an organizer must supply before submitting
        if (empty($_FILES['poster']['name'])) $errors['poster'] = 'Upload a poster before publishing.';
        if (mb_strlen($v['description']) < 30) $errors['description'] = 'Add a description (at least 30 characters) before publishing.';
        if ($v['contact_email'] === '' && $v['contact_phone'] === '') $errors['contact_email'] = 'Add a contact email or phone so runners can reach the organizer.';
    }

    // images are saved only when everything else is valid
    $newPoster = $newSched = $newRoute = null; $mediaNew = [null, null, null, null]; $saved = [];
    if (!$errors) {
        if (!empty($_FILES['poster']['name'])) {
            [$newPoster, $perr] = admin_save_image($_FILES['poster'], 'posters', 3_000_000, 200);
            if ($perr) $errors['poster'] = $perr; elseif ($newPoster) $saved[] = $newPoster;
        }
        if ($hasSchedImg && !empty($_FILES['schedule_image']['name'])) {
            [$newSched, $serr] = admin_save_image($_FILES['schedule_image'], 'schedule', 3_000_000, 200);
            if ($serr) $errors['schedule_image'] = $serr; elseif ($newSched) $saved[] = $newSched;
        }
        if ($hasRouteMap && !empty($_FILES['route_image']['name'])) {
            [$newRoute, $rerr] = admin_save_image($_FILES['route_image'], 'routes', 3_000_000, 200);
            if ($rerr) $errors['route_image'] = $rerr; elseif ($newRoute) $saved[] = $newRoute;
        }
        for ($mi = 0; $mi < 4; $mi++) {
            if (empty($_FILES['media_file']['name'][$mi])) continue;
            $one = ['name' => $_FILES['media_file']['name'][$mi], 'type' => $_FILES['media_file']['type'][$mi], 'tmp_name' => $_FILES['media_file']['tmp_name'][$mi],
                    'error' => $_FILES['media_file']['error'][$mi], 'size' => $_FILES['media_file']['size'][$mi]];
            [$mp, $merr] = admin_save_image($one, 'posters', 3_000_000, 200);
            if ($merr) $errors['media'] = 'Poster ' . ($mi + 1) . ': ' . $merr; elseif ($mp) { $mediaNew[$mi] = $mp; $saved[] = $mp; }
        }
        if ($errors) { foreach ($saved as $f) admin_delete_upload($f); $newPoster = $newSched = $newRoute = null; $mediaNew = [null, null, null, null]; }
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();
            $when = $v['date_tba'] && !$dt ? ($ev['event_datetime'] ?? date('Y-m-d 00:00:00', strtotime('+3 months'))) : date('Y-m-d H:i:s', $dt);
            if ($v['time_tba'] && $dt) $when = date('Y-m-d 00:00:00', $dt);
            $cols = [
                'marathon_name' => $v['marathon_name'], 'event_type' => $v['event_type'] ?: null, 'tagline' => $v['tagline'] ?: null, 'description' => $v['description'] ?: null,
                'organizer' => $v['organizer'] ?: null, 'contact_email' => $v['contact_email'] ?: null, 'contact_phone' => $v['contact_phone'] ?: null,
                'barangay_id' => $place['barangay_id'], 'venue_name' => $v['venue_name'], 'venue_area' => $place['municipality'] . ', ' . $place['province'], 'start_location' => $v['start_location'] ?: null,
                'event_datetime' => $when, 'date_tba' => $v['date_tba'], 'time_tba' => $v['time_tba'],
                'reg_opens' => $rop ? date('Y-m-d H:i:s', $rop) : null, 'reg_deadline' => $rdl ? date('Y-m-d H:i:s', $rdl) : null,
                'bib_start' => $v['bib_start'], 'shirt_sizes' => $v['shirt_sizes'], 'requirements' => $v['requirements'] ?: null,
                'payment_instructions' => $v['payment_instructions'] ?: null, 'kit_claim_note' => $v['kit_claim_note'] ?: null,
                'singlet_label' => $v['singlet_label'] ?: 'Event singlet', 'shirt_label' => $v['shirt_label'] ?: 'Finisher shirt',
                'facebook_url' => $v['facebook_url'] ?: null, 'register_note' => $v['register_note'] ?: null, 'assembly_note' => $v['assembly_note'] ?: null,
                'bag_drop_note' => $v['bag_drop_note'] ?: null, 'route_title' => $v['route_title'] ?: null, 'route_km' => $v['route_km'] !== '' ? (float)$v['route_km'] : null,
                'resident_label' => $v['resident_label'] ?: null,
            ];
            if ($newPoster) $cols['poster_image'] = $newPoster;
            if ($hasSchedImg && $newSched) $cols['schedule_image'] = $newSched;
            elseif ($hasSchedImg && $removeSched) $cols['schedule_image'] = null;
            if ($hasRouteMap) {
                $cols['route_description'] = $v['route_description'] !== '' ? $v['route_description'] : null;
                if ($newRoute) $cols['route_image'] = $newRoute;
                elseif ($removeRoute) $cols['route_image'] = null;
            }
            if ($isNew) {
                $cols['status'] = $publish ? 'published' : 'draft';
                $names = implode(',', array_map(fn($k) => "`$k`", array_keys($cols)));
                $pdo->prepare("INSERT INTO marathon ($names) VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($cols));
                $id = (int)$pdo->lastInsertId();
            } else {
                $set = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($cols)));
                $pdo->prepare("UPDATE marathon SET $set WHERE marathon_id = ?")->execute([...array_values($cols), $id]);
            }

            // categories: update / insert / delete the ones removed
            $keepIds = []; $savedCat = []; $realCats = [];
            foreach ($cats as $c) {
                if ($c['label'] === '' && $c['distance_km'] === '' && $c['reg_fee'] === '') continue;
                $realCats[] = $c;
                $vals = [$c['label'], (float)$c['distance_km'], (float)$c['reg_fee'], $c['slots'] === '' ? null : (int)$c['slots'],
                         $c['singlet_mode'], $c['singlet_mode'] === 'optional' ? (float)$c['singlet_fee'] : 0, $c['shirt_mode'], $c['shirt_mode'] === 'optional' ? (float)$c['shirt_fee'] : 0,
                         $c['title'] !== '' ? $c['title'] : $c['label'], $c['tier_label'] !== '' ? $c['tier_label'] : null, $c['summary'] !== '' ? $c['summary'] : null,
                         $c['gun_start'] !== '' ? $c['gun_start'] . ':00' : null, $c['wave_no'] !== '' ? (int)$c['wave_no'] : null, (int)$c['is_popular'],
                         $c['resident_fee'] !== '' ? (float)$c['resident_fee'] : null, $c['regular_fee'] !== '' ? (float)$c['regular_fee'] : null, (int)($c['slots_offline'] === '' ? 0 : $c['slots_offline'])];
                $own = 0;
                if ($c['category_id']) { $oq = $pdo->prepare('SELECT COUNT(*) FROM category WHERE category_id = ? AND marathon_id = ?'); $oq->execute([$c['category_id'], $id]); $own = (int)$oq->fetchColumn(); }
                if ($own) {
                    $pdo->prepare('UPDATE category SET label=?, distance_km=?, reg_fee=?, slots=?, singlet_mode=?, singlet_fee=?, shirt_mode=?, shirt_fee=?, title=?, tier_label=?, summary=?, gun_start=?, wave_no=?, is_popular=?, resident_fee=?, regular_fee=?, slots_offline=? WHERE category_id = ?')
                        ->execute([...$vals, $c['category_id']]);
                    $keepIds[] = $savedCat[] = (int)$c['category_id'];
                } else {
                    $pdo->prepare('INSERT INTO category (label, distance_km, reg_fee, slots, singlet_mode, singlet_fee, shirt_mode, shirt_fee, title, tier_label, summary, gun_start, wave_no, is_popular, resident_fee, regular_fee, slots_offline, marathon_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                        ->execute([...$vals, $id]);
                    $keepIds[] = $savedCat[] = (int)$pdo->lastInsertId();
                }
            }
            $in = $keepIds ? implode(',', array_map('intval', $keepIds)) : '0';
            $pdo->exec("DELETE FROM category WHERE marathon_id = $id AND category_id NOT IN ($in)");

            // kit inclusions (same list for every category)
            foreach ($extraInc as $name) {
                $pdo->prepare('INSERT IGNORE INTO inclusion (inclusion_name) VALUES (?)')->execute([$name]);
                $gq = $pdo->prepare('SELECT inclusion_id FROM inclusion WHERE inclusion_name = ?'); $gq->execute([$name]); $incSel[] = (int)$gq->fetchColumn();
            }
            $incSel = array_values(array_unique(array_filter($incSel)));
            $pdo->exec("DELETE ci FROM category_inclusion ci JOIN category c ON c.category_id = ci.category_id WHERE c.marathon_id = $id");
            $insInc = $pdo->prepare('INSERT IGNORE INTO category_inclusion (category_id, inclusion_id) VALUES (?,?)');
            foreach ($keepIds as $cid) foreach ($incSel as $iid) $insInc->execute([$cid, $iid]);

            // cash prizes (1st to 3rd, overall / female / male)
            $pdo->exec("INSERT IGNORE INTO `rank` (rank_place, rank_name) VALUES (1,'1st Place'),(2,'2nd Place'),(3,'3rd Place')");
            $rk = $pdo->query('SELECT rank_place, rank_id FROM `rank`')->fetchAll(PDO::FETCH_KEY_PAIR);
            $pdo->exec("DELETE FROM prize WHERE cash_amount IS NOT NULL AND category_id IN ($in)");
            $pi = $pdo->prepare('INSERT IGNORE INTO prize (category_id, rank_id, division, cash_amount) VALUES (?,?,?,?)');
            foreach ($realCats as $ix => $c) foreach ($c['prizes'] as $dv => $list) foreach ($list as $pl => $amt)
                if ($amt !== '' && isset($rk[$pl + 1], $savedCat[$ix])) $pi->execute([$savedCat[$ix], $rk[$pl + 1], $dv, (float)$amt]);

            // page content blocks
            $pdo->prepare('DELETE FROM marathon_section WHERE marathon_id = ?')->execute([$id]);
            $si = $pdo->prepare('INSERT INTO marathon_section (marathon_id, section_type, title, body, icon, sort_order) VALUES (?,?,?,?,?,?)');
            foreach ($secs as $t => $rowsT) foreach ($rowsT as $n => $r) $si->execute([$id, $t, $r['title'], $r['body'], $r['icon'] !== '' ? $r['icon'] : null, $n + 1]);

            // official posters (max 4)
            $mediaTrash = [];
            $oq = $pdo->prepare('SELECT media_id, image_path FROM marathon_media WHERE marathon_id = ?'); $oq->execute([$id]);
            $ownMedia = $oq->fetchAll(PDO::FETCH_KEY_PAIR);
            for ($mi = 0; $mi < 4; $mi++) {
                $mid = (int)($mediaId[$mi] ?? 0);
                $cap = $mediaSlots[$mi]['caption'] !== '' ? $mediaSlots[$mi]['caption'] : null;
                if ($mid && isset($ownMedia[$mid])) {
                    if ($mediaNew[$mi]) {
                        $pdo->prepare('UPDATE marathon_media SET image_path = ?, caption = ?, sort_order = ? WHERE media_id = ?')->execute([$mediaNew[$mi], $cap, $mi, $mid]);
                        $mediaTrash[] = $ownMedia[$mid];
                    } elseif (in_array($mi, $mediaRemove, true)) {
                        $pdo->prepare('DELETE FROM marathon_media WHERE media_id = ?')->execute([$mid]);
                        $mediaTrash[] = $ownMedia[$mid];
                    } else {
                        $pdo->prepare('UPDATE marathon_media SET caption = ?, sort_order = ? WHERE media_id = ?')->execute([$cap, $mi, $mid]);
                    }
                } elseif ($mediaNew[$mi]) {
                    $pdo->prepare('INSERT INTO marathon_media (marathon_id, image_path, caption, sort_order) VALUES (?,?,?,?)')->execute([$id, $mediaNew[$mi], $cap, $mi]);
                }
            }

            // schedule of activities
            $pdo->prepare('DELETE FROM marathon_schedule WHERE marathon_id = ?')->execute([$id]);
            $sci = $pdo->prepare('INSERT INTO marathon_schedule (marathon_id, start_time, title, body, tag, is_highlight) VALUES (?,?,?,?,?,?)');
            foreach ($sched as $r) $sci->execute([$id, $r['time'] . ':00', $r['title'], $r['body'] !== '' ? $r['body'] : null, $r['tag'] !== '' ? $r['tag'] : null, $r['hl']]);

            $pdo->commit();
            // old files go only after the save succeeded
            if ($newPoster) admin_delete_upload($ev['poster_image']);
            if ($hasSchedImg && ($newSched || $removeSched)) admin_delete_upload($ev['schedule_image'] ?? null);
            if ($hasRouteMap && ($newRoute || $removeRoute)) admin_delete_upload($ev['route_image'] ?? null);
            foreach ($mediaTrash as $mt) admin_delete_upload($mt);
            if ($isNew) {
                $st = $publish ? 'published' : 'draft';
                audit('event_create', 'events', "Created $st event: " . $v['marathon_name'], $id);
                flash('Event created as ' . $st . '.');
                header('Location: event_view.php?id=' . $id); exit;
            }
            audit('event_edit', 'events', 'Edited event: ' . $v['marathon_name'], $id);
            notify_organizer($ev['organizer_id'] ? (int)$ev['organizer_id'] : null, $id, 'event', 'The Admin edited your event: ' . $v['marathon_name'], 'Open the event to see the changes.', 'event_view.php?id=' . $id);
            flash('Changes saved.');
            header('Location: event_view.php?id=' . $id); exit;
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            foreach ($saved as $f) admin_delete_upload($f);
            $errors['_'] = 'Something went wrong while saving. Please check the details and try again.';
        }
    }
}

$er = fn($k) => isset($errors[$k]) && is_string($errors[$k]) ? '<span class="err">' . e($errors[$k]) . '</span>' : '';
$hc = fn($k) => isset($errors[$k]) ? ' has-err' : '';
$geoProv = $evProvIds ? geo_provinces($pdo, array_values(array_unique(array_filter(array_merge($evProvIds, [$keepProvince]))))) : geo_provinces($pdo);
$geoMunis = $v['province_id'] ? geo_municipalities($pdo, (int)$v['province_id']) : [];
$geoBrgys = $v['municipality_id'] ? geo_barangays($pdo, (int)$v['municipality_id']) : [];

$iconSel = function (string $name, string $cur) use ($iconChoices) {
    $o = $iconChoices + ($cur !== '' && !isset($iconChoices[$cur]) ? [$cur => $cur] : []);
    $h = '<select name="' . $name . '">';
    foreach ($o as $k => $l) $h .= '<option value="' . e($k) . '"' . ($cur === (string)$k ? ' selected' : '') . '>' . e($l) . '</option>';
    return $h . '</select>';
};
$secRow = function (string $t, array $r, bool $hasIcon) use ($iconSel) {
    echo '<div class="rep-row"><button type="button" class="icon-btn rep-rm" aria-label="Remove" title="Remove">' . ico('delete') . '</button><div class="fg">';
    echo '<div class="field ' . ($hasIcon ? 's8' : 'full') . '"><label>Title</label><input name="sec[' . $t . '][title][]" maxlength="120" value="' . e($r['title']) . '"></div>';
    if ($hasIcon) echo '<div class="field s4"><label>Icon</label>' . $iconSel('sec[' . $t . '][icon][]', (string)$r['icon']) . '</div>';
    echo '<div class="field full"><label>Details</label><textarea name="sec[' . $t . '][body][]" rows="2" maxlength="500" style="min-height:4rem">' . e($r['body']) . '</textarea></div></div></div>';
};
$secBox = function (string $t) use ($secs, $secRow, $secTypes, $secTitles) {
    $hasIcon = $secTypes[$t];
    echo '<div class="rep-box" data-rep="' . $t . '"><div class="rep-head"><b>' . e($secTitles[$t]) . '</b></div><div class="rep-list">';
    foreach ($secs[$t] as $r) $secRow($t, $r, $hasIcon);
    echo '</div><button type="button" class="btn sm ghost rep-add">' . ico('add') . 'Add</button>';
    echo '<template id="tpl-' . $t . '">'; $secRow($t, ['title' => '', 'body' => '', 'icon' => ''], $hasIcon); echo '</template></div>';
};
$schRow = function (array $r) {
    echo '<div class="rep-row"><button type="button" class="icon-btn rep-rm" aria-label="Remove" title="Remove">' . ico('delete') . '</button><div class="fg">';
    echo '<div class="field s3"><label>Time</label><input type="time" name="sch_time[]" value="' . e($r['time']) . '"></div>';
    echo '<div class="field s5"><label>Activity</label><input name="sch_title[]" maxlength="120" value="' . e($r['title']) . '" placeholder="Gun start"></div>';
    echo '<div class="field s2"><label>Tag</label><input name="sch_tag[]" maxlength="30" value="' . e($r['tag']) . '" placeholder="5KM"></div>';
    echo '<div class="field s2"><label>Highlight</label><select name="sch_hl[]"><option value="0">No</option><option value="1"' . ($r['hl'] ? ' selected' : '') . '>Yes</option></select></div>';
    echo '<div class="field full"><label>Details</label><input name="sch_body[]" maxlength="255" value="' . e($r['body']) . '"></div></div></div>';
};
$catCard = function (array $c, int $i) use ($catErr) {
    $sel = fn($name, $cur) => '<select name="' . $name . '[]">' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '"' . ($cur === $k ? ' selected' : '') . '>' . $l . '</option>', ['none', 'included', 'optional'], ['Not offered', 'Included', 'Optional add-on'])) . '</select>';
    ?>
    <div class="cat-card">
      <input type="hidden" name="cat_id[]" value="<?= (int)$c['category_id'] ?>">
      <div class="cat-top"><h3>Category <?php if ($c['regs']): ?><span class="pill"><?= (int)$c['regs'] ?> registered</span><?php endif; ?></h3>
        <button type="button" class="icon-btn cat-rm" aria-label="Remove category" title="<?= $c['regs'] ? 'Has registrations, cannot remove' : 'Remove category' ?>"<?= $c['regs'] ? ' disabled' : '' ?>><?= ico('delete') ?></button></div>
      <div class="fg">
        <div class="field s4"><label>Name</label><input name="cat_label[]" maxlength="50" value="<?= e($c['label']) ?>" placeholder="5KM"></div>
        <div class="field s2"><label>Distance (km)</label><input name="cat_km[]" inputmode="numeric" pattern="[0-9]*" maxlength="3" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?= e($c['distance_km']) ?>"></div>
        <div class="field s3"><label>Fee (₱)</label><input name="cat_fee[]" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?= e($c['reg_fee']) ?>"></div>
        <div class="field s3"><label>Max slots</label><input name="cat_slots[]" inputmode="numeric" value="<?= e($c['slots']) ?>" placeholder="blank = unlimited"></div>
        <div class="field s3"><label>Singlet</label><?= $sel('cat_singlet', $c['singlet_mode']) ?></div>
        <div class="field s3"><label>Singlet add-on (₱)</label><input name="cat_singlet_fee[]" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?= e($c['singlet_fee']) ?>"></div>
        <div class="field s3"><label>Shirt</label><?= $sel('cat_shirt', $c['shirt_mode']) ?></div>
        <div class="field s3"><label>Shirt add-on (₱)</label><input name="cat_shirt_fee[]" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?= e($c['shirt_fee']) ?>"></div>
        <div class="field s4"><label>Card title</label><input name="cat_title[]" maxlength="100" value="<?= e($c['title']) ?>" placeholder="blank = name"></div>
        <div class="field s3"><label>Badge text</label><input name="cat_tier[]" maxlength="40" value="<?= e($c['tier_label']) ?>"></div>
        <div class="field s3"><label>Gun start</label><input type="time" name="cat_gun[]" value="<?= e($c['gun_start']) ?>"></div>
        <div class="field s2"><label>Wave</label><input name="cat_wave[]" inputmode="numeric" value="<?= e($c['wave_no']) ?>"></div>
        <div class="field full"><label>Short description</label><input name="cat_summary[]" maxlength="255" value="<?= e($c['summary']) ?>"></div>
        <div class="field s3"><label>Resident fee (₱)</label><input name="cat_resident_fee[]" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?= e($c['resident_fee']) ?>"></div>
        <div class="field s3"><label>Regular price (₱)</label><input name="cat_regular_fee[]" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?= e($c['regular_fee']) ?>"></div>
        <div class="field s3"><label>Registered offline</label><input name="cat_offline[]" inputmode="numeric" value="<?= e($c['slots_offline']) ?>"></div>
        <div class="field s3"><label>Most popular badge</label><select name="cat_popular[]"><option value="0">No</option><option value="1"<?= $c['is_popular'] ? ' selected' : '' ?>>Yes</option></select></div>
        <div class="field full"><label>Cash prizes <small>(₱, leave blank if none)</small></label>
          <div class="pz-grid"><span></span><b>Overall</b><b>Female</b><b>Male</b>
            <?php foreach (['1st place', '2nd place', '3rd place'] as $pl => $pn): ?><span><?= $pn ?></span>
              <?php foreach (['overall', 'female', 'male'] as $dv): ?><input name="pz_<?= $dv ?>[]" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?= e($c['prizes'][$dv][$pl] ?? '') ?>"><?php endforeach; ?>
            <?php endforeach; ?></div></div>
      </div>
      <?php if (!empty($catErr[$i])): ?><p class="err" style="margin:.6rem 0 0"><?= e(implode(' ', $catErr[$i])) ?></p><?php endif; ?>
    </div>
    <?php
};

$pageTitle = $isNew ? 'Create event' : 'Edit event'; $active = 'events'; $welcome = $isNew ? 'Create, publish and monitor fun runs.' : $ev['marathon_name'];
require __DIR__ . '/includes/layout.php';
?>
<style>
.fg{display:grid;grid-template-columns:repeat(12,minmax(0,1fr));gap:.85rem 1rem}
.fg>.field{grid-column:span 12}.fg>.s2{grid-column:span 2}.fg>.s3{grid-column:span 3}.fg>.s4{grid-column:span 4}.fg>.s5{grid-column:span 5}.fg>.s6{grid-column:span 6}.fg>.s8{grid-column:span 8}
@media(max-width:800px){.fg>.field{grid-column:span 12!important}}
.err{color:var(--pink-deep);font-size:12.5px;font-weight:600}
.has-err input,.has-err select,.has-err textarea{border-color:var(--pink-deep)!important}
.cat-card,.rep-row{position:relative;border:1.5px solid var(--line);border-radius:var(--r-sm);padding:1rem;margin-bottom:.9rem;background:var(--surface)}
.cat-top{display:flex;justify-content:space-between;align-items:center;margin-bottom:.6rem}.cat-top h3{margin:0;font-size:15px}
.rep-row{padding-top:1.6rem}.rep-rm{position:absolute;top:.35rem;right:.35rem}
.rep-head{margin:.2rem 0 .7rem}.rep-box{margin-bottom:1.4rem}
.pz-grid{display:grid;grid-template-columns:90px repeat(3,minmax(0,1fr));gap:.4rem .6rem;align-items:center;font-size:13px}
.checks{display:flex;flex-wrap:wrap;gap:.4rem 1rem}.checks label{display:inline-flex;gap:.4rem;align-items:center;font-weight:600;font-size:14px}.checks input{width:auto}
.img-pick{display:flex;gap:1rem;align-items:flex-start;flex-wrap:wrap}.img-pick img{width:120px;aspect-ratio:3/4;object-fit:cover;border-radius:var(--r-sm);border:1px solid var(--line)}
.slots{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:1rem}.slot{display:grid;gap:.45rem}.slot img{width:100%;aspect-ratio:3/4;object-fit:cover;border-radius:var(--r-sm);border:1px solid var(--line)}
.slot .ph{display:grid;place-items:center;aspect-ratio:3/4;border:1.5px dashed var(--line);border-radius:var(--r-sm);color:var(--muted);font-size:13px}
.sticky-bar{position:sticky;bottom:0;display:flex;justify-content:space-between;gap:.8rem;padding:.9rem 1rem;background:var(--surface);border-top:1px solid var(--line);margin:0 -1px;z-index:5}
</style>

<p style="margin:0 0 1rem"><a href="<?= $isNew ? 'events.php' : 'event_view.php?id=' . $id ?>"><?= ico('arrow_back') ?> <?= $isNew ? 'All events' : 'Back to event details' ?></a>
  <?php if (!$isNew): ?><span class="pill <?= chip_for($ev['status']) ?>" style="margin-left:.6rem"><?= e(label_for($ev['status'])) ?></span><?php endif; ?></p>
<?php if ($isNew): ?><p class="note"><?= ico('info') ?>Fill in the details runners need. Save a draft and come back any time, or publish right away. Leave the organizer blank and it shows as Runya Admin.</p><?php endif; ?>
<?php if (!$isNew && $ev['organizer_id']): ?><p class="note"><?= ico('info') ?>This event belongs to an organizer. They are notified when you save changes. Saving does not change its status.</p><?php endif; ?>
<?php if (!empty($errors['_']) || !empty($errors['cats_global'])): ?><p class="alert" role="alert"><?= ico('error') ?><?= e($errors['_'] ?? $errors['cats_global']) ?></p><?php endif; ?>
<?php if ($errors && empty($errors['_'])): ?><p class="alert" role="alert"><?= ico('error') ?>Some fields need attention. They are marked below. Any photos you chose must be picked again.</p><?php endif; ?>

<form method="post" enctype="multipart/form-data" id="evForm"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">

<section class="card">
  <div class="card-h"><h2><?= ico('info') ?>Event information</h2></div>
  <div class="fg">
    <div class="field s8<?= $hc('marathon_name') ?>"><label for="marathon_name">Event name</label><input id="marathon_name" name="marathon_name" maxlength="150" value="<?= e($v['marathon_name']) ?>"<?= $isNew ? ' placeholder="e.g. Sogod Bay Sunrise 5K 2027"' : '' ?>><?= $er('marathon_name') ?></div>
    <div class="field s4"><label for="event_type">Event type</label><input id="event_type" name="event_type" list="typeList" maxlength="40" value="<?= e($v['event_type']) ?>"><datalist id="typeList"><?php foreach ($typeSuggest as $t) echo '<option value="' . e($t) . '">'; ?></datalist></div>
    <div class="field"><label for="tagline">Tagline</label><input id="tagline" name="tagline" maxlength="120" value="<?= e($v['tagline']) ?>"></div>
    <div class="field<?= $hc('description') ?>"><label for="description">Description</label><textarea id="description" name="description" rows="6"><?= e($v['description']) ?></textarea><?= $er('description') ?></div>
    <div class="field s6"><label for="organizer">Organizer / organization shown</label><input id="organizer" name="organizer" maxlength="100" value="<?= e($v['organizer']) ?>"<?= $isNew ? ' placeholder="Use the organizer named on the poster"' : '' ?>></div>
    <div class="field s3<?= $hc('contact_email') ?>"><label for="contact_email">Contact email</label><input id="contact_email" type="email" name="contact_email" value="<?= e($v['contact_email']) ?>"><?= $er('contact_email') ?></div>
    <div class="field s3"><label for="contact_phone">Contact phone</label><input id="contact_phone" name="contact_phone" maxlength="30" value="<?= e($v['contact_phone']) ?>"></div>
    <div class="field s6<?= $hc('facebook_url') ?>"><label for="facebook_url">Facebook link</label><input id="facebook_url" type="url" name="facebook_url" maxlength="255" value="<?= e($v['facebook_url']) ?>"><?= $er('facebook_url') ?></div>
    <div class="field s6"><label for="register_note">Registration note</label><input id="register_note" name="register_note" maxlength="500" value="<?= e($v['register_note']) ?>"></div>
    <div class="field<?= $hc('poster') ?>"><label>Main poster <small>(JPG, PNG or WebP, up to 3 MB. Choosing a file replaces the current poster.)</small></label>
      <div class="img-pick"><?php if ($ev['poster_image']): ?><img src="<?= e(poster($ev['poster_image'])) ?>" alt="Current poster"><?php endif; ?><input type="file" name="poster" accept="image/jpeg,image/png,image/webp"></div><?= $er('poster') ?></div>
  </div>
</section>

<section class="card">
  <div class="card-h"><h2><?= ico('location_on') ?>Location and dates</h2></div>
  <div class="fg">
    <div class="field s4<?= $hc('province_id') ?>"><label for="province_id">Province</label>
      <select id="province_id" name="province_id" data-geo-level="province" data-geo-group="evedit" data-geo-url="ajax/geo.php"><?= count($geoProv) === 1 ? '<option value="' . (int)$geoProv[0]['id'] . '" selected>' . e($geoProv[0]['name']) . '</option>' : geo_options($geoProv, (int)$v['province_id'], 'Choose a province') ?></select><?= $er('province_id') ?></div>
    <div class="field s4<?= $hc('municipality_id') ?>"><label for="municipality_id">City / Municipality</label>
      <select id="municipality_id" name="municipality_id" data-geo-level="municipality" data-geo-group="evedit"<?= $v['province_id'] ? '' : ' disabled' ?>><?= $v['province_id'] ? geo_options($geoMunis, (int)$v['municipality_id'], 'Choose a city / municipality') : '<option value="">Choose a province first</option>' ?></select><?= $er('municipality_id') ?></div>
    <div class="field s4<?= $hc('barangay_id') ?>"><label for="barangay_id">Barangay</label>
      <select id="barangay_id" name="barangay_id" data-geo-level="barangay" data-geo-group="evedit"<?= $v['municipality_id'] ? '' : ' disabled' ?>><?= $v['municipality_id'] ? geo_options($geoBrgys, (int)$v['barangay_id'], 'Choose a barangay') : '<option value="">Choose a city / municipality first</option>' ?></select><?= $er('barangay_id') ?></div>
    <div class="field s6<?= $hc('venue_name') ?>"><label for="venue_name">Venue</label><input id="venue_name" name="venue_name" maxlength="150" value="<?= e($v['venue_name']) ?>"><?= $er('venue_name') ?></div>
    <div class="field s6"><label for="start_location">Start location <small>(if different)</small></label><input id="start_location" name="start_location" maxlength="150" value="<?= e($v['start_location']) ?>"></div>
    <div class="field s4<?= $hc('event_datetime') ?>"><label for="event_datetime">Event date and time</label><input id="event_datetime" type="datetime-local" name="event_datetime" value="<?= e($v['event_datetime']) ?>"<?= $isNew ? ' min="' . date('Y-m-d', strtotime('tomorrow')) . 'T00:00"' : '' ?>><?= $er('event_datetime') ?>
      <div class="checks"><label><input type="checkbox" name="date_tba" value="1"<?= $v['date_tba'] ? ' checked' : '' ?>> Date not announced</label><label><input type="checkbox" name="time_tba" value="1"<?= $v['time_tba'] ? ' checked' : '' ?>> Start time not announced</label></div></div>
    <div class="field s4<?= $hc('reg_opens') ?>"><label for="reg_opens">Registration opens</label><input id="reg_opens" type="datetime-local" name="reg_opens" value="<?= e($v['reg_opens']) ?>"><?= $er('reg_opens') ?></div>
    <div class="field s4<?= $hc('reg_deadline') ?>"><label for="reg_deadline">Registration deadline</label><input id="reg_deadline" type="datetime-local" name="reg_deadline" value="<?= e($v['reg_deadline']) ?>"><?= $er('reg_deadline') ?></div>
  </div>
</section>

<section class="card">
  <div class="card-h"><h2><?= ico('route') ?>Race categories</h2></div>
  <?php if (!empty($errors['cats'])): ?><p class="err">Fix the highlighted categories below.</p><?php endif; ?>
  <div id="catList"><?php foreach ($cats as $i => $c) $catCard($c, $i); ?></div>
  <button type="button" class="btn sm ghost" id="addCat"><?= ico('add') ?>Add category</button>
  <template id="catTpl"><?php $catCard($blankCat, 0); ?></template>
</section>

<section class="card">
  <div class="card-h"><h2><?= ico('tune') ?>Registration settings and kit</h2></div>
  <div class="fg">
    <div class="field<?= $hc('shirt_sizes') ?>"><label>Shirt and singlet sizes stocked</label>
      <div class="checks"><?php $have = array_filter(explode(',', $v['shirt_sizes'])); foreach (['XS', 'S', 'M', 'L', 'XL', 'XXL'] as $s): ?><label><input type="checkbox" name="shirt_sizes[]" value="<?= $s ?>"<?= in_array($s, $have, true) ? ' checked' : '' ?>><?= $s ?></label><?php endforeach; ?></div><?= $er('shirt_sizes') ?></div>
    <div class="field s8"><label for="resident_label">Resident rate label <small>(only if residents pay less)</small></label><input id="resident_label" name="resident_label" maxlength="60" value="<?= e($v['resident_label']) ?>"></div>
    <div class="field s4<?= $hc('bib_start') ?>"><label for="bib_start">First bib number</label><input id="bib_start" name="bib_start" inputmode="numeric" value="<?= e($v['bib_start']) ?>"><?= $er('bib_start') ?></div>
    <div class="field s6"><label for="requirements">Requirements</label><textarea id="requirements" name="requirements" rows="3"><?= e($v['requirements']) ?></textarea></div>
    <div class="field s6"><label for="payment_instructions">Payment instructions</label><textarea id="payment_instructions" name="payment_instructions" rows="3"><?= e($v['payment_instructions']) ?></textarea></div>
    <div class="field"><label>Kit inclusions</label><div class="checks"><?php foreach ($allInc as $i): ?><label><input type="checkbox" name="inc[]" value="<?= (int)$i['inclusion_id'] ?>"<?= in_array((int)$i['inclusion_id'], $incSel, true) ? ' checked' : '' ?>><?= e($i['inclusion_name']) ?></label><?php endforeach; ?></div></div>
    <div class="field"><label for="inc_other">Other inclusions <small>(one per line)</small></label><textarea id="inc_other" name="inc_other" rows="2"><?= e($incOther) ?></textarea></div>
    <div class="field s6"><label for="singlet_label">Singlet name</label><input id="singlet_label" name="singlet_label" maxlength="60" value="<?= e($v['singlet_label']) ?>"></div>
    <div class="field s6"><label for="shirt_label">Shirt name</label><input id="shirt_label" name="shirt_label" maxlength="60" value="<?= e($v['shirt_label']) ?>"></div>
    <div class="field"><label for="kit_claim_note">Kit claiming details</label><input id="kit_claim_note" name="kit_claim_note" maxlength="255" value="<?= e($v['kit_claim_note']) ?>"></div>
  </div>
</section>

<section class="card">
  <div class="card-h"><h2><?= ico('image') ?>Official posters</h2><span class="muted">Up to 4 photos on the event page</span></div>
  <?php if (!empty($errors['media'])): ?><p class="err"><?= e($errors['media']) ?></p><?php endif; ?>
  <div class="slots">
  <?php foreach ($mediaSlots as $mi => $md): ?>
    <div class="slot">
      <input type="hidden" name="media_id[]" value="<?= (int)$md['id'] ?>">
      <?php if ($md['path']): ?><img src="<?= e(poster($md['path'])) ?>" alt="Poster <?= $mi + 1 ?>"><?php else: ?><div class="ph">Poster <?= $mi + 1 ?> (empty)</div><?php endif; ?>
      <input type="file" name="media_file[]" accept="image/jpeg,image/png,image/webp">
      <input name="media_caption[]" maxlength="150" value="<?= e($md['caption']) ?>" placeholder="Caption, e.g. Registration rates">
      <?php if ($md['path']): ?><div class="checks"><label><input type="checkbox" name="media_remove[]" value="<?= $mi ?>"> Remove this poster</label></div><?php endif; ?>
    </div>
  <?php endforeach; ?>
  </div>
</section>

<section class="card">
  <div class="card-h"><h2><?= ico('schedule') ?>Schedule of activities</h2></div>
  <?php if (!empty($errors['sched'])): ?><p class="err"><?= e($errors['sched']) ?></p><?php endif; ?>
  <div class="rep-box" data-rep="sch"><div class="rep-list"><?php foreach ($sched as $r) $schRow($r); ?></div>
    <button type="button" class="btn sm ghost rep-add"><?= ico('add') ?>Add activity</button>
    <template id="tpl-sch"><?php $schRow(['time' => '', 'title' => '', 'body' => '', 'tag' => '', 'hl' => 0]); ?></template></div>
  <div class="fg" style="margin-top:1rem">
    <div class="field s6"><label for="assembly_note">Start-time caption</label><input id="assembly_note" name="assembly_note" maxlength="120" value="<?= e($v['assembly_note']) ?>"></div>
    <div class="field s6"><label for="bag_drop_note">Bag drop reminder</label><input id="bag_drop_note" name="bag_drop_note" maxlength="255" value="<?= e($v['bag_drop_note']) ?>"></div>
    <?php if ($hasSchedImg): ?>
    <div class="field<?= $hc('schedule_image') ?>"><label>Schedule photo <small>(1 image, up to 3 MB. A new file replaces the old one.)</small></label>
      <div class="img-pick"><?php if ($ev['schedule_image'] ?? null): ?><img src="<?= e(poster($ev['schedule_image'])) ?>" alt="Current schedule photo"><?php endif; ?>
        <div><input type="file" name="schedule_image" accept="image/jpeg,image/png,image/webp"><?php if ($ev['schedule_image'] ?? null): ?><div class="checks" style="margin-top:.5rem"><label><input type="checkbox" name="remove_schedule_image" value="1"> Remove current photo</label></div><?php endif; ?></div></div><?= $er('schedule_image') ?></div>
    <?php endif; ?>
  </div>
</section>

<section class="card">
  <div class="card-h"><h2><?= ico('emoji_events') ?>Event page content</h2></div>
  <?php if (!empty($errors['secs'])): ?><p class="err"><?= e($errors['secs']) ?></p><?php endif; ?>
  <?php $secBox('highlight'); $secBox('entitlement'); $secBox('award'); ?>
  <?php if ($hasRouteMap): ?>
  <div class="rep-box"><div class="rep-head"><b>Course map</b></div>
    <div class="fg" style="margin-bottom:1rem">
      <div class="field<?= $hc('route_image') ?>"><label>Course map photo <small>(1 image, JPG, PNG or WebP, up to 3 MB. Shown on the event page in place of the sample route drawing.)</small></label>
        <div class="img-pick"><?php if ($ev['route_image'] ?? null): ?><img src="<?= e(poster($ev['route_image'])) ?>" alt="Current course map"><?php endif; ?>
          <div><input type="file" name="route_image" accept="image/jpeg,image/png,image/webp"><?php if ($ev['route_image'] ?? null): ?><div class="checks" style="margin-top:.5rem"><label><input type="checkbox" name="remove_route_image" value="1"> Remove current photo</label></div><?php endif; ?></div></div><?= $er('route_image') ?></div>
      <div class="field"><label for="route_description">Course map description <small>(optional)</small></label><textarea id="route_description" name="route_description" rows="3" maxlength="1000" placeholder="e.g. Start and finish at the barangay hall. 2.5 km out to the turnaround, then 2.5 km back."><?= e($v['route_description']) ?></textarea></div>
    </div>
  </div>
  <?php else: ?><p class="note"><?= ico('info') ?>The Course map fields need a small database update. Import Admin/db/migration_course_map.sql in phpMyAdmin, then reload this page.</p><?php endif; ?>
  <div class="fg" style="margin-bottom:1rem">
    <div class="field s8"><label for="route_title">Route name</label><input id="route_title" name="route_title" maxlength="120" value="<?= e($v['route_title']) ?>"></div>
    <div class="field s4<?= $hc('route_km') ?>"><label for="route_km">Course length (km)</label><input id="route_km" name="route_km" inputmode="decimal" value="<?= e($v['route_km']) ?>"><?= $er('route_km') ?></div>
  </div>
  <?php $secBox('aid'); $secBox('policy'); ?>
</section>

<div class="sticky-bar">
  <a class="btn ghost" href="<?= $isNew ? 'events.php' : 'event_view.php?id=' . $id ?>">Cancel</a>
  <?php if ($isNew): ?>
  <span style="display:flex;gap:.6rem">
    <button class="btn ghost" type="submit" name="action" value="save"><?= ico('save') ?>Save draft</button>
    <button class="btn" type="submit" name="action" value="publish" data-confirm="Publish this event?" data-confirm-text="It becomes visible to runners right away." data-confirm-btn="Publish" data-confirm-icon="question"><?= ico('send') ?>Publish now</button>
  </span>
  <?php else: ?>
  <button class="btn" type="submit"><?= ico('save') ?>Save changes</button>
  <?php endif; ?>
</div>
</form>

<script src="assets/js/geo.js"></script>
<script>
(function () {
  // repeatable rows: schedule + page content blocks
  document.querySelectorAll('.rep-box').forEach(function (box) {
    var list = box.querySelector('.rep-list'), tpl = box.querySelector('template');
    box.querySelector('.rep-add').addEventListener('click', function () { list.appendChild(tpl.content.cloneNode(true)); });
    box.addEventListener('click', function (e) { var b = e.target.closest('.rep-rm'); if (b) b.closest('.rep-row').remove(); });
  });
  // categories
  var cl = document.getElementById('catList');
  document.getElementById('addCat').addEventListener('click', function () { cl.appendChild(document.getElementById('catTpl').content.cloneNode(true)); });
  cl.addEventListener('click', function (e) { var b = e.target.closest('.cat-rm'); if (b && !b.disabled) b.closest('.cat-card').remove(); });
})();
</script>
<?php require __DIR__ . '/includes/layout_end.php';