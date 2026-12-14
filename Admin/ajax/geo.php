<?php
// Cascading location lists for the Admin "Create event" form.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../../Runner/includes/geo.php';
if (!current_admin()) { http_response_code(401); header('Content-Type: application/json'); echo json_encode(['success' => false, 'message' => 'Please log in again.']); exit; }
geo_serve(getDbConnection());
