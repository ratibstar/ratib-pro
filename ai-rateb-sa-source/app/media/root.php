<?php
declare(strict_types=1);

/**
 * Canonical media root (outside the web root). The only definition of MEDIA_ROOT; anything
 * that needs it, including the campaign capacity snapshot, loads this file directly so the
 * value never depends on include order.
 */
if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', '/home/admin/.campaign-media');
}
