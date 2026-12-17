<?php
// Calls include/api.php like the WebGUI does: php call.php <action> '<json payload>'
// METHOD=GET in the environment simulates a non-POST request.
$_SERVER['REQUEST_METHOD'] = getenv('METHOD') ?: 'POST';
$_POST = ['action' => $argv[1] ?? '', 'payload' => $argv[2] ?? '{}', 'csrf_token' => 'test'];
require PLK_PLUGIN . '/include/api.php';
