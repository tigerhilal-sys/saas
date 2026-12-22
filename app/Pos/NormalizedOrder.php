<?php

namespace App\Pos;

final class NormalizedOrder
{
    public function __construct(
        public string $externalId,
        public ?string $number = null,
        /** received | preparing | ready | delivered | cancelled | null */
        public ?string $status = null,
        public ?string $phone = null,
        public ?string $customerName = null,
        public ?array $items = null,
    ) {}
}
