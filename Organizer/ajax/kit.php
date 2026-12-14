<?php
require_once __DIR__ . '/../includes/bootstrap.php';
$me = current_org();
if (!$me) json_out(['success' => false, 'message' => 'Please log in again.'], 401);
require_post_json();
$pdo = getDbConnection();

$do = (string)($_POST['do'] ?? '');

function kit_row(PDO $pdo, int $regId): ?array
{
    $st = $pdo->prepare(
        'SELECT r.registration_id, r.order_ref, r.bib_number, r.status, r.kit_status, r.kit_claimed_at, r.kit_method, r.singlet_size, r.shirt_size, r.bib_generated_at, r.marathon_id, r.category_id,
                u.first_name, u.last_name, m.marathon_name, c.label AS cat, uc.first_name AS claimer,
                m.event_datetime, (m.date_tba = 1 OR DATE(m.event_datetime) >= CURDATE()) AS claim_open
           FROM registration r JOIN user u ON u.user_id = r.user_id JOIN marathon m ON m.marathon_id = r.marathon_id JOIN category c ON c.category_id = r.category_id
           LEFT JOIN user uc ON uc.user_id = r.kit_claimed_by
          WHERE r.registration_id = ? AND ' . scope('m') . ' AND ' . approved_clause('m')
    );
    $st->execute([$regId]);
    $r = $st->fetch();
    if (!$r) return null;
    $inc = $pdo->prepare('SELECT i.inclusion_name FROM category_inclusion ci JOIN inclusion i ON i.inclusion_id = ci.inclusion_id WHERE ci.category_id = ? ORDER BY i.inclusion_name');
    $inc->execute([$r['category_id']]);
    return [
        'id' => (int)$r['registration_id'], 'marathon_id' => (int)$r['marathon_id'], 'ref' => $r['order_ref'], 'bib' => $r['bib_number'], 'name' => $r['first_name'] . ' ' . $r['last_name'],
        'event' => $r['marathon_name'], 'cat' => $r['cat'], 'singlet' => $r['singlet_size'], 'shirt' => $r['shirt_size'], 'method' => $r['kit_method'] ?: 'onsite',
        'eligible' => $r['status'] === 'confirmed', 'status' => $r['status'], 'claimed' => $r['kit_status'] === 'claimed',
        'claimed_at' => $r['kit_claimed_at'] ? date('M j, g:i A', strtotime($r['kit_claimed_at'])) : null, 'claimer' => $r['claimer'],
        'claim_open' => (bool)$r['claim_open'], 'event_date' => date('M j, Y', strtotime($r['event_datetime'])),
        'bib_ready' => (bool)$r['bib_generated_at'], 'inclusions' => $inc->fetchAll(PDO::FETCH_COLUMN),
    ];
}

if ($do === 'lookup') {
    $q = trim((string)($_POST['q'] ?? ''));
    $ev = (int)($_POST['event'] ?? 0);
    if ($q === '') json_out(['success' => false, 'message' => 'Enter a name, bib number or registration ID.']);
    $evSql = $ev && in_array($ev, my_approved_event_ids(), true) ? ' AND m.marathon_id = ' . $ev : '';

    // live search: name anywhere, registration ID / bib number from the start (so typing "1" finds bib 1001)
    $esc = addcslashes($q, '%_\\');
    $where = '(r.order_ref LIKE ? OR CONCAT(u.first_name, " ", u.last_name) LIKE ?';
    $args = ["$esc%", "%$esc%"];
    if (ctype_digit($q)) { $where .= ' OR CAST(r.bib_number AS CHAR) LIKE ?'; $args[] = "$esc%"; }
    $where .= ')';
    $st = $pdo->prepare('SELECT r.registration_id FROM registration r JOIN marathon m ON m.marathon_id = r.marathon_id JOIN user u ON u.user_id = r.user_id WHERE ' . scope('m') . ' AND ' . approved_clause('m') . $evSql . " AND $where AND r.status <> 'cancelled' ORDER BY r.status = 'confirmed' DESC, r.bib_number LIMIT 8");
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) if ($row = kit_row($pdo, (int)$rid)) $out[] = $row;
    json_out(['success' => true, 'results' => $out]);
}

if ($do === 'claim') {
    $rid = (int)($_POST['id'] ?? 0);
    $row = kit_row($pdo, $rid);
    if (!$row) json_out(['success' => false, 'message' => 'That registration is not available. Its event must be published and approved by Runya Admin.'], 404);
    if (!$row['eligible']) json_out(['success' => false, 'message' => 'Not eligible: this registration is not confirmed and paid.']);
    // kits can be marked claimed only up to the fun run's date (the time of day is ignored); after that day, claiming is closed
    if (!$row['claimed'] && !$row['claim_open']) json_out(['success' => false, 'message' => 'Kit claiming is closed. Kits can only be marked as claimed until the event date (' . $row['event_date'] . ').', 'row' => $row]);
    // atomic: only one staff member can win this update, so a kit can never be claimed twice
    $u = $pdo->prepare('UPDATE registration SET kit_status = "claimed", kit_claimed_at = NOW(), kit_claimed_by = ? WHERE registration_id = ? AND kit_status = "unclaimed" AND status = "confirmed"');
    $u->execute([$me['user_id'], $rid]);
    if ($u->rowCount() !== 1) {
        $row = kit_row($pdo, $rid);
        json_out(['success' => false, 'message' => 'This kit was already claimed' . ($row['claimed_at'] ? ' on ' . $row['claimed_at'] : '') . '.', 'row' => $row]);
    }
    audit('kit.claim', 'registration', $rid, (int)$row['marathon_id'], 'Kit claimed: ' . $row['name'] . ' (bib ' . $row['bib'] . ')');
    json_out(['success' => true, 'message' => 'Kit marked as claimed.', 'row' => kit_row($pdo, $rid)]);
}

if ($do === 'undo') {
    $rid = (int)($_POST['id'] ?? 0);
    $reason = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 250);
    $row = kit_row($pdo, $rid);
    if (!$row) json_out(['success' => false, 'message' => 'That registration is not available. Its event must be published and approved by Runya Admin.'], 404);
    if (!$row['claimed']) json_out(['success' => false, 'message' => 'This kit is not marked as claimed.']);
    // a claim is locked once the fun run's date has passed (time of day ignored)
    if (!$row['claim_open']) json_out(['success' => false, 'message' => 'This claim is locked. Kits can only be changed until the event date (' . $row['event_date'] . ').', 'row' => $row]);
    if ($reason === '') $reason = 'Marked as unclaimed by organizer';   // no reason is asked for; the change is still written to the audit log
    $pdo->prepare('UPDATE registration SET kit_status = "unclaimed", kit_claimed_at = NULL, kit_claimed_by = NULL WHERE registration_id = ?')->execute([$rid]);
    $mid = $pdo->prepare('SELECT marathon_id FROM registration WHERE registration_id = ?'); $mid->execute([$rid]);
    audit('kit.undo', 'registration', $rid, (int)$mid->fetchColumn(), 'Claim reversed for ' . $row['name'] . ' (bib ' . $row['bib'] . '). Reason: ' . $reason);
    json_out(['success' => true, 'message' => 'Claim reversed and logged.', 'row' => kit_row($pdo, $rid)]);
}

json_out(['success' => false, 'message' => 'Unknown action.'], 400);