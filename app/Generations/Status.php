<?php

namespace App\Generations;

enum Status: string
{
    case Pending = 'pending';
    case Submitting = 'submitting';
    case Unconfirmed = 'unconfirmed';
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
