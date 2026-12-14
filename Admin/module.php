<?php
// Old bookmarks like module.php?m=announcements now forward to the real page.
require_once __DIR__ . '/includes/bootstrap.php';
foreach (nav_groups() as $items) foreach ($items as [$key, , , $href]) {
    if (($_GET['m'] ?? '') === $key) { header('Location: ' . $href); exit; }
}
header('Location: index.php');