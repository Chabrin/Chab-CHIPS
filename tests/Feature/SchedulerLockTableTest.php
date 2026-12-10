<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Every scheduled job uses withoutOverlapping(), which takes a cache lock. This system's cache tables are cb_cache and cb_cache_locks, so
 * the database cache store must look for cb_cache_locks. When it looked for "cache_locks" instead, schedule:run stopped before any job ran
 * and no reminder was ever sent. The rest of the suite uses the array cache and could not see this.
 */
class SchedulerLockTableTest extends TestCase
{
    private function useDatabaseCacheWithSystemTables(): void
    {
        Schema::create('cb_cache', function ($table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        Schema::create('cb_cache_locks', function ($table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });

        config(['cache.default' => 'database']);
        Cache::purge('database');
    }

    public function test_the_database_cache_looks_for_the_system_lock_table_by_default(): void
    {
        $this->assertSame('cb_cache', config('cache.stores.database.table'));
        $this->assertSame('cb_cache_locks', config('cache.stores.database.lock_table'));
    }

    public function test_a_lock_can_be_taken_and_released_in_the_system_lock_table(): void
    {
        $this->useDatabaseCacheWithSystemTables();

        $lock = Cache::lock('scheduler-lock-test', 10);
        $this->assertTrue($lock->get());
        $this->assertFalse(Cache::lock('scheduler-lock-test', 10)->get(), 'A second holder must not get the same lock.');
        $lock->release();
        $this->assertTrue(Cache::lock('scheduler-lock-test', 10)->get());
    }

    public function test_the_schedule_can_be_listed_with_the_database_cache(): void
    {
        $this->useDatabaseCacheWithSystemTables();

        // schedule:list asks each overlap-protected job whether its lock is held. That lookup failed on the missing "cache_locks" table.
        $this->artisan('schedule:list')->assertExitCode(0);
    }
}
