<?php

namespace App\Support;

/**
 * Translates Xendit's PaymentRequest status vocabulary (PENDING, REQUIRES_ACTION,
 * SUCCEEDED, FAILED, VOIDED, CANCELED, EXPIRED, AWAITING_CAPTURE, UNKNOWN) into
 * the internal vocabulary PaymentStatusSync/the frontend already understand
 * (pending/settlement/deny/cancel/expire) — so that shared code stays gateway-agnostic.
 */
final class XenditStatusMapper
{
    public static function toInternal(string $xenditStatus): string
    {
        return match ($xenditStatus) {
            'SUCCEEDED' => 'settlement',
            'FAILED' => 'deny',
            'EXPIRED' => 'expire',
            'CANCELED', 'VOIDED' => 'cancel',
            default => 'pending', // PENDING, REQUIRES_ACTION, AWAITING_CAPTURE, UNKNOWN
        };
    }
}
