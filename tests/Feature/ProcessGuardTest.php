<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use RuntimeException;
use Tests\TestCase;

class ProcessGuardTest extends TestCase
{
    public function test_system_commands_without_a_fake_are_blocked(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('without a matching fake');

        Process::run('true');
    }
}
