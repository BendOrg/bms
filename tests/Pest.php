<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Every Feature test runs on Tests\TestCase and in a database rebuilt by
| RefreshDatabase, so a new test file cannot write to the shared database by
| forgetting it (#247). A file that still says uses(RefreshDatabase::class)
| does no harm. A Unit test that needs the application or the database names
| Tests\TestCase (and RefreshDatabase) itself.
|
| Test files declare their helpers as global functions, so two files must
| never declare a function of the same name: that is a fatal error for the
| whole run. Give a file's helpers a prefix of its own.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', '../modules/*/tests/Feature');
