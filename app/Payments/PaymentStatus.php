<?php

namespace App\Payments;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    public function allows(self $next): bool
    {
        return $this === $next || $this === self::Pending;
    }
}
