<?php
/**
 * Storage adapter contract: capabilities (ADR storage-adapter-transaction, revision 2).
 */

if (!defined('ABSPATH')) exit;

/**
 * What an adapter can honestly promise. Every field is declared by the adapter; none has a default that grants
 * a guarantee, so a new adapter cannot inherit another's claim.
 */
final class WPBR_Storage_Capabilities {
    const EXCLUSION_NONE        = 'none';
    const EXCLUSION_LOCAL       = 'local-lock-and-atomic-rename';
    const EXCLUSION_CONDITIONAL = 'provider-conditional-write';   // Mode P
    const EXCLUSION_CONTRACT    = 'exclusive-writer-contract';    // Mode X

    /** @var array<string,mixed> */
    private $facts;

    public function __construct(array $facts) {
        $this->facts = array_merge(array(
            'conditional_write' => false,
            'atomic_replace'    => false,
            'content_hash'      => false,
            'exclusion'         => self::EXCLUSION_NONE,
            'remote'            => false,
        ), $facts);
    }

    public function get($key) {
        return isset($this->facts[$key]) ? $this->facts[$key] : null;
    }

    /** May the engine overwrite an existing original through this adapter at all? */
    public function can_overwrite() {
        return in_array($this->facts['exclusion'], array(self::EXCLUSION_LOCAL, self::EXCLUSION_CONDITIONAL, self::EXCLUSION_CONTRACT), true);
    }

    public function to_array() {
        return $this->facts;
    }
}
