<?php
/**
 * Storage adapter contract: the fingerprint of a file at one moment.
 */

if (!defined('ABSPATH')) exit;

/** What a file is, at one moment, as the adapter could observe it. */
final class WPBR_Storage_Fingerprint {
    public $sha256;
    public $size;
    public $identity;
    public $mtime;
    public $source;

    public function __construct($sha256, $size, $identity = '', $mtime = null, $source = 'local') {
        $this->sha256   = (string) $sha256;
        $this->size     = $size === null ? null : (int) $size;
        $this->identity = (string) $identity;
        $this->mtime    = $mtime === null ? null : (int) $mtime;
        $this->source   = (string) $source;
    }

    /** Same bytes? An empty hash is an unknown, never a match. */
    public function same_bytes_as(WPBR_Storage_Fingerprint $other) {
        return $this->sha256 !== '' && $this->sha256 === $other->sha256;
    }
}
