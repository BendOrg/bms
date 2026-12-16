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
| forgetting it (#247); a Feature file does not name it again. A Unit test
| that needs the application or the database names Tests\TestCase (and
| RefreshDatabase) itself.
|
| Test files declare their helpers as global functions, so two files must
| never declare a function of the same name: that is a fatal error for the
| whole run. Give a file's helpers a prefix of its own. A fixture or helper
| that more than one module's tests use is a class in tests/Support (namespace
| Tests\Support), such as PolicyFixture and WorkHoursRulesFixture, never a
| function in one module's test file (#142).
|
| The suite runs in parallel (`pest --parallel`): each process gets its own
| copy of the testing database, so a test must not rely on another's rows.
|
| tests/Browser opens pages in a real browser (Playwright) and is a testsuite
| of its own, left out of the default run: `pest --testsuite=Browser` (#244).
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Browser', '../modules/*/tests/Feature');
