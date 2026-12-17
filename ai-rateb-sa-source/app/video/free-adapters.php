<?php
declare(strict_types=1);

/**
 * Compatibility shim — legacy multi-provider free-adapters removed.
 * Prefer requiring provider.php or runware-video-adapter.php directly.
 */
if (!class_exists('RunwareVideoProvider', false)) {
    if (!interface_exists('RatebVideoProvider', false)) {
        require_once __DIR__ . '/provider.php';
    } else {
        require_once __DIR__ . '/runware-video-adapter.php';
    }
}
