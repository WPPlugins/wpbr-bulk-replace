<?php
/**
 * Storage adapter contract: a classified fact from one adapter call.
 */

if (!defined('ABSPATH')) exit;

/** A classified fact from one adapter call. */
final class WPBR_Storage_Result {
    const OK                  = 'ok';
    const NOT_FOUND           = 'not_found';
    const PRECONDITION_FAILED = 'precondition_failed';
    const DENIED              = 'denied';
    const UNAVAILABLE         = 'unavailable';
    const UNKNOWN_OUTCOME     = 'unknown_outcome';
    const CORRUPT             = 'corrupt';
    const UNSUPPORTED         = 'unsupported';

    public $status;
    /** @var WPBR_Storage_Fingerprint|null */
    public $fingerprint;
    /** The engine's historical stage word for this fact (written, busy, temp_failed, ...), kept so outcome mapping does not move. */
    public $stage;
    /** What a read-back saw when it did not match what was written ('' otherwise): the restore is guarded by it. */
    public $observed = '';

    public function __construct($status, $stage = '', $fingerprint = null) {
        $this->status      = $status;
        $this->stage       = (string) $stage;
        $this->fingerprint = $fingerprint;
    }

    public static function statuses() {
        return array(self::OK, self::NOT_FOUND, self::PRECONDITION_FAILED, self::DENIED, self::UNAVAILABLE, self::UNKNOWN_OUTCOME, self::CORRUPT, self::UNSUPPORTED);
    }

    public function is_ok() {
        return $this->status === self::OK;
    }

    /** The array shape the engine's outcome mapping reads. */
    public function to_stage_array() {
        return $this->observed !== '' ? array('stage' => $this->stage, 'observed' => $this->observed) : array('stage' => $this->stage);
    }
}
