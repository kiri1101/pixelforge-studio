<?php

namespace App\Console\Commands;

use App\Audit\ChainVerifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('audit:verify')]
#[Description('Verify the audit log hash chain')]
class AuditVerify extends Command
{
    public function handle(ChainVerifier $verifier): int
    {
        $id = $verifier->firstBrokenId();

        if ($id === null) {
            $this->info('Audit chain intact.');

            return self::SUCCESS;
        }

        $this->error("Audit chain broken at id {$id}.");

        return self::FAILURE;
    }
}
