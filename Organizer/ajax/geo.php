<?php
// Cascading location lists for the event form (municipalities of a province, barangays of a municipality).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../../Runner/includes/geo.php';
if (!current_org()) json_out(['success' => false, 'message' => 'Please log in again.'], 401);
$pdo = getDbConnection();
$only = geo_event_province_ids($pdo);
geo_serve($pdo, $only ?: null);   // events are held in Southern Leyte only (unrestricted if the PSGC seed was not loaded)