<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (!empty($_SESSION['admin_id'])) audit('logout', 'auth', 'Signed out');
$_SESSION = [];
session_destroy();
header('Location: login.php');