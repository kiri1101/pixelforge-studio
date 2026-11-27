<?php

namespace App\Console\Commands;

use App\Generations\Dispatcher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dispatcher:run {label?}')]
#[Description('Grant free slots to pending generations')]
class DispatcherRun extends Command
{
    public function handle(Dispatcher $dispatcher): int
    {
        $label = $this->argument('label');
        $granted = $dispatcher->run(is_string($label) ? $label : null);

        $this->info("Granted {$granted}.");

        return self::SUCCESS;
    }
}
