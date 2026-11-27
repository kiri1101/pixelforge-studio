<?php

namespace App\Pixelforge;

enum ResponseKind: string
{
    case Accepted = 'accepted';
    case TemporaryRefusal = 'temporary_refusal';
    case PolicyRefusal = 'policy_refusal';
    case DailyLimit = 'daily_limit';
    case Unauthorized = 'unauthorized';
    case SuspectedBug = 'suspected_bug';
    case Uncertain = 'uncertain';
    case Found = 'found';
    case NotFound = 'not_found';
}
