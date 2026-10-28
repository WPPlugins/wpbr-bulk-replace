<?php
/**
 * The storage-adapter contract (ADR storage-adapter-transaction, revision 2).
 *
 * An adapter is a TRANSPORT that takes part in a transaction the engine owns. It reports facts (a classified
 * result and a fingerprint) and never decides an outcome: the engine alone maps facts to outcome codes, to
 * `needs_attention`, to protection markers and to the privacy gate. Nothing an adapter returns can mark a row
 * replaced, and no adapter deletes a backup except through wpbr_delete_backup().
 *
 * A file is handled by exactly one adapter, chosen by claims(). A file nobody claims is not written (SAF-2).
 */

if (!defined('ABSPATH')) exit;

interface WPBR_Storage_Adapter {
    /** Stable identifier, e.g. 'local'. */
    public function id();

    /** @return WPBR_Storage_Capabilities */
    public function capabilities();

    /** Does this adapter own the file at $ref? Exactly one adapter may. */
    public function claims($ref);

    /** Can writes proceed at all right now (a cheap, side-effect-free check). */
    public function preflight($ref);

    /**
     * The file's current fingerprint, or NOT_FOUND. With $fresh true the answer comes from the authority and never from a cache
     * (an in-request copy of what was just uploaded, an edge, a stat cache): every read the engine uses to VERIFY a write is fresh.
     */
    public function inspect($ref, $fresh = false);

    /** Copy $ref to $backup_ref and prove the copy; the result's fingerprint is the copy's. */
    public function backup($ref, $backup_ref);

    /** Re-read a backup and return its fingerprint. */
    public function verify_backup($backup_ref);

    /** Replace $ref with the bytes of the local file $source. When $base is given the write happens only if $ref still is $base; otherwise PRECONDITION_FAILED and nothing is changed. */
    public function write($ref, $source, WPBR_Storage_Fingerprint $base = null);

    /** Put the verified backup back over $ref, only if $ref still is $expected when given (compare-and-swap). Same guarantees as write(). */
    public function restore($backup_ref, $ref, WPBR_Storage_Fingerprint $expected = null);

    /** Remove a backup. Only the deletion gateway calls this. */
    public function delete_backup($backup_ref);

    /** Post-commit housekeeping (e.g. cache purge). Never changes an outcome. */
    public function after_commit($ref);
}
