<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * RefreshDatabase drops every table. A cached config (`config:cache`) or a DB_DATABASE set in the
     * process environment would point it at the development database, so refuse anything but `testing`.
     */
    protected function beforeRefreshingDatabase(): void
    {
        $database = DB::connection()->getDatabaseName();

        if ($database !== 'testing') {
            throw new LogicException("Refusing to refresh the [{$database}] database: tests run on [testing] only.");
        }
    }
}
