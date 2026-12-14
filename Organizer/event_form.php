<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../Runner/includes/geo.php';   // province > municipality > barangay lists
$me  = require_org();
$pdo = getDbConnection();

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$ev = $id ? require_event($id) : null;
$evProvIds    = geo_event_province_ids($pdo);                                           // events are held in Southern Leyte only
$keepProvince = $ev ? geo_ids_for_barangay($pdo, (int)$ev['barangay_id'])['province_id'] : 0;   // an older event elsewhere keeps its province
if ($ev && in_array($ev['status'], ['pending_review', 'cancelled'], true)) {
    flash($ev['status'] === 'pending_review' ? 'This event is with the Admin for review. Withdraw it first if you need to edit it.' : 'Cancelled events cannot be edited.', 'error');
    redirect('event_view.php?id=' . $id);
}
if ($ev && event_locked($ev)) {   // published and still upcoming: no more edits (also blocks direct URLs and form posts)
    flash('This event is published and open for registration, so it can no longer be edited. Contact Runya Admin if something needs to change.', 'error');
    redirect('event_view.php?id=' . $id);
}
$isLive = $ev && $ev['status'] === 'published';

/* ---------- lookups ---------- */
$allInc = $pdo->query('SELECT inclusion_id, inclusion_name FROM inclusion ORDER BY inclusion_name')->fetchAll();
$typeSuggest = ['Fun Run', 'Trail Run', 'Color Dash', 'Charity Run', 'Half Marathon', 'Marathon', 'Anniversary Run'];
$hasRouteMap = (bool)$pdo->query("SHOW COLUMNS FROM marathon LIKE 'route_image'")->fetch();   // needs Admin/db/migration_course_map.sql
$hasSchedImg = (bool)$pdo->query("SHOW COLUMNS FROM marathon LIKE 'schedule_image'")->fetch();   // needs Organizer/db/migration_organizer_v2_event_content.sql
$iconChoices = ['' => 'Automatic', 'star' => 'Star', 'directions_run' => 'Runner', 'emoji_events' => 'Trophy', 'timer' => 'Timer', 'celebration' => 'Celebration', 'icecream' => 'Treats',
    'redeem' => 'Gift', 'workspace_premium' => 'Medal', 'sell' => 'Tag / bib', 'checkroom' => 'Shirt / singlet', 'water_drop' => 'Water / hydration', 'local_hospital' => 'Medical',
    'favorite' => 'Heart', 'groups' => 'Group', 'restaurant' => 'Food', 'photo_camera' => 'Photos'];
$secTypes = ['highlight' => true, 'entitlement' => true, 'award' => false, 'aid' => true, 'policy' => false];   // type => has icon
$blankCat = ['category_id' => 0, 'label' => '', 'distance_km' => '', 'reg_fee' => '', 'slots' => '', 'singlet_mode' => 'none', 'singlet_fee' => '', 'shirt_mode' => 'none', 'shirt_fee' => '', 'regs' => 0,
    'tier_label' => '', 'title' => '', 'summary' => '', 'gun_start' => '', 'wave_no' => '', 'is_popular' => 0, 'resident_fee' => '', 'regular_fee' => '', 'slots_offline' => 0,
    'prizes' => ['overall' => ['', '', ''], 'female' => ['', '', ''], 'male' => ['', '', '']]];
$money = fn($x) => ($x === null || $x === '' || (float)$x == 0) ? '' : rtrim(rtrim(number_format((float)$x, 2, '.', ''), '0'), '.');

/* ---------- current values (edit) or defaults (create) ---------- */
$v = [
    'marathon_name' => '', 'event_type' => 'Fun Run', 'tagline' => '', 'description' => '', 'organizer' => $me['organization'] ?? '',
    'contact_email' => $me['email'], 'contact_phone' => $me['contact_number'] ?? '',
    'province_id' => '', 'municipality_id' => '', 'barangay_id' => '', 'venue_name' => '', 'start_location' => '',
    'event_datetime' => '', 'date_tba' => 0, 'time_tba' => 0, 'reg_opens' => '', 'reg_deadline' => '',
    'bib_start' => 1001, 'shirt_sizes' => 'XS,S,M,L,XL,XXL', 'requirements' => '', 'payment_instructions' => '',
    'kit_claim_note' => '', 'singlet_label' => 'Event singlet', 'shirt_label' => 'Finisher shirt',
    'facebook_url' => '', 'register_note' => '', 'assembly_note' => '', 'bag_drop_note' => '', 'route_title' => '', 'route_km' => '', 'resident_label' => '', 'route_description' => '',
];
$cats = [$blankCat];
$secs = array_fill_keys(array_keys($secTypes), []);
$sched = [];
$mediaSlots = array_fill(0, 4, ['id' => 0, 'path' => '', 'caption' => '']);   // Official posters: max 4
$incSel = [];
if ($ev) {
    foreach ($v as $k => $_) if (array_key_exists($k, $ev) && $ev[$k] !== null) $v[$k] = $ev[$k];
    $g = geo_ids_for_barangay($pdo, (int)$ev['barangay_id']);
    $v['province_id'] = $g['province_id']; $v['municipality_id'] = $g['municipality_id']; $v['barangay_id'] = $g['barangay_id'];
    foreach (['event_datetime', 'reg_opens', 'reg_deadline'] as $k) $v[$k] = $ev[$k] ? date('Y-m-d\TH:i', strtotime($ev[$k])) : '';
    $cs = $pdo->prepare('SELECT c.*, (SELECT COUNT(*) FROM registration r WHERE r.category_id = c.category_id) AS regs FROM category c WHERE c.marathon_id = ? ORDER BY c.distance_km, c.category_id');
    $cs->execute([$id]);
    $cats = $cs->fetchAll() ?: $cats;
    foreach ($cats as &$c) {   // normalise DB values for the form
        $c = $c + $blankCat;
        foreach (['tier_label', 'title', 'summary', 'wave_no', 'slots'] as $k) if ($c[$k] === null) $c[$k] = '';
        $c['gun_start'] = $c['gun_start'] ? substr($c['gun_start'], 0, 5) : '';
        $c['distance_km'] = $c['distance_km'] === '' ? '' : (string)(int)round((float)$c['distance_km']);
        foreach (['reg_fee' => 1, 'singlet_fee' => 1, 'shirt_fee' => 1, 'resident_fee' => 1, 'regular_fee' => 1] as $k => $_) $c[$k] = $k === 'reg_fee' && $c[$k] !== '' ? (string)(int)round((float)$c[$k]) : ((float)$c[$k] == 0 ? '' : (string)(int)round((float)$c[$k]));
        if ($c['reg_fee'] === '' ) $c['reg_fee'] = '0';
        $c['prizes'] = $blankCat['prizes'];
    }
    unset($c);
    $catIdx = [];
    foreach ($cats as $ix => $c) $catIdx[(int)$c['category_id']] = $ix;
    $pzq = $pdo->prepare('SELECT p.category_id, p.division, p.cash_amount, r.rank_place FROM prize p JOIN `rank` r ON r.rank_id = p.rank_id JOIN category c ON c.category_id = p.category_id WHERE c.marathon_id = ? AND p.cash_amount IS NOT NULL');
    $pzq->execute([$id]);
    foreach ($pzq as $pz) if (isset($catIdx[(int)$pz['category_id']]) && $pz['rank_place'] >= 1 && $pz['rank_place'] <= 3 && isset($blankCat['prizes'][$pz['division']]))
        $cats[$catIdx[(int)$pz['category_id']]]['prizes'][$pz['division']][$pz['rank_place'] - 1] = ((float)$pz['cash_amount'] == 0 ? '' : (string)(int)round((float)$pz['cash_amount']));
    $sq = $pdo->prepare('SELECT section_type, title, body, icon FROM marathon_section WHERE marathon_id = ? ORDER BY section_type, sort_order, section_id');
    $sq->execute([$id]);
    foreach ($sq as $r) if (isset($secs[$r['section_type']])) $secs[$r['section_type']][] = ['title' => $r['title'], 'body' => $r['body'], 'icon' => (string)$r['icon']];
    $sc = $pdo->prepare('SELECT start_time, title, body, tag, is_highlight FROM marathon_schedule WHERE marathon_id = ? ORDER BY start_time, schedule_id');
    $sc->execute([$id]);
    foreach ($sc as $r) $sched[] = ['time' => substr($r['start_time'], 0, 5), 'title' => $r['title'], 'body' => (string)$r['body'], 'tag' => (string)$r['tag'], 'hl' => (int)$r['is_highlight']];
    $mq = $pdo->prepare('SELECT media_id, image_path, caption FROM marathon_media WHERE marathon_id = ? ORDER BY sort_order, media_id LIMIT 4');
    $mq->execute([$id]);
    foreach ($mq->fetchAll() as $mi => $r) $mediaSlots[$mi] = ['id' => (int)$r['media_id'], 'path' => $r['image_path'], 'caption' => (string)$r['caption']];
    if ($v['route_km'] !== '') $v['route_km'] = rtrim(rtrim(number_format((float)$v['route_km'], 2, '.', ''), '0'), '.');
    $ci = $pdo->prepare('SELECT DISTINCT ci.inclusion_id FROM category_inclusion ci JOIN category c ON c.category_id = ci.category_id WHERE c.marathon_id = ?');
    $ci->execute([$id]);
    $incSel = array_map('intval', $ci->fetchAll(PDO::FETCH_COLUMN));
} else {
    $race = array_search('Race bib', array_column($allInc, 'inclusion_name'));
    if ($race !== false) $incSel[] = (int)$allInc[$race]['inclusion_id'];
}

/* ---------- photos kept between a failed save and the next try ----------
   When a save fails validation, the images that were just uploaded are kept (in the uploads folder, remembered in the session)
   so the organizer does not have to pick them again. A fresh visit to the form throws them away. */
$pend = $_SESSION['evf_pending'][$id] ?? [];
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $pend) {
    foreach ([$pend['poster'] ?? null, $pend['sched'] ?? null, $pend['route'] ?? null] as $f) delete_upload($f);
    foreach (($pend['media'] ?? []) as $f) delete_upload($f);
    unset($_SESSION['evf_pending'][$id]);
    $pend = [];
}
$pendMedia = [];
$incOther = '';

/* ---------- save ---------- */
$errors = [];
$catErr = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) { flash('Your session expired. Please try again.', 'error'); redirect($_SERVER['REQUEST_URI']); }
    $submit = ($_POST['action'] ?? '') === 'submit';

    foreach (['marathon_name' => 150, 'event_type' => 40, 'tagline' => 120, 'organizer' => 100, 'contact_email' => 100, 'contact_phone' => 30, 'venue_name' => 150, 'start_location' => 150,
              'kit_claim_note' => 255, 'singlet_label' => 60, 'shirt_label' => 60,
              'facebook_url' => 255, 'register_note' => 500, 'assembly_note' => 120, 'bag_drop_note' => 255, 'route_title' => 120, 'route_km' => 10, 'resident_label' => 60] as $k => $max) $v[$k] = post_str($k, $max);
    $v['description'] = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 4000);
    $v['route_description'] = mb_substr(trim((string)($_POST['route_description'] ?? '')), 0, 1000);
    $v['requirements'] = mb_substr(trim((string)($_POST['requirements'] ?? '')), 0, 2000);
    $v['payment_instructions'] = mb_substr(trim((string)($_POST['payment_instructions'] ?? '')), 0, 2000);
    $v['province_id']     = (int)($_POST['province_id'] ?? 0);
    $v['municipality_id'] = (int)($_POST['municipality_id'] ?? 0);
    $v['barangay_id']     = (int)($_POST['barangay_id'] ?? 0);
    $v['date_tba'] = !empty($_POST['date_tba']) ? 1 : 0;
    $v['time_tba'] = !empty($_POST['time_tba']) ? 1 : 0;
    foreach (['event_datetime', 'reg_opens', 'reg_deadline'] as $k) $v[$k] = trim((string)($_POST[$k] ?? ''));
    $v['bib_start'] = (int)($_POST['bib_start'] ?? 1001);
    $sz = array_values(array_intersect(['XS', 'S', 'M', 'L', 'XL', 'XXL'], (array)($_POST['shirt_sizes'] ?? [])));
    $v['shirt_sizes'] = implode(',', $sz);
    $incSel = array_map('intval', (array)($_POST['inc'] ?? []));
    $incOther = mb_substr((string)($_POST['inc_other'] ?? ''), 0, 1000);
    $extraInc = array_filter(array_map(fn($s) => mb_substr(trim($s), 0, 80), preg_split('/[\r\n,]+/', (string)($_POST['inc_other'] ?? ''))));

    // categories
    $cats = [];
    $gs = fn($x) => is_scalar($x) ? trim((string)$x) : '';
    $rows = max(count((array)($_POST['cat_label'] ?? [])), 0);
    for ($i = 0; $i < $rows; $i++) {
        $lbl = mb_substr(trim((string)$_POST['cat_label'][$i]), 0, 50);
        $km  = trim((string)($_POST['cat_km'][$i] ?? ''));
        $fee = trim((string)($_POST['cat_fee'][$i] ?? ''));
        $mode = fn($x) => in_array($x, ['none', 'included', 'optional'], true) ? $x : 'none';
        $pzv = ['overall' => [], 'female' => [], 'male' => []];   // prizes are read by position BEFORE blank rows are skipped, so the flat arrays stay aligned
        foreach ($pzv as $dv => $_) for ($pl = 0; $pl < 3; $pl++) $pzv[$dv][$pl] = $gs($_POST['pz_' . $dv][$i * 3 + $pl] ?? '');
        if ($lbl === '' && $km === '' && $fee === '') continue;
        $cats[] = [
            'category_id' => (int)($_POST['cat_id'][$i] ?? 0), 'label' => $lbl, 'distance_km' => $km, 'reg_fee' => $fee,
            'slots' => trim((string)($_POST['cat_slots'][$i] ?? '')),
            'singlet_mode' => $mode($_POST['cat_singlet'][$i] ?? 'none'), 'singlet_fee' => trim((string)($_POST['cat_singlet_fee'][$i] ?? '')),
            'shirt_mode' => $mode($_POST['cat_shirt'][$i] ?? 'none'), 'shirt_fee' => trim((string)($_POST['cat_shirt_fee'][$i] ?? '')), 'regs' => 0,
            'tier_label' => mb_substr($gs($_POST['cat_tier'][$i] ?? ''), 0, 40), 'title' => mb_substr($gs($_POST['cat_title'][$i] ?? ''), 0, 100), 'summary' => mb_substr($gs($_POST['cat_summary'][$i] ?? ''), 0, 255),
            'gun_start' => $gs($_POST['cat_gun'][$i] ?? ''), 'wave_no' => $gs($_POST['cat_wave'][$i] ?? ''), 'is_popular' => ($_POST['cat_popular'][$i] ?? '0') === '1' ? 1 : 0,
            'resident_fee' => $gs($_POST['cat_resident_fee'][$i] ?? ''), 'regular_fee' => $gs($_POST['cat_regular_fee'][$i] ?? ''), 'slots_offline' => $gs($_POST['cat_offline'][$i] ?? ''),
            'prizes' => $pzv,
        ];
    }
    if ($ev) {   // re-attach registration counts to existing rows
        $cnt = $pdo->prepare('SELECT category_id, COUNT(*) FROM registration WHERE marathon_id = ? GROUP BY category_id'); $cnt->execute([$id]);
        $counts = $cnt->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($cats as &$c) $c['regs'] = (int)($counts[$c['category_id']] ?? 0);
        unset($c);
    }
    if (!$cats) $cats = [$blankCat];

    // page content: highlights, entitlements, special awards, aid stations, safety rules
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
    $sT = (array)($_POST['sch_time'] ?? []);
    foreach ($sT as $j => $tm) {
        $row = ['time' => $gs($tm), 'title' => mb_substr($gs($_POST['sch_title'][$j] ?? ''), 0, 120), 'body' => mb_substr($gs($_POST['sch_body'][$j] ?? ''), 0, 255),
                'tag' => mb_substr($gs($_POST['sch_tag'][$j] ?? ''), 0, 30), 'hl' => ($_POST['sch_hl'][$j] ?? '0') === '1' ? 1 : 0];
        if ($row['time'] === '' && $row['title'] === '' && $row['body'] === '') continue;
        $sched[] = $row;
        if (count($sched) >= 40) break;
    }
    $removeSched = !empty($_POST['remove_schedule_image']);
    $removeRoute = !empty($_POST['remove_route_image']);
    // official posters (4 slots): captions, removals, new files
    $mediaNew = [0 => null, 1 => null, 2 => null, 3 => null];
    $mediaRemove = array_map('intval', (array)($_POST['media_remove'] ?? []));
    $mediaId = (array)($_POST['media_id'] ?? []);
    $mediaCap = (array)($_POST['media_caption'] ?? []);
    for ($mi = 0; $mi < 4; $mi++) {
        $mediaSlots[$mi]['caption'] = mb_substr($gs($mediaCap[$mi] ?? ''), 0, 150);
        if (!empty($_FILES['media_file']['name'][$mi])) {
            $one = ['name' => $_FILES['media_file']['name'][$mi], 'type' => $_FILES['media_file']['type'][$mi], 'tmp_name' => $_FILES['media_file']['tmp_name'][$mi],
                    'error' => $_FILES['media_file']['error'][$mi], 'size' => $_FILES['media_file']['size'][$mi]];
            [$mp, $merr] = save_image($one, 'posters', 3_000_000, 200);
            if ($merr) $errors['media'] = 'Poster ' . ($mi + 1) . ': ' . $merr;
            else { $mediaNew[$mi] = $mp; if (!empty($pend['media'][$mi])) delete_upload($pend['media'][$mi]); unset($pend['media'][$mi]); }
        }
        if (!$mediaNew[$mi] && !empty($pend['media'][$mi])) {          // a photo kept from the previous try
            if (in_array($mi, $mediaRemove, true)) { delete_upload($pend['media'][$mi]); unset($pend['media'][$mi]); }   // the X button was pressed
            else $mediaNew[$mi] = $pend['media'][$mi];
        }
    }

    // --- validation
    if ($v['marathon_name'] === '') $errors['marathon_name'] = 'Give your event a name.';
    $place = null;
    if (!$v['province_id']) $errors['province_id'] = 'Choose the province.';
    elseif (!$v['municipality_id']) $errors['municipality_id'] = 'Choose the city or municipality.';
    elseif (!$v['barangay_id']) $errors['barangay_id'] = 'Choose the barangay.';
    elseif (!($place = geo_resolve($pdo, $v['province_id'], $v['municipality_id'], $v['barangay_id']))) $errors['barangay_id'] = 'That barangay is not in the city or municipality you chose. Please pick again.';
    elseif ($evProvIds && !in_array($place['province_id'], $evProvIds, true) && !($ev && $place['province_id'] === $keepProvince)) {
        $place = null; $errors['province_id'] = 'Runya events can only be held in ' . GEO_EVENT_PROVINCE . '.';
    }
    if ($v['venue_name'] === '') $errors['venue_name'] = 'Enter the venue.';
    if ($v['contact_email'] !== '' && !filter_var($v['contact_email'], FILTER_VALIDATE_EMAIL)) $errors['contact_email'] = 'Enter a valid email address.';
    $dt = $v['event_datetime'] !== '' ? strtotime($v['event_datetime']) : false;
    if (!$v['date_tba'] && !$dt) $errors['event_datetime'] = 'Set the event date and time, or mark the date as not announced.';
    // a NEW event can be as early as tomorrow (not today or earlier)
    if (!$ev && $dt && !$v['date_tba'] && $dt < strtotime('tomorrow'))
        $errors['event_datetime'] = 'The event must be tomorrow or later. Pick a date on or after ' . date('M j, Y', strtotime('tomorrow')) . '.';
    $rdl = $v['reg_deadline'] !== '' ? strtotime($v['reg_deadline']) : false;
    $rop = $v['reg_opens'] !== '' ? strtotime($v['reg_opens']) : false;
    // registration window: opens < deadline < event start (never equal, never reversed)
    $rop = $rop ? (int)(floor($rop / 60) * 60) : false;      // compare to the minute, like the date pickers do
    $rdl = $rdl ? (int)(floor($rdl / 60) * 60) : false;
    $evt = ($dt && !$v['date_tba']) ? (int)(floor($dt / 60) * 60) : false;
    if ($rdl && $evt && $rdl >= $evt) $errors['reg_deadline'] = $rdl === $evt ? 'The deadline cannot be the same as the event start date and time.' : 'The deadline must be before the event start date and time.';
    if ($rop && $evt && $rop >= $evt) $errors['reg_opens'] = $rop === $evt ? 'Registration cannot open at the same date and time the event starts.' : 'Registration must open before the event start date and time.';
    if ($rop && $rdl) {
        if ($rop === $rdl) {
            $errors['reg_opens'] = $errors['reg_opens'] ?? 'Registration opening and the deadline cannot be the same date and time.';
            $errors['reg_deadline'] = $errors['reg_deadline'] ?? 'Registration opening and the deadline cannot be the same date and time.';
        } elseif ($rop > $rdl) {
            $errors['reg_opens'] = $errors['reg_opens'] ?? 'Registration must open before the deadline.';
            $errors['reg_deadline'] = $errors['reg_deadline'] ?? 'The deadline cannot be before registration opens.';
        }
    }
    if ($v['bib_start'] < 1 || $v['bib_start'] > 9999999) $errors['bib_start'] = 'Use a number between 1 and 9,999,999.';
    if ($ev && $v['bib_start'] != $ev['bib_start']) {
        $has = $pdo->prepare('SELECT COUNT(*) FROM registration WHERE marathon_id = ?'); $has->execute([$id]);
        if ((int)$has->fetchColumn() > 0) { $errors['bib_start'] = 'The first bib number is locked once runners have registered.'; $v['bib_start'] = $ev['bib_start']; }
    }
    if (!$sz) $errors['shirt_sizes'] = 'Pick at least one shirt size.';
    $labels = [];
    foreach ($cats as $i => $c) {
        if ($c['label'] === '') $catErr[$i][] = 'Name the category (for example 5KM).';
        elseif (isset($labels[strtolower($c['label'])])) $catErr[$i][] = 'Two categories share the same name.';
        $labels[strtolower($c['label'])] = 1;
        if (!preg_match('/^\d{1,3}$/', (string)$c['distance_km']) || (int)$c['distance_km'] < 1 || (int)$c['distance_km'] > 500) $catErr[$i][] = 'Enter the distance as a whole number of km (1 to 500).';
        if (!preg_match('/^\d{1,5}$/', (string)$c['reg_fee'])) $catErr[$i][] = 'Enter the registration fee as a whole number (use 0 for free).';
        if ($c['slots'] !== '' && (!ctype_digit($c['slots']) || (int)$c['slots'] < 1 || (int)$c['slots'] > 60000)) $catErr[$i][] = 'Slots must be a whole number, or empty for unlimited.';
        if ($c['slots'] !== '' && ctype_digit($c['slots']) && $c['regs'] > (int)$c['slots']) $catErr[$i][] = 'This category already has ' . $c['regs'] . ' registrations.';
        foreach (['singlet' => 'singlet', 'shirt' => 'shirt'] as $k => $nm)
            if ($c[$k . '_mode'] === 'optional' && (!preg_match('/^\d{1,5}$/', (string)$c[$k . '_fee']) || (int)$c[$k . '_fee'] < 1)) $catErr[$i][] = 'Enter the add-on price for the optional ' . $nm . ' as a whole number.';
    }
    foreach ($cats as $i => $c) {
        if ($c['gun_start'] !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $c['gun_start'])) $catErr[$i][] = 'Gun start must be a valid time.';
        if ($c['wave_no'] !== '' && (!ctype_digit($c['wave_no']) || (int)$c['wave_no'] < 1 || (int)$c['wave_no'] > 50)) $catErr[$i][] = 'Wave must be a number from 1 to 50.';
        foreach (['resident_fee' => 'resident fee', 'regular_fee' => 'regular (struck-through) price'] as $k => $nm)
            if ($c[$k] !== '' && !preg_match('/^\d{1,5}$/', (string)$c[$k])) $catErr[$i][] = 'Enter the ' . $nm . ' as a whole number or leave it empty.';
        if ($c['resident_fee'] !== '' && $v['resident_label'] === '') $catErr[$i][] = 'Fill in the resident rate label under Registration settings to use a resident fee.';
        if ($c['slots_offline'] !== '' && !ctype_digit($c['slots_offline'])) $catErr[$i][] = 'Registered offline must be a whole number.';
        elseif ($c['slots'] !== '' && ctype_digit($c['slots']) && (int)$c['slots_offline'] > (int)$c['slots']) $catErr[$i][] = 'Registered offline cannot be more than the max slots.';
        foreach ($c['prizes'] as $dv => $list) foreach ($list as $amt)
            if ($amt !== '' && !preg_match('/^\d{1,6}$/', (string)$amt)) { $catErr[$i][] = 'Prize amounts must be whole numbers.'; break 2; }
    }
    if ($v['facebook_url'] !== '' && !preg_match('#^https?://#i', $v['facebook_url'])) $errors['facebook_url'] = 'Start the link with https://';
    if ($v['route_km'] !== '' && (!is_numeric($v['route_km']) || (float)$v['route_km'] <= 0 || (float)$v['route_km'] > 500)) $errors['route_km'] = 'Enter the course length in km.';
    foreach ($sched as $row) {
        if ($row['title'] === '' || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $row['time'])) { $errors['sched'] = 'Every schedule row needs a time and an activity title.'; break; }
    }
    foreach ($secs as $t => $rowsT) foreach ($rowsT as $r) if ($r['title'] === '') { $errors['secs'] = 'Every highlight, entitlement, award, aid station and rule needs a title.'; break 2; }
    if ($catErr) $errors['cats'] = true;
    if ($ev) {   // categories removed from the form must have no registrations
        $keep = array_filter(array_column($cats, 'category_id'));
        $ex = $pdo->prepare('SELECT c.category_id, c.label, (SELECT COUNT(*) FROM registration r WHERE r.category_id = c.category_id) n FROM category c WHERE c.marathon_id = ?'); $ex->execute([$id]);
        foreach ($ex as $row) if (!in_array((int)$row['category_id'], $keep, true) && $row['n'] > 0) { $errors['cats_global'] = 'The ' . $row['label'] . ' category has registrations and cannot be removed.'; }
    }
    $newPoster = null;
    if (!empty($_FILES['poster']['name'])) {
        [$newPoster, $perr] = save_image($_FILES['poster'], 'posters', 3_000_000, 200);
        if ($perr) $errors['poster'] = $perr;
        elseif ($newPoster && !empty($pend['poster'])) { delete_upload($pend['poster']); unset($pend['poster']); }
    }
    if (!$newPoster && !empty($pend['poster'])) $newPoster = $pend['poster'];        // kept from the previous try
    $newSched = null;
    if ($hasSchedImg && !empty($_FILES['schedule_image']['name'])) {
        [$newSched, $serr] = save_image($_FILES['schedule_image'], 'schedule', 3_000_000, 200);
        if ($serr) $errors['schedule_image'] = $serr;
        elseif ($newSched && !empty($pend['sched'])) { delete_upload($pend['sched']); unset($pend['sched']); }
    }
    if ($hasSchedImg && !$newSched && !empty($pend['sched'])) {
        if ($removeSched) { delete_upload($pend['sched']); unset($pend['sched']); } else $newSched = $pend['sched'];
    }
    $newRoute = null;
    if ($hasRouteMap && !empty($_FILES['route_image']['name'])) {
        [$newRoute, $rerr] = save_image($_FILES['route_image'], 'routes', 3_000_000, 200);
        if ($rerr) $errors['route_image'] = $rerr;
        elseif ($newRoute && !empty($pend['route'])) { delete_upload($pend['route']); unset($pend['route']); }
    }
    if ($hasRouteMap && !$newRoute && !empty($pend['route'])) {
        if ($removeRoute) { delete_upload($pend['route']); unset($pend['route']); } else $newRoute = $pend['route'];
    }
    if ($submit) {
        if (!$newPoster && empty($ev['poster_image'])) $errors['poster'] = $errors['poster'] ?? 'Upload a poster before submitting. The Admin needs it to review the event.';
        if (mb_strlen($v['description']) < 30) $errors['description'] = 'Add a description (at least 30 characters) before submitting.';
        if ($v['contact_email'] === '' && $v['contact_phone'] === '') $errors['contact_email'] = 'Add a contact email or phone so runners can reach you.';
    }

    if ($errors) {   // keep the uploaded photos for the next try instead of deleting them
        $_SESSION['evf_pending'][$id] = ['poster' => $newPoster, 'sched' => $newSched, 'route' => $newRoute, 'media' => array_filter($mediaNew)];
        $pend = $_SESSION['evf_pending'][$id];
        $pendMedia = $pend['media'];
        $newPoster = $newSched = $newRoute = null; $mediaNew = [null, null, null, null];
    }
    if (!$errors) {
        try {
            $pdo->beginTransaction();
            // location (already checked: barangay belongs to municipality belongs to province)
            $bid = $place['barangay_id'];

            $when = $v['date_tba'] && !$dt ? ($ev['event_datetime'] ?? date('Y-m-d 00:00:00', strtotime('+3 months'))) : date('Y-m-d H:i:s', $dt);
            if ($v['time_tba'] && $dt) $when = date('Y-m-d 00:00:00', $dt);
            $cols = [
                'marathon_name' => $v['marathon_name'], 'event_type' => $v['event_type'] ?: null, 'tagline' => $v['tagline'] ?: null, 'description' => $v['description'] ?: null,
                'organizer' => $v['organizer'] ?: null, 'contact_email' => $v['contact_email'] ?: null, 'contact_phone' => $v['contact_phone'] ?: null,
                'barangay_id' => $bid, 'venue_name' => $v['venue_name'], 'venue_area' => $place['municipality'] . ', ' . $place['province'], 'start_location' => $v['start_location'] ?: null,
                'event_datetime' => $when, 'date_tba' => $v['date_tba'], 'time_tba' => $v['time_tba'],
                'reg_opens' => $rop ? date('Y-m-d H:i:s', $rop) : null, 'reg_deadline' => $rdl ? date('Y-m-d H:i:s', $rdl) : null,
                'bib_start' => $v['bib_start'], 'shirt_sizes' => $v['shirt_sizes'], 'requirements' => $v['requirements'] ?: null,
                'payment_instructions' => $v['payment_instructions'] ?: null, 'kit_claim_note' => $v['kit_claim_note'] ?: null,
                'singlet_label' => $v['singlet_label'] ?: 'Event singlet', 'shirt_label' => $v['shirt_label'] ?: 'Finisher shirt',
            ];
            $cols += ['facebook_url' => $v['facebook_url'] ?: null, 'register_note' => $v['register_note'] ?: null, 'assembly_note' => $v['assembly_note'] ?: null, 'bag_drop_note' => $v['bag_drop_note'] ?: null,
                      'route_title' => $v['route_title'] ?: null, 'route_km' => $v['route_km'] !== '' ? (float)$v['route_km'] : null, 'resident_label' => $v['resident_label'] ?: null];
            if ($newPoster) $cols['poster_image'] = $newPoster;
            $oldSched = $hasSchedImg ? ($ev['schedule_image'] ?? null) : null;
            if ($hasSchedImg && $newSched) $cols['schedule_image'] = $newSched;
            elseif ($hasSchedImg && $removeSched) $cols['schedule_image'] = null;
            $oldRoute = $hasRouteMap ? ($ev['route_image'] ?? null) : null;
            if ($hasRouteMap) {
                $cols['route_description'] = $v['route_description'] !== '' ? $v['route_description'] : null;
                if ($newRoute) $cols['route_image'] = $newRoute;
                elseif ($removeRoute) $cols['route_image'] = null;
            }

            $newStatus = $ev['status'] ?? 'draft';
            if ($submit && in_array($newStatus, ['draft', 'needs_revision'], true)) { $newStatus = 'pending_review'; $cols['submitted_at'] = date('Y-m-d H:i:s'); }
            $cols['status'] = $newStatus;

            if ($ev) {
                $set = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($cols)));
                $pdo->prepare("UPDATE marathon SET $set WHERE marathon_id = ?")->execute([...array_values($cols), $id]);
            } else {
                $cols['organizer_id'] = $me['user_id'];
                $names = implode(',', array_map(fn($k) => "`$k`", array_keys($cols)));
                $pdo->prepare("INSERT INTO marathon ($names) VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($cols));
                $id = (int)$pdo->lastInsertId();
            }

            // categories: update / insert / delete the ones removed
            $keepIds = []; $savedCat = [];
            foreach ($cats as $c) {
                $vals = [$c['label'], (float)$c['distance_km'], (float)$c['reg_fee'], $c['slots'] === '' ? null : (int)$c['slots'],
                         $c['singlet_mode'], $c['singlet_mode'] === 'optional' ? (float)$c['singlet_fee'] : 0, $c['shirt_mode'], $c['shirt_mode'] === 'optional' ? (float)$c['shirt_fee'] : 0,
                         $c['title'] !== '' ? $c['title'] : $c['label'], $c['tier_label'] !== '' ? $c['tier_label'] : null, $c['summary'] !== '' ? $c['summary'] : null,
                         $c['gun_start'] !== '' ? $c['gun_start'] . ':00' : null, $c['wave_no'] !== '' ? (int)$c['wave_no'] : null, (int)$c['is_popular'],
                         $c['resident_fee'] !== '' ? (float)$c['resident_fee'] : null, $c['regular_fee'] !== '' ? (float)$c['regular_fee'] : null, (int)($c['slots_offline'] === '' ? 0 : $c['slots_offline'])];
                $own = 0;
                if ($c['category_id']) { $q = $pdo->prepare('SELECT COUNT(*) FROM category WHERE category_id = ? AND marathon_id = ?'); $q->execute([$c['category_id'], $id]); $own = (int)$q->fetchColumn(); }
                if ($own) {
                    $pdo->prepare('UPDATE category SET label=?, distance_km=?, reg_fee=?, slots=?, singlet_mode=?, singlet_fee=?, shirt_mode=?, shirt_fee=?, title=?, tier_label=?, summary=?, gun_start=?, wave_no=?, is_popular=?, resident_fee=?, regular_fee=?, slots_offline=? WHERE category_id = ?')->execute([...$vals, $c['category_id']]);
                    $keepIds[] = $savedCat[] = (int)$c['category_id'];
                } else {
                    $pdo->prepare('INSERT INTO category (label, distance_km, reg_fee, slots, singlet_mode, singlet_fee, shirt_mode, shirt_fee, title, tier_label, summary, gun_start, wave_no, is_popular, resident_fee, regular_fee, slots_offline, marathon_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([...$vals, $id]);
                    $keepIds[] = $savedCat[] = (int)$pdo->lastInsertId();
                }
            }
            $in = implode(',', array_map('intval', $keepIds));
            $pdo->exec("DELETE FROM category WHERE marathon_id = $id AND category_id NOT IN ($in)");

            // kit inclusions (same list for every category of the event)
            foreach ($extraInc as $name) {
                $pdo->prepare('INSERT IGNORE INTO inclusion (inclusion_name) VALUES (?)')->execute([$name]);
                $g = $pdo->prepare('SELECT inclusion_id FROM inclusion WHERE inclusion_name = ?'); $g->execute([$name]); $incSel[] = (int)$g->fetchColumn();
            }
            $incSel = array_values(array_unique(array_filter($incSel)));
            $pdo->exec("DELETE ci FROM category_inclusion ci JOIN category c ON c.category_id = ci.category_id WHERE c.marathon_id = $id");
            $ins = $pdo->prepare('INSERT IGNORE INTO category_inclusion (category_id, inclusion_id) VALUES (?,?)');
            foreach ($keepIds as $cid) foreach ($incSel as $iid) $ins->execute([$cid, $iid]);

            // cash prizes per category (1st to 3rd, overall / female / male)
            $pdo->exec("INSERT IGNORE INTO `rank` (rank_place, rank_name) VALUES (1,'1st Place'),(2,'2nd Place'),(3,'3rd Place')");
            $rk = $pdo->query('SELECT rank_place, rank_id FROM `rank`')->fetchAll(PDO::FETCH_KEY_PAIR);
            $pdo->exec("DELETE FROM prize WHERE cash_amount IS NOT NULL AND category_id IN ($in)");
            $pi = $pdo->prepare('INSERT IGNORE INTO prize (category_id, rank_id, division, cash_amount) VALUES (?,?,?,?)');
            foreach ($cats as $ix => $c) foreach ($c['prizes'] as $dv => $list) foreach ($list as $pl => $amt)
                if ($amt !== '' && isset($rk[$pl + 1], $savedCat[$ix])) $pi->execute([$savedCat[$ix], $rk[$pl + 1], $dv, (float)$amt]);

            // event page content blocks
            $pdo->prepare('DELETE FROM marathon_section WHERE marathon_id = ?')->execute([$id]);
            $si = $pdo->prepare('INSERT INTO marathon_section (marathon_id, section_type, title, body, icon, sort_order) VALUES (?,?,?,?,?,?)');
            foreach ($secs as $t => $rowsT) foreach ($rowsT as $n => $r) $si->execute([$id, $t, $r['title'], $r['body'], $r['icon'] !== '' ? $r['icon'] : null, $n + 1]);

            // official posters (max 4)
            $mediaTrash = [];
            $own = $pdo->prepare('SELECT media_id, image_path FROM marathon_media WHERE marathon_id = ?');
            $own->execute([$id]);
            $ownMedia = $own->fetchAll(PDO::FETCH_KEY_PAIR);
            for ($mi = 0; $mi < 4; $mi++) {
                $mid = (int)($mediaId[$mi] ?? 0);
                $cap = $mediaSlots[$mi]['caption'] !== '' ? $mediaSlots[$mi]['caption'] : null;
                if ($mid && isset($ownMedia[$mid])) {
                    if (in_array($mi, $mediaRemove, true) && !$mediaNew[$mi]) {
                        $pdo->prepare('DELETE FROM marathon_media WHERE media_id = ?')->execute([$mid]);
                        $mediaTrash[] = $ownMedia[$mid];
                    } elseif ($mediaNew[$mi]) {
                        $pdo->prepare('UPDATE marathon_media SET image_path = ?, caption = ?, sort_order = ? WHERE media_id = ?')->execute([$mediaNew[$mi], $cap, $mi, $mid]);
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

            audit($ev ? 'event.update' : 'event.create', 'event', $id, $id, ($ev ? 'Edited ' : 'Created ') . $v['marathon_name'] . ($submit ? ' and submitted it for review' : ''));
            if ($submit && ($ev['status'] ?? 'draft') !== 'pending_review') notify_me('event', 'Submitted for review: ' . $v['marathon_name'], 'The Admin will approve it or ask for changes.', $id, 'event_view.php?id=' . $id);
            $pdo->commit();
            if ($submit && ($ev['status'] ?? 'draft') !== 'pending_review') notify_admin_event_submitted($id, ($ev['status'] ?? '') === 'needs_revision');   // bell + Notifications page on the Admin side
            unset($_SESSION['evf_pending'][$id]);
            if ($newPoster && !empty($ev['poster_image'])) delete_upload($ev['poster_image']);
            if ($oldSched && ($newSched || $removeSched)) delete_upload($oldSched);
            if ($oldRoute && ($newRoute || $removeRoute)) delete_upload($oldRoute);
            foreach ($mediaTrash as $mt) delete_upload($mt);
            flash($submit ? 'Submitted for review. You will be notified when the Admin responds.' : ($ev ? 'Changes saved.' : 'Draft saved. Add the finishing touches, then submit it for review.'));
            redirect('event_view.php?id=' . $id);
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['evf_pending'][$id] = ['poster' => $newPoster, 'sched' => $newSched, 'route' => $newRoute, 'media' => array_filter($mediaNew)];   // keep the photos for the next try
            $pend = $_SESSION['evf_pending'][$id]; $pendMedia = $pend['media'];
            $newPoster = $newSched = $newRoute = null; $mediaNew = [null, null, null, null];
            $errors['_'] = $ex instanceof RuntimeException ? $ex->getMessage() : 'Something went wrong while saving. Please try again.';
        }
    }
}

$er  = fn($k) => isset($errors[$k]) && is_string($errors[$k]) ? '<span class="err">' . e($errors[$k]) . '</span>' : '';
$hc  = fn($k) => isset($errors[$k]) ? ' has-err' : '';
$pageTitle = $ev ? 'Edit event' : 'Create event';
$active = 'events';
if ($evProvIds && !$v['province_id']) $v['province_id'] = $evProvIds[0];             // Southern Leyte is pre-selected
$geoProvinces = $evProvIds ? geo_provinces($pdo, array_values(array_unique(array_filter(array_merge($evProvIds, [$keepProvince]))))) : geo_provinces($pdo);
$geoMunis = $v['province_id'] ? geo_municipalities($pdo, (int)$v['province_id']) : [];
$geoBrgys = $v['municipality_id'] ? geo_barangays($pdo, (int)$v['municipality_id']) : [];
$pageJs = ['assets/js/geo.js', 'assets/js/event_form.js'];
include __DIR__ . '/includes/header.php';
$inclSelected = fn($iid) => in_array((int)$iid, $incSel, true);

$iconSel = function (string $name, string $cur) use ($iconChoices) {
    $o = $iconChoices + ($cur !== '' && !isset($iconChoices[$cur]) ? [$cur => $cur] : []);
    $h = '<select name="' . $name . '">';
    foreach ($o as $k => $l) $h .= '<option value="' . e($k) . '"' . ($cur === (string)$k ? ' selected' : '') . '>' . e($l) . '</option>';
    return $h . '</select>';
};
$secRow = function (string $t, array $r, bool $hasIcon) use ($iconSel) {
    echo '<div class="rep-row"><button type="button" class="icon-act rep-rm" aria-label="Remove" title="Remove">' . ico('delete') . '</button><div class="fg">';
    echo '<div class="fld ' . ($hasIcon ? 's6' : 's9') . '"><label>Title</label><input name="sec[' . $t . '][title][]" maxlength="120" value="' . e($r['title']) . '"></div>';
    if ($hasIcon) echo '<div class="fld s3"><label>Icon</label>' . $iconSel('sec[' . $t . '][icon][]', (string)$r['icon']) . '</div>';
    echo '<div class="fld"><label>Details</label><textarea name="sec[' . $t . '][body][]" rows="2" maxlength="500" style="min-height:4rem">' . e($r['body']) . '</textarea></div></div></div>';
};
$secBox = function (string $t, string $title, string $hint, bool $hasIcon, string $addLabel) use ($secs, $secRow) {
    echo '<div class="rep-box" data-rep="' . $t . '"><div class="rep-head"><b>' . e($title) . '</b><span class="hint">' . e($hint) . '</span></div><div class="rep-list">';
    foreach ($secs[$t] as $r) $secRow($t, $r, $hasIcon);
    echo '</div><button type="button" class="btn btn-soft btn-sm rep-add">' . ico('add') . ' ' . e($addLabel) . '</button>';
    echo '<template id="tpl-' . $t . '">'; $secRow($t, ['title' => '', 'body' => '', 'icon' => ''], $hasIcon); echo '</template></div>';
};
$schRow = function (array $r) {
    echo '<div class="rep-row"><button type="button" class="icon-act rep-rm" aria-label="Remove" title="Remove">' . ico('delete') . '</button><div class="fg">';
    echo '<div class="fld s3"><label>Time</label><input type="time" name="sch_time[]" value="' . e($r['time']) . '"></div>';
    echo '<div class="fld s5"><label>Activity</label><input name="sch_title[]" maxlength="120" value="' . e($r['title']) . '" placeholder="Gun start"></div>';
    echo '<div class="fld s2"><label>Tag <span class="opt">(opt.)</span></label><input name="sch_tag[]" maxlength="30" value="' . e($r['tag']) . '" placeholder="5KM"></div>';
    echo '<div class="fld s2"><label>Highlight</label><select name="sch_hl[]"><option value="0">No</option><option value="1"' . ($r['hl'] ? ' selected' : '') . '>Yes</option></select></div>';
    echo '<div class="fld"><label>Details <span class="opt">(optional)</span></label><input name="sch_body[]" maxlength="255" value="' . e($r['body']) . '" placeholder="Zone II Barangay Hall, Sogod."></div></div></div>';
};
$catCard = function (array $c, int $i) use ($catErr) {
    $sel = fn($name, $cur) => '<select name="' . $name . '[]" class="mode">' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '"' . ($cur === $k ? ' selected' : '') . '>' . $l . '</option>', ['none', 'included', 'optional'], ['Not offered', 'Included', 'Optional add-on'])) . '</select>';
    ?>
            <div class="cat-card" data-regs="<?php echo (int)$c['regs']; ?>">
                <input type="hidden" name="cat_id[]" value="<?php echo (int)$c['category_id']; ?>">
                <h3>Category <span class="cat-n"><?php echo $i + 1; ?></span><?php if ($c['regs']): ?> <span class="badge badge-cyan"><?php echo (int)$c['regs']; ?> registered</span><?php endif; ?></h3>
                <button type="button" class="icon-act rm" aria-label="Remove category" title="<?php echo $c['regs'] ? 'Has registrations, cannot remove' : 'Remove category'; ?>"<?php echo $c['regs'] ? ' disabled' : ''; ?>><?php echo ico('delete'); ?></button>
                <div class="fg">
                    <div class="fld s4"><label>Name</label><input name="cat_label[]" maxlength="50" value="<?php echo e($c['label']); ?>" placeholder="5KM"></div>
                    <div class="fld s3"><label>Distance (km)</label><input name="cat_km[]" inputmode="numeric" pattern="[0-9]*" maxlength="3" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?php echo e($c['distance_km']); ?>" placeholder="5"></div>
                    <div class="fld s3"><label>Registration fee (₱)</label><input name="cat_fee[]" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?php echo e($c['reg_fee']); ?>" placeholder="400"></div>
                    <div class="fld s3"><label>Max slots <span class="opt">(blank = unlimited)</span></label><input name="cat_slots[]" inputmode="numeric" value="<?php echo e($c['slots']); ?>" placeholder="100"></div>
                    <div class="fld s3"><label>Singlet</label><?php echo $sel('cat_singlet', $c['singlet_mode']); ?></div>
                    <div class="fld s3"><label>Singlet add-on (₱)</label><input name="cat_singlet_fee[]" class="addon" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?php echo e($c['singlet_fee']); ?>"></div>
                    <div class="fld s3"><label>Finisher / event shirt</label><?php echo $sel('cat_shirt', $c['shirt_mode']); ?></div>
                    <div class="fld s3"><label>Shirt add-on (₱)</label><input name="cat_shirt_fee[]" class="addon" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?php echo e($c['shirt_fee']); ?>"></div>

                    <div class="fld cat-sub"><span class="lbl-t">Shown on the event page</span></div>
                    <div class="fld s4"><label>Card title <span class="opt">(blank = name)</span></label><input name="cat_title[]" maxlength="100" value="<?php echo e($c['title']); ?>" placeholder="5KM Christmas Fun Run"></div>
                    <div class="fld s3"><label>Badge text</label><input name="cat_tier[]" maxlength="40" value="<?php echo e($c['tier_label']); ?>" placeholder="Fun Run"></div>
                    <div class="fld s3"><label>Gun start</label><input type="time" name="cat_gun[]" value="<?php echo e($c['gun_start']); ?>"></div>
                    <div class="fld s2"><label>Wave</label><input name="cat_wave[]" inputmode="numeric" value="<?php echo e($c['wave_no']); ?>" placeholder="1"></div>
                    <div class="fld"><label>Short description <span class="opt">(optional)</span></label><input name="cat_summary[]" maxlength="255" value="<?php echo e($c['summary']); ?>" placeholder="150 slots. Optional December Dash singlet +PHP 300."></div>
                    <div class="fld s3"><label>Resident fee (₱) <span class="opt">(opt.)</span></label><input name="cat_resident_fee[]" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?php echo e($c['resident_fee']); ?>"></div>
                    <div class="fld s3"><label>Regular price (₱) <span class="opt">(crossed out)</span></label><input name="cat_regular_fee[]" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" value="<?php echo e($c['regular_fee']); ?>"></div>
                    <div class="fld s3"><label>Registered offline</label><input name="cat_offline[]" inputmode="numeric" value="<?php echo e($c['slots_offline']); ?>" placeholder="0"></div>
                    <div class="fld s3"><label>Most popular badge</label><select name="cat_popular[]"><option value="0">No</option><option value="1"<?php echo $c['is_popular'] ? ' selected' : ''; ?>>Yes</option></select></div>

                    <div class="fld cat-sub"><span class="lbl-t">Cash prizes <span class="opt">(leave blank if none)</span></span></div>
                    <div class="fld"><div class="pz-grid">
                        <span></span><b>Overall</b><b>Female / Girls</b><b>Male / Boys</b>
                        <?php foreach (['1st place', '2nd place', '3rd place'] as $pl => $pn): ?>
                            <span><?php echo $pn; ?></span>
                            <?php foreach (['overall', 'female', 'male'] as $dv): ?><input name="pz_<?php echo $dv; ?>[]" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="off" oninput="this.value=this.value.replace(/\D/g,'')" placeholder="₱" value="<?php echo e($c['prizes'][$dv][$pl] ?? ''); ?>"><?php endforeach; ?>
                        <?php endforeach; ?>
                    </div></div>
                </div>
                <?php if (!empty($catErr[$i])): ?><p class="err-t" style="margin-top:.6rem"><?php echo e(implode(' ', $catErr[$i])); ?></p><?php endif; ?>
            </div>
    <?php
};
?>
<div class="page-head">
    <div><a class="back-link" href="<?php echo $ev ? 'event_view.php?id=' . $id : 'events.php'; ?>"><?php echo ico('arrow_back'); ?> <?php echo $ev ? 'Back to event' : 'My events'; ?></a>
        <h1 style="margin-top:.4rem"><?php echo $ev ? 'Edit event' : 'Create event'; ?></h1>
        <p><?php echo $ev ? e($ev['marathon_name']) : 'Fill in the details runners need. You can save a draft and come back any time.'; ?></p></div>
    <?php if ($ev) echo event_badge($ev); ?>
</div>

<?php if ($ev && $ev['status'] === 'needs_revision' && $ev['review_note']): ?>
<div class="note-box pink"><?php echo ico('rate_review'); ?><div><b>Admin asked for changes</b><p><?php echo nl2br(e($ev['review_note'])); ?></p></div></div>
<?php endif; ?>
<?php if ($isLive): ?>
<div class="note-box cyan"><?php echo ico('info'); ?><div><b>This event is live</b><p>Changes are visible to runners as soon as you save. Categories that already have registrations cannot be removed, and the first bib number is locked.</p></div></div>
<?php endif; ?>
<?php if (!empty($errors['_']) || !empty($errors['cats_global'])): ?><div class="form-error" role="alert"><?php echo e($errors['_'] ?? $errors['cats_global']); ?></div><?php endif; ?>
<?php if ($errors && empty($errors['_'])): ?><div class="form-error" role="alert">Some fields need your attention. They are marked below.</div><?php endif; ?>

<form method="post" enctype="multipart/form-data" class="form-card" id="eventForm" novalidate>
    <?php echo csrf_field(); ?>
    <input type="hidden" name="id" value="<?php echo $id; ?>">

    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('info'); ?></span><div><h2>Event information</h2><p>The name, story and contact details shown on the event page.</p></div></header>
        <div class="fg">
            <div class="fld s8<?php echo $hc('marathon_name'); ?>"><label for="marathon_name">Event name</label><input id="marathon_name" name="marathon_name" maxlength="150" value="<?php echo e($v['marathon_name']); ?>" placeholder="e.g. Sogod Bay Sunrise 5K 2027"><?php echo $er('marathon_name'); ?></div>
            <div class="fld s4"><label for="event_type">Event type</label><input id="event_type" name="event_type" list="typeList" maxlength="40" value="<?php echo e($v['event_type']); ?>"><datalist id="typeList"><?php foreach ($typeSuggest as $t) echo '<option value="' . e($t) . '">'; ?></datalist></div>
            <div class="fld"><label for="tagline">Tagline <span class="opt">(optional)</span></label><input id="tagline" name="tagline" maxlength="120" value="<?php echo e($v['tagline']); ?>" placeholder="One line that makes people want to run"></div>
            <div class="fld<?php echo $hc('description'); ?>"><label for="description">Description</label><textarea id="description" name="description" rows="5" placeholder="What is the race, who is it for, what makes it special?"><?php echo e($v['description']); ?></textarea><?php echo $er('description'); ?></div>
            <div class="fld"><label>Poster <span class="opt">(JPG, PNG or WebP, up to 3 MB)</span></label>
                <div class="poster-drop">
                    <?php $shownPoster = $pend['poster'] ?? ($ev['poster_image'] ?? ''); if ($shownPoster): ?><img src="<?php echo e(poster_url($shownPoster)); ?>" alt="<?php echo !empty($pend['poster']) ? 'Poster you chose' : 'Current poster'; ?>" id="posterPreview"><?php else: ?><span class="ph" id="posterPh"><?php echo ico('image'); ?></span><img id="posterPreview" alt="" hidden><?php endif; ?>
                    <div><input type="file" name="poster" id="poster" accept="image/jpeg,image/png,image/webp"><p class="hint" style="margin-top:.4rem">A clear portrait poster works best. Runners see it on the event page and in the calendar.<?php echo !empty($pend['poster']) ? ' <b>Your chosen poster is kept. No need to choose it again.</b>' : ''; ?></p></div>
                </div><?php echo $er('poster'); ?></div>
            <div class="fld s6"><label for="organizer">Organizer / organization</label><input id="organizer" name="organizer" maxlength="100" value="<?php echo e($v['organizer']); ?>" placeholder="Shown as the host of the event"></div>
            <div class="fld s3<?php echo $hc('contact_email'); ?>"><label for="contact_email">Contact email</label><input id="contact_email" type="email" name="contact_email" value="<?php echo e($v['contact_email']); ?>"><?php echo $er('contact_email'); ?></div>
            <div class="fld s3"><label for="contact_phone">Contact phone</label><input id="contact_phone" type="tel" name="contact_phone" value="<?php echo e($v['contact_phone']); ?>"></div>
            <div class="fld s6<?php echo $hc('facebook_url'); ?>"><label for="facebook_url">Official Facebook post <span class="opt">(optional)</span></label><input id="facebook_url" type="url" name="facebook_url" maxlength="255" value="<?php echo e($v['facebook_url']); ?>" placeholder="https://www.facebook.com/..."><?php echo $er('facebook_url'); ?></div>
            <div class="fld s6"><label for="register_note">Registration note <span class="opt">(optional)</span></label><input id="register_note" name="register_note" maxlength="500" value="<?php echo e($v['register_note']); ?>" placeholder="e.g. Slot counts include runners already registered through the organizer (as of Nov 17, 2026, 11:00 AM)."></div>
        </div>
    </section>

    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('location_on'); ?></span><div><h2>Location and schedule</h2><p>Where and when the race happens, and when registration is open.</p></div></header>
        <div class="fg">
            <div class="fld s4<?php echo $hc('province_id'); ?>"><label for="province_id">Province</label>
                <select id="province_id" name="province_id" data-geo-level="province" data-geo-group="event" data-geo-url="ajax/geo.php"><?php echo count($geoProvinces) === 1 ? '<option value="' . (int)$geoProvinces[0]['id'] . '" selected>' . e($geoProvinces[0]['name']) . '</option>' : geo_options($geoProvinces, (int)$v['province_id'], 'Choose…'); ?></select><?php echo $er('province_id'); ?></div>
            <div class="fld s4<?php echo $hc('municipality_id'); ?>"><label for="municipality_id">City / Municipality</label>
                <select id="municipality_id" name="municipality_id" data-geo-level="municipality" data-geo-group="event"<?php echo $v['province_id'] ? '' : ' disabled'; ?>><?php echo $v['province_id'] ? geo_options($geoMunis, (int)$v['municipality_id'], 'Choose…') : '<option value="">Choose a province first</option>'; ?></select><?php echo $er('municipality_id'); ?></div>
            <div class="fld s4<?php echo $hc('barangay_id'); ?>"><label for="barangay_id">Barangay</label>
                <select id="barangay_id" name="barangay_id" data-geo-level="barangay" data-geo-group="event"<?php echo $v['municipality_id'] ? '' : ' disabled'; ?>><?php echo $v['municipality_id'] ? geo_options($geoBrgys, (int)$v['barangay_id'], 'Choose…') : '<option value="">Choose a city / municipality first</option>'; ?></select><?php echo $er('barangay_id'); ?></div>
            <div class="fld s6<?php echo $hc('venue_name'); ?>"><label for="venue_name">Venue</label><input id="venue_name" name="venue_name" maxlength="150" value="<?php echo e($v['venue_name']); ?>" placeholder="e.g. Holy Rosary Academy Plaza"><?php echo $er('venue_name'); ?></div>
            <div class="fld s6"><label for="start_location">Start location <span class="opt">(if different)</span></label><input id="start_location" name="start_location" maxlength="150" value="<?php echo e($v['start_location']); ?>"></div>
            <div class="fld s4<?php echo $hc('event_datetime'); ?>"><label for="event_datetime">Event date and time</label><input id="event_datetime" type="datetime-local" name="event_datetime" value="<?php echo e($v['event_datetime']); ?>"<?php echo $ev ? '' : ' data-new-event="1" min="' . date('Y-m-d', strtotime('tomorrow')) . 'T00:00"'; ?>><?php echo $er('event_datetime'); ?>
                <div style="display:grid;gap:.4rem;margin-top:.4rem">
                    <label class="switch"><input type="checkbox" name="date_tba" value="1" id="date_tba"<?php echo $v['date_tba'] ? ' checked' : ''; ?>> Date not announced yet</label>
                    <label class="switch"><input type="checkbox" name="time_tba" id="time_tba" value="1"<?php echo $v['time_tba'] ? ' checked' : ''; ?>> Start time not announced yet</label>
                </div></div>
            <div class="fld s4<?php echo $hc('reg_opens'); ?>"><label for="reg_opens">Registration opens <span class="opt">(optional)</span></label><input id="reg_opens" type="datetime-local" name="reg_opens" value="<?php echo e($v['reg_opens']); ?>"><?php echo $er('reg_opens'); ?></div>
            <div class="fld s4<?php echo $hc('reg_deadline'); ?>"><label for="reg_deadline">Registration deadline</label><input id="reg_deadline" type="datetime-local" name="reg_deadline" value="<?php echo e($v['reg_deadline']); ?>"><?php echo $er('reg_deadline'); ?></div>
        </div>
    </section>

    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('image'); ?></span><div><h2>Official posters</h2><p>Up to 4 photos shown in the “Official posters” section of the event page, for example the main poster, registration rates, slot tracker and prizes.</p></div></header>
        <?php if (!empty($errors['media'])): ?><p class="err-t" style="margin-bottom:.75rem"><?php echo e($errors['media']); ?></p><?php endif; ?>
        <div class="poster-slots">
        <?php foreach ($mediaSlots as $mi => $m): if (!empty($pendMedia[$mi])) $m['path'] = $pendMedia[$mi]; ?>
            <div class="poster-slot">
                <input type="hidden" name="media_id[]" value="<?php echo (int)$m['id']; ?>">
                <div class="poster-slot-img">
                    <span class="ph slot-ph"<?php echo $m['path'] ? ' hidden' : ''; ?>><?php echo ico('add_photo_alternate'); ?></span>
                    <img src="<?php echo $m['path'] ? e(poster_url($m['path'])) : ''; ?>" alt="Poster <?php echo $mi + 1; ?>" class="slot-img"<?php echo $m['path'] ? '' : ' hidden'; ?>>
                    <button type="button" class="slot-x" aria-label="Remove poster <?php echo $mi + 1; ?>" title="Remove this photo"<?php echo $m['path'] ? '' : ' hidden'; ?>>&times;</button>
                </div>
                <label class="slot-lbl">Poster <?php echo $mi + 1; ?></label>
                <input type="file" name="media_file[]" class="slot-file" accept="image/jpeg,image/png,image/webp">
                <input name="media_caption[]" maxlength="150" value="<?php echo e($m['caption']); ?>" placeholder="Caption, e.g. Registration rates">
                <input type="checkbox" name="media_remove[]" value="<?php echo $mi; ?>" class="slot-rm" hidden>
            </div>
        <?php endforeach; ?>
        </div>
        <p class="hint" style="margin-top:.6rem">JPG, PNG or WebP, up to 3 MB each. Choosing a new file replaces that poster.</p>
    </section>

    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('route'); ?></span><div><h2>Race categories</h2><p>One card per distance. Each category has its own fee and slot limit.</p></div></header>
        <?php if (!empty($errors['cats'])): ?><p class="err-t" style="margin-bottom:.75rem">Fix the highlighted categories below.</p><?php endif; ?>
        <div class="cat-list" id="catList">
        <?php foreach ($cats as $i => $c) $catCard($c, $i); ?>
        </div>
        <button type="button" class="btn btn-soft btn-sm" id="addCat" style="margin-top:1rem"><?php echo ico('add'); ?> Add category</button>
    </section>

    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('tune'); ?></span><div><h2>Registration settings</h2><p>Sizes, bib numbering, requirements and how runners should pay.</p></div></header>
        <div class="fg">
            <div class="fld<?php echo $hc('shirt_sizes'); ?>"><span class="lbl-t">Shirt and singlet sizes you will stock</span>
                <div class="checks"><?php $have = array_filter(explode(',', $v['shirt_sizes'])); foreach (['XS', 'S', 'M', 'L', 'XL', 'XXL'] as $s): ?><label class="chk"><input type="checkbox" name="shirt_sizes[]" value="<?php echo $s; ?>"<?php echo in_array($s, $have, true) ? ' checked' : ''; ?>><?php echo $s; ?></label><?php endforeach; ?></div><?php echo $er('shirt_sizes'); ?></div>
            <div class="fld s8"><label for="resident_label">Resident rate label <span class="opt">(only if residents pay less)</span></label><input id="resident_label" name="resident_label" maxlength="60" value="<?php echo e($v['resident_label']); ?>" placeholder="e.g. Himakilo resident"><span class="hint">Then set a resident fee on each category.</span></div>
            <div class="fld s4<?php echo $hc('bib_start'); ?>"><label for="bib_start">First bib number</label><input id="bib_start" name="bib_start" inputmode="numeric" value="<?php echo e($v['bib_start']); ?>"><span class="hint">Bibs are issued in order from this number.</span><?php echo $er('bib_start'); ?></div>
            <div class="fld s8"><label for="requirements">Requirements <span class="opt">(optional)</span></label><textarea id="requirements" name="requirements" rows="3" placeholder="e.g. Minimum age 12. Bring a valid ID when claiming your kit."><?php echo e($v['requirements']); ?></textarea></div>
            <div class="fld"><label for="payment_instructions">Payment instructions <span class="opt">(optional)</span></label><textarea id="payment_instructions" name="payment_instructions" rows="3" placeholder="Runners pay through GCash inside Runya. Add anything else they should know."><?php echo e($v['payment_instructions']); ?></textarea></div>
        </div>
    </section>

    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('inventory_2'); ?></span><div><h2>Kit information</h2><p>What every runner receives, and how they claim it.</p></div></header>
        <div class="fg">
            <div class="fld"><span class="lbl-t">Inclusions</span>
                <div class="checks"><?php foreach ($allInc as $i): ?><label class="chk"><input type="checkbox" name="inc[]" value="<?php echo (int)$i['inclusion_id']; ?>"<?php echo $inclSelected($i['inclusion_id']) ? ' checked' : ''; ?>><?php echo e($i['inclusion_name']); ?></label><?php endforeach; ?></div></div>
            <div class="fld"><label for="inc_other">Other inclusions <span class="opt">(one per line)</span></label><textarea id="inc_other" name="inc_other" rows="2" placeholder="e.g. Free photo download"><?php echo e($incOther); ?></textarea></div>
            <div class="fld s6"><label for="singlet_label">Singlet name</label><input id="singlet_label" name="singlet_label" maxlength="60" value="<?php echo e($v['singlet_label']); ?>"></div>
            <div class="fld s6"><label for="shirt_label">Shirt name</label><input id="shirt_label" name="shirt_label" maxlength="60" value="<?php echo e($v['shirt_label']); ?>"></div>
            <div class="fld"><label for="kit_claim_note">Kit claiming details <span class="opt">(optional)</span></label><input id="kit_claim_note" name="kit_claim_note" maxlength="255" value="<?php echo e($v['kit_claim_note']); ?>" placeholder="e.g. Saturday, 2–6 PM at the barangay hall. Bring your bib QR and a valid ID."></div>
        </div>
    </section>

    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('redeem'); ?></span><div><h2>Race kit entitlements</h2><p>The “Official entitlements” cards, for example the finisher medal or the optional singlet.</p></div></header>
        <?php $secBox('entitlement', 'Entitlements', 'Shown under Race Kit Entitlements.', true, 'Add entitlement'); ?>
    </section>

    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('schedule'); ?></span><div><h2>Schedule of activities</h2><p>The race-day flow runners see, plus an optional photo of the programme.</p></div></header>
        <?php if (!empty($errors['sched'])): ?><p class="err-t" style="margin-bottom:.75rem"><?php echo e($errors['sched']); ?></p><?php endif; ?>
        <div class="rep-box" data-rep="sch"><div class="rep-list"><?php foreach ($sched as $r) $schRow($r); ?></div>
            <button type="button" class="btn btn-soft btn-sm rep-add"><?php echo ico('add'); ?> Add activity</button>
            <template id="tpl-sch"><?php $schRow(['time' => '', 'title' => '', 'body' => '', 'tag' => '', 'hl' => 0]); ?></template></div>
        <div class="fg" style="margin-top:1.1rem">
            <div class="fld s6"><label for="assembly_note">Start-time caption <span class="opt">(optional)</span></label><input id="assembly_note" name="assembly_note" maxlength="120" value="<?php echo e($v['assembly_note']); ?>" placeholder="e.g. Assembly at 4:15 AM sharp"></div>
            <div class="fld s6"><label for="bag_drop_note">Bag drop reminder <span class="opt">(optional)</span></label><input id="bag_drop_note" name="bag_drop_note" maxlength="255" value="<?php echo e($v['bag_drop_note']); ?>"></div>
            <?php if ($hasSchedImg): $sImg = $pend['sched'] ?? ($ev['schedule_image'] ?? null); ?>
            <div class="fld<?php echo $hc('schedule_image'); ?>"><label>Schedule photo <span class="opt">(optional, 1 image, JPG, PNG or WebP, up to 3 MB)</span></label>
                <div class="poster-drop">
                    <?php if ($sImg): ?><img src="<?php echo e(poster_url($sImg)); ?>" alt="Current schedule photo" id="schedPreview"><?php else: ?><span class="ph" id="schedPh"><?php echo ico('image'); ?></span><img id="schedPreview" alt="" hidden><?php endif; ?>
                    <div><input type="file" name="schedule_image" id="schedule_image" accept="image/jpeg,image/png,image/webp">
                        <p class="hint" style="margin-top:.4rem">Shown with the schedule on the event page. Uploading a new photo replaces the old one.</p>
                        <?php if ($sImg): ?><label class="switch" style="margin-top:.4rem"><input type="checkbox" name="remove_schedule_image" value="1"> Remove current photo</label><?php endif; ?></div>
                </div><?php echo $er('schedule_image'); ?></div>
            <?php endif; ?>
        </div>
    </section>

    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('emoji_events'); ?></span><div><h2>Highlights and special awards</h2><p>“Why you can’t miss this stride” cards and the special awards banner.</p></div></header>
        <?php if (!empty($errors['secs'])): ?><p class="err-t" style="margin-bottom:.75rem"><?php echo e($errors['secs']); ?></p><?php endif; ?>
        <?php $secBox('highlight', 'Highlights', 'Three cards work best, for example “Three distances”.', true, 'Add highlight'); ?>
        <?php $secBox('award', 'Special awards', 'Title is the award, details say who wins it.', false, 'Add award'); ?>
    </section>

    <section class="fieldset">
        <header><span class="icon-chip"><?php echo ico('route'); ?></span><div><h2>Route, aid stations and safety</h2><p>Optional. Leave empty and the sections stay hidden on the event page.</p></div></header>
        <?php if ($hasRouteMap): $rImg = $pend['route'] ?? ($ev['route_image'] ?? null); ?>
        <div class="fg" style="margin-bottom:1rem">
            <div class="fld<?php echo $hc('route_image'); ?>"><label>Course map photo <span class="opt">(optional, 1 image, JPG, PNG or WebP, up to 3 MB)</span></label>
                <div class="poster-drop">
                    <?php if ($rImg): ?><img src="<?php echo e(poster_url($rImg)); ?>" alt="Current course map" id="routePreview"><?php else: ?><span class="ph" id="routePh"><?php echo ico('image'); ?></span><img id="routePreview" alt="" hidden><?php endif; ?>
                    <div><input type="file" name="route_image" id="route_image" accept="image/jpeg,image/png,image/webp">
                        <p class="hint" style="margin-top:.4rem">Shown on the event page in place of the sample route drawing. Uploading a new photo replaces the old one.</p>
                        <?php if ($rImg): ?><label class="switch" style="margin-top:.4rem"><input type="checkbox" name="remove_route_image" value="1"> Remove current photo</label><?php endif; ?></div>
                </div><?php echo $er('route_image'); ?></div>
            <div class="fld"><label for="route_description">Course map description <span class="opt">(optional)</span></label><textarea id="route_description" name="route_description" rows="3" maxlength="1000" placeholder="e.g. Start and finish at the barangay hall. 2.5 km out to the turnaround, then 2.5 km back."><?php echo e($v['route_description']); ?></textarea></div>
        </div>
        <?php endif; ?>
        <div class="fg" style="margin-bottom:1rem">
            <div class="fld s8"><label for="route_title">Route name</label><input id="route_title" name="route_title" maxlength="120" value="<?php echo e($v['route_title']); ?>"></div>
            <div class="fld s4<?php echo $hc('route_km'); ?>"><label for="route_km">Course length (km)</label><input id="route_km" name="route_km" inputmode="decimal" value="<?php echo e($v['route_km']); ?>"><?php echo $er('route_km'); ?></div>
        </div>
        <?php $secBox('aid', 'Aid stations', 'Water, medical and other stops along the course.', true, 'Add aid station'); ?>
        <?php $secBox('policy', 'Safety and race rules', 'Cut-off times, safety, security and policies.', false, 'Add rule'); ?>
    </section>

    <div class="form-bar">
        <a class="btn btn-ghost" href="<?php echo $ev ? 'event_view.php?id=' . $id : 'events.php'; ?>">Cancel</a>
        <div class="grp">
            <?php if ($isLive): ?>
                <button class="btn btn-pink" type="submit" name="action" value="save">Save changes</button>
            <?php else: ?>
                <button class="btn btn-ghost" type="submit" name="action" value="save">Save draft</button>
                <button class="btn btn-pink" type="submit" name="action" value="submit"><?php echo ico('send'); ?> Save and submit for review</button>
            <?php endif; ?>
        </div>
    </div>
</form>

<template id="catTpl"><?php $catCard($blankCat, 0); ?></template>
<?php include __DIR__ . '/includes/footer.php'; ?>