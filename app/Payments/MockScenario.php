<?php

namespace App\Payments;

enum MockScenario: string
{
    case Approve = 'approve';
    case Decline = 'decline';
    case Hold = 'hold';
    case Timeout = 'timeout';
    case Unavailable = 'unavailable';
    case Malformed = 'malformed';
}
