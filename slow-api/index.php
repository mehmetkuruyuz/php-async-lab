<?php
// Dış servis taklidi: ?ms= kadar bekleyip küçük bir JSON döner.
$ms = max(0, min(10_000, (int) ($_GET['ms'] ?? 200)));
usleep($ms * 1000);

header('Content-Type: application/json');
echo json_encode([
    'id' => $_GET['id'] ?? null,
    'waited_ms' => $ms,
    'served_at' => date('H:i:s.v'),
]);
