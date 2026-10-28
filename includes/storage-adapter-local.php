<?php
/**
 * Adapter #0: the local filesystem, behind the storage-adapter contract with no change in behaviour.
 *
 * Every method delegates to the engine functions that already did the work (wpbr_safe_overwrite() and its
 * fs-ops test seam, wpbr_delete_backup()). Its exclusion claim is the one the product can make on a local disk
 * and no more: a database named lock between WPBR writers plus an atomic rename. It does not exclude an
 * unrelated process (docs/engineering/GAP-LEDGER.md G6).
 */

if (!defined('ABSPATH')) exit;

final class WPBR_Local_Filesystem_Adapter implements WPBR_Storage_Adapter {

    public function id() {
        return 'local';
    }

    public function capabilities() {
        return new WPBR_Storage_Capabilities(array(
            'conditional_write' => false,
            'atomic_replace'    => true,
            'content_hash'      => true,
            'exclusion'         => WPBR_Storage_Capabilities::EXCLUSION_LOCAL,
            'remote'            => false,
        ));
    }

    /** A plain local path is ours; a stream-wrapper URL (s3://, vip://) belongs to whichever adapter claims that scheme. */
    public function claims($ref) {
        $ref = (string) $ref;
        return $ref !== '' && !preg_match('#^[a-z][a-z0-9+.\-]*://#i', $ref);
    }

    public function preflight($ref) {
        return wpbr_can_overwrite_safely($ref)
            ? new WPBR_Storage_Result(WPBR_Storage_Result::OK, 'ready')
            : new WPBR_Storage_Result(WPBR_Storage_Result::DENIED, 'dir_not_writable');
    }

    public function inspect($ref, $fresh = false) {
        if (!is_file($ref)) {
            return new WPBR_Storage_Result(WPBR_Storage_Result::NOT_FOUND, 'missing');
        }
        $ops  = wpbr_fs_ops();
        $hash = (string) call_user_func($ops['sha256'], $ref);
        if ($hash === '') {
            return new WPBR_Storage_Result(WPBR_Storage_Result::UNAVAILABLE, 'unreadable');
        }
        $size  = @filesize($ref);
        $mtime = @filemtime($ref);
        return new WPBR_Storage_Result(WPBR_Storage_Result::OK, 'inspected', new WPBR_Storage_Fingerprint(
            $hash, $size === false ? null : $size, '', $mtime === false ? null : $mtime
        ));
    }

    public function backup($ref, $backup_ref) {
        if (!is_file($ref)) {
            return new WPBR_Storage_Result(WPBR_Storage_Result::NOT_FOUND, 'missing');
        }
        $ops = wpbr_fs_ops();
        if (!call_user_func($ops['copy'], $ref, $backup_ref)) {
            return new WPBR_Storage_Result(WPBR_Storage_Result::UNAVAILABLE, 'copy_failed');
        }
        // A backup that is not the file it backs up is worse than none: it would be restored as the original.
        $want = (string) call_user_func($ops['sha256'], $ref);
        $got  = (string) call_user_func($ops['sha256'], $backup_ref);
        if ($want === '' || $want !== $got) {
            return new WPBR_Storage_Result(WPBR_Storage_Result::CORRUPT, 'unverified');
        }
        $size = @filesize($backup_ref);
        return new WPBR_Storage_Result(WPBR_Storage_Result::OK, 'backed_up', new WPBR_Storage_Fingerprint($got, $size === false ? null : $size));
    }

    public function verify_backup($backup_ref) {
        return $this->inspect($backup_ref);
    }

    public function write($ref, $source, WPBR_Storage_Fingerprint $base = null) {
        return $this->from_stage(wpbr_safe_overwrite($source, $ref, $base ? $base->sha256 : ''));
    }

    public function restore($backup_ref, $ref, WPBR_Storage_Fingerprint $expected = null) {
        return $this->from_stage(wpbr_safe_overwrite($backup_ref, $ref, $expected ? $expected->sha256 : ''));
    }

    public function delete_backup($backup_ref) {
        $r = wpbr_delete_backup($backup_ref);
        return !empty($r['deleted'])
            ? new WPBR_Storage_Result(WPBR_Storage_Result::OK, 'deleted')
            : new WPBR_Storage_Result(WPBR_Storage_Result::PRECONDITION_FAILED, isset($r['reason']) ? (string) $r['reason'] : 'refused');
    }

    public function after_commit($ref) {
        return new WPBR_Storage_Result(WPBR_Storage_Result::OK, 'none');
    }

    /** The engine's stage words, classified. The words themselves are kept: outcome mapping stays in the engine. */
    private function from_stage(array $written) {
        $stage = isset($written['stage']) ? (string) $written['stage'] : '';
        $map = array(
            'written'          => WPBR_Storage_Result::OK,
            'busy'             => WPBR_Storage_Result::PRECONDITION_FAILED,
            'conflict'         => WPBR_Storage_Result::PRECONDITION_FAILED,
            'lock_unavailable' => WPBR_Storage_Result::UNAVAILABLE,
            'dir_not_writable' => WPBR_Storage_Result::DENIED,
            'temp_failed'      => WPBR_Storage_Result::UNAVAILABLE,
            'unverified'       => WPBR_Storage_Result::CORRUPT,
        );
        // An unknown stage is never read as success.
        $result = new WPBR_Storage_Result(isset($map[$stage]) ? $map[$stage] : WPBR_Storage_Result::UNKNOWN_OUTCOME, $stage);
        $result->observed = isset($written['observed']) ? (string) $written['observed'] : '';
        return $result;
    }
}
