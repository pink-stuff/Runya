<?php
// Cascading address lists for the registration form (municipalities of a province, barangays of a municipality).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/geo.php';
if (!is_logged_in()) json_out(['success' => false, 'message' => 'Please log in again.'], 401);
geo_serve(getDbConnection());
