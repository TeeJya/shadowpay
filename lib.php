<?php
function read_json($file, $default = []) {
    if (!file_exists($file)) return $default;
    return json_decode(file_get_contents($file), true) ?: $default;
}

function write_json($file, $data) {
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));
}

function save_reference_mapping($provider_reference, $user_id) {
    $file = __DIR__ . '/reference_map.json';
    $map = file_exists($file) ? json_decode(file_get_contents($file), true) : [];
    $map[$provider_reference] = $user_id;
    file_put_contents($file, json_encode($map));
}

function get_user_id_by_reference($provider_reference) {
    $file = __DIR__ . '/reference_map.json';
    if (!file_exists($file)) return null;
    $map = json_decode(file_get_contents($file), true);
    return $map[$provider_reference] ?? null;
}

function merchant_log($merchant_id, $action, $request, $response = null) {
    $logDir = __DIR__ . "/logs/merchants/$merchant_id";
    if (!is_dir($logDir)) {
        mkdir($logDir, 0777, true);
    }

    $file = $logDir . '/' . date('Y-m-d') . '.log';
    $entry = "[" . date('Y-m-d H:i:s') . "] " .
             "Action: $action\n" .
             "Request: " . (is_string($request) ? $request : json_encode($request)) . "\n";

    if ($response !== null) {
        $entry .= "Response: " . (is_string($response) ? $response : json_encode($response)) . "\n";
    }

    $entry .= str_repeat("-", 50) . "\n";

    file_put_contents($file, $entry, FILE_APPEND);
}
