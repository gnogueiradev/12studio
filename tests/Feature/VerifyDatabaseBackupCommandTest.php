<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

class VerifyDatabaseBackupCommandTest extends TestCase
{
    public function test_it_reads_only_the_newest_backup_and_reports_corruption(): void
    {
        $original = storage_path();
        $scratch = sys_get_temp_dir().DIRECTORY_SEPARATOR.'12studio-verify-'.Str::uuid();
        $this->app->useStoragePath($scratch);
        $backups = storage_path('backups');
        File::ensureDirectoryExists($backups);
        $valid = $backups.DIRECTORY_SEPARATOR.'backup-20261204-030000.sqlite';

        try {
            $this->artisan('db:verify-backup')->assertFailed();
            $pdo = new PDO('sqlite:'.$valid);
            foreach (['migrations', 'users', 'orders'] as $table) {
                $pdo->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY)");
            }
            $pdo = null;
            $hash = hash_file('sha256', $valid);
            $this->artisan('db:verify-backup')->assertSuccessful();
            $this->assertSame($hash, hash_file('sha256', $valid));

            file_put_contents($backups.DIRECTORY_SEPARATOR.'backup-20261205-030000.sqlite', 'invalid sqlite file');
            $this->artisan('db:verify-backup')->assertFailed();
        } finally {
            $this->app->useStoragePath($original);
            File::deleteDirectory($scratch);
        }
    }
}
