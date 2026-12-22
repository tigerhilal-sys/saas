<?php

namespace App\Payments;

final class Result
{
    /** @param 'paid'|'failed'|'pending'|'review' $status */
    public function __construct(
        public string $status,
        public int $amount = 0,
        public string $currency = '',
        public ?string $reference = null,
        public ?string $reason = null,
        public ?string $cardToken = null,
    ) {}
}
