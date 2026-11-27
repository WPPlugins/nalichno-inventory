<?php
// Deliberately retain local inventory, locations, receipts, options and audit history.
// Removal of warehouse data requires a separate reviewed export/deletion workflow.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
