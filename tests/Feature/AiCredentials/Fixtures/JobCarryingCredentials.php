<?php

namespace Tests\Feature\AiCredentials\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * The mistake the credential classes exist to stop: a job that takes the key along.
 */
class JobCarryingCredentials implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public object $credentials) {}

    public function handle(): void {}
}
