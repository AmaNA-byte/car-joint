<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// Health check for Render and for the keep-awake pinger: a tiny page that also touches the database.
require_once __DIR__ . '/config/database.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$ok = (bool)(new Database())->getConnection()->query('SELECT 1')->fetchColumn();
echo json_encode(['ok' => $ok]);
