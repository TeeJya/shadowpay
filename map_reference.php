<?php
require_once __DIR__ . '/lib.php';

// Usage: php map_reference.php <provider_reference> <user_id>
if ($argc !== 3) {
    echo "Usage: php map_reference.php <provider_reference> <user_id>\n";
    exit(1);
}
save_reference_mapping($argv[1], $argv[2]);
echo "Mapped $argv[1] to $argv[2]\n";