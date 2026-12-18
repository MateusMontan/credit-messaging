<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TestDatabaseTest extends TestCase
{
    public function test_suite_runs_against_the_test_database(): void
    {
        $this->assertSame('proposals_test', DB::connection()->getDatabaseName());
    }
}
