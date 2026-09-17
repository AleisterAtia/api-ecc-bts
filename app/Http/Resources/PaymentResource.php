<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentResource extends JsonResource
{
    /**
     * Raw gateway response is deliberately excluded — doc Bagian 6.7:
     * never show raw_response/raw_payload unfiltered in any admin UI.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'gateway_reference' => $this->gateway_reference,
            'transaction_id' => $this->transaction_id,
            'payment_type' => $this->payment_type,
            'method' => $this->method,
            'channel_detail' => $this->channel_detail,
            'gross_amount' => $this->gross_amount,
            'transaction_status' => $this->transaction_status,
            'fraud_status' => $this->fraud_status,
            'va_number' => $this->va_number,
            'qr_string' => $this->qr_string,
            'deeplink_url' => $this->deeplink_url,
            'payment_code' => $this->payment_code,
            'expiry_time' => $this->expiry_time,
            'paid_at' => $this->paid_at,
            'has_proof' => (bool) $this->proof_path,
            'bank_account' => $this->bank_account_snapshot,
            'verified_at' => $this->verified_at,
            'created_at' => $this->created_at,
        ];
    }
}
