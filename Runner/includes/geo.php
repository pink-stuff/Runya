<?php
/**
 * Philippine locations: province > city/municipality > barangay.
 * One small library shared by the Runner, Organizer and Admin portals (the Organizer and Admin require this file).
 * Nothing here needs a session or a login; the portals decide who may call it.
 *
 * Data comes from the province / municipality / barangay tables, filled by db/seed_psgc_philippines.sql.
 */

/** The only province where events can be created on Runya (a Southern Leyte fun run hub). Runners can live anywhere. */
if (!defined('GEO_EVENT_PROVINCE')) define('GEO_EVENT_PROVINCE', 'Southern Leyte');

/** Ids of the province(s) named GEO_EVENT_PROVINCE; an empty array when the PSGC seed has not been loaded. @return int[] */
function geo_event_province_ids(PDO $pdo): array
{
    $st = $pdo->prepare('SELECT province_id FROM province WHERE province_name = ? ORDER BY province_id');
    $st->execute([GEO_EVENT_PROVINCE]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * @param int[]|null $onlyIds  null = every province (Runner side); a list = only those provinces (Organizer event form)
 * @return array<int,array{id:int,name:string}>
 */
function geo_provinces(PDO $pdo, ?array $onlyIds = null): array
{
    if ($onlyIds !== null) {
        if (!$onlyIds) return [];
        $in = implode(',', array_map('intval', $onlyIds));
        return geo_rows($pdo->query("SELECT province_id AS id, province_name AS name FROM province WHERE province_id IN ($in) ORDER BY province_name"));
    }
    return geo_rows($pdo->query('SELECT province_id AS id, province_name AS name FROM province ORDER BY province_name'));
}

/** @return array<int,array{id:int,name:string}> */
function geo_municipalities(PDO $pdo, int $provinceId): array
{
    $st = $pdo->prepare('SELECT municipality_id AS id, municipality_name AS name FROM municipality WHERE province_id = ? ORDER BY municipality_name');
    $st->execute([$provinceId]);
    return geo_rows($st);
}

/** @return array<int,array{id:int,name:string}> */
function geo_barangays(PDO $pdo, int $municipalityId): array
{
    $st = $pdo->prepare('SELECT barangay_id AS id, barangay_name AS name FROM barangay WHERE municipality_id = ? ORDER BY barangay_name');
    $st->execute([$municipalityId]);
    return geo_rows($st);
}

function geo_rows(PDOStatement $st): array
{
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name']], $st->fetchAll());
}

/**
 * Checks that the barangay really belongs to the municipality and the municipality to the province
 * (so a tampered form cannot save "Sogod, Cebu"). Returns the three names, or null when the combination is wrong.
 *
 * @return array{province:string,municipality:string,barangay:string,province_id:int,municipality_id:int,barangay_id:int}|null
 */
function geo_resolve(PDO $pdo, int $provinceId, int $municipalityId, int $barangayId): ?array
{
    if ($provinceId < 1 || $municipalityId < 1 || $barangayId < 1) return null;
    $st = $pdo->prepare(
        'SELECT pv.province_name, mu.municipality_name, b.barangay_name
           FROM barangay b
           JOIN municipality mu ON mu.municipality_id = b.municipality_id
           JOIN province pv     ON pv.province_id     = mu.province_id
          WHERE b.barangay_id = ? AND mu.municipality_id = ? AND pv.province_id = ?'
    );
    $st->execute([$barangayId, $municipalityId, $provinceId]);
    $r = $st->fetch();
    if (!$r) return null;
    return ['province' => $r['province_name'], 'municipality' => $r['municipality_name'], 'barangay' => $r['barangay_name'],
            'province_id' => $provinceId, 'municipality_id' => $municipalityId, 'barangay_id' => $barangayId];
}

/** Province / municipality / barangay ids for a barangay id (used to pre-fill the three dropdowns). */
function geo_ids_for_barangay(PDO $pdo, int $barangayId): array
{
    $st = $pdo->prepare('SELECT mu.province_id, b.municipality_id, b.barangay_id FROM barangay b JOIN municipality mu ON mu.municipality_id = b.municipality_id WHERE b.barangay_id = ?');
    $st->execute([$barangayId]);
    $r = $st->fetch();
    return $r ? ['province_id' => (int)$r['province_id'], 'municipality_id' => (int)$r['municipality_id'], 'barangay_id' => (int)$r['barangay_id']]
              : ['province_id' => 0, 'municipality_id' => 0, 'barangay_id' => 0];
}

/** <option> tags for a list from the functions above. */
function geo_options(array $rows, int $selected, string $placeholder): string
{
    $h = '<option value="">' . htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8') . '</option>';
    foreach ($rows as $r) {
        $h .= '<option value="' . (int)$r['id'] . '"' . ((int)$r['id'] === $selected ? ' selected' : '') . '>' . htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') . '</option>';
    }
    return $h;
}

/**
 * JSON endpoint body used by ajax/geo.php in each portal.
 *   GET ?level=municipalities&parent=<province_id>
 *   GET ?level=barangays&parent=<municipality_id>
 */
function geo_serve(PDO $pdo, ?array $allowedProvinceIds = null): void
{
    $level  = (string)($_GET['level'] ?? '');
    $parent = (int)($_GET['parent'] ?? 0);
    header('Content-Type: application/json; charset=utf-8');
    if ($parent < 1 || !in_array($level, ['municipalities', 'barangays'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Bad request.']);
        return;
    }
    try {
        if ($allowedProvinceIds !== null) {            // the Organizer form only lists the allowed province(s)
            if ($level === 'municipalities') {
                $ok = in_array($parent, $allowedProvinceIds, true);
            } else {
                $st = $pdo->prepare('SELECT province_id FROM municipality WHERE municipality_id = ?');
                $st->execute([$parent]);
                $ok = in_array((int)$st->fetchColumn(), $allowedProvinceIds, true);
            }
            if (!$ok) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Events can only be held in ' . GEO_EVENT_PROVINCE . '.']);
                return;
            }
        }
        $items = $level === 'municipalities' ? geo_municipalities($pdo, $parent) : geo_barangays($pdo, $parent);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Could not load the list.']);
        return;
    }
    header('Cache-Control: private, max-age=3600');   // the lists only change when the PSGC seed is re-run
    echo json_encode(['success' => true, 'items' => $items], JSON_UNESCAPED_UNICODE);
}