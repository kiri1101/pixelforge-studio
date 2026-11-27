<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $generationId)
    {
        $this->onQueue('submissions');
    }
}
