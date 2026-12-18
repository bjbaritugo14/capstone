<?php

namespace Tests;

trait RefreshDatabase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    protected function migrateDatabases(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }
}
