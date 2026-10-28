<?php
/**
 * Storage adapters: which one owns a file. A file nobody (or more than one adapter) claims is not written.
 */

if (!defined('ABSPATH')) exit;

/**
 * The adapters in order of precedence. A later adapter is consulted only if no earlier one claims the file.
 * Extensions add adapters with the `wpbr_storage_adapters` filter; the local adapter is always present.
 *
 * @return WPBR_Storage_Adapter[]
 */
function wpbr_storage_adapters() {
    $adapters = array(new WPBR_Local_Filesystem_Adapter());
    $filtered = apply_filters('wpbr_storage_adapters', $adapters);
    $clean    = array();
    foreach ((array) $filtered as $adapter) {
        if ($adapter instanceof WPBR_Storage_Adapter) {
            $clean[] = $adapter;
        }
    }
    return $clean ? $clean : $adapters;
}

/**
 * The single adapter that owns $ref, or null when none does (the caller must not write).
 * More than one claimant is a configuration fault and is treated as none: a file is never written by a guess.
 *
 * @return WPBR_Storage_Adapter|null
 */
function wpbr_storage_adapter_for($ref) {
    $claimants = array();
    foreach (wpbr_storage_adapters() as $adapter) {
        if ($adapter->claims($ref)) {
            $claimants[] = $adapter;
        }
    }
    return count($claimants) === 1 ? $claimants[0] : null;
}
