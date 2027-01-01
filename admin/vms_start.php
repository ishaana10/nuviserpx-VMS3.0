<?php
/** Start-up authentication with FRCS V-SDC, asked for once by the first page of a sign-in. */
require_once(__DIR__ . '/../config.php');

header('Content-Type: application/json');
header('Cache-Control: no-store');
if (!$_settings->userdata('id') || !\App\Support\Features::vms()) {
    http_response_code($_settings->userdata('id') ? 404 : 401);
    echo json_encode(['ok' => true, 'message' => '']);
    exit;
}
$out = (new \App\Services\FiscalisationService($conn))->startupCheck((int)$_settings->active_tenant_id(), $_SESSION);
echo json_encode(['ok' => $out['ok'], 'message' => $out['message']]);
