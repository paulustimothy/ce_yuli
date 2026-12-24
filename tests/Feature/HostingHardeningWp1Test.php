<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupService;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

class HostingHardeningWp1Test extends TestCase
{
    public function test_no_env_calls_exist_outside_config_and_bootstrap(): void
    {
        $violations = [];
        $directories = ['app', 'routes', 'resources', 'database'];

        foreach ($directories as $directory) {
            $fullDir = base_path($directory);
            if (! is_dir($fullDir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fullDir));
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $ext = strtolower($file->getExtension());
                if (! in_array($ext, ['php', 'blade'], true)) {
                    continue;
                }

                $contents = (string) file_get_contents($file->getPathname());
                foreach (token_get_all($contents) as $token) {
                    if (is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === 'env') {
                        // Ignore method calls like $obj->env() or Foo::env()
                        if (preg_match('/(?<![>\:\w])env\s*\(/', $contents) === 1) {
                            $lines = explode("\n", $contents);
                            foreach ($lines as $lineNo => $line) {
                                if (preg_match('/(?<![>\:\w$])env\s*\(/', $line) === 1) {
                                    $relative = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
                                    $violations[] = "{$relative}:".($lineNo + 1).' '.trim($line);
                                }
                            }
                            break;
                        }
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($violations)), "Ditemukan pemanggilan env() di luar config/ dan bootstrap/:\n".implode("\n", $violations));
    }

    public function test_user_is_owner_is_fail_closed(): void
    {
        $nullRole = new User(['name' => 'No Role', 'role' => null]);
        $staff = new User(['name' => 'Staff', 'role' => 'staff']);
        $emptyRole = new User(['name' => 'Empty', 'role' => '']);
        $owner = new User(['name' => 'Owner', 'role' => 'owner']);

        $this->assertFalse($nullRole->isOwner());
        $this->assertFalse($staff->isOwner());
        $this->assertFalse($emptyRole->isOwner());
        $this->assertTrue($owner->isOwner());
    }

    public function test_backup_extra_path_validation(): void
    {
        $this->assertNull(BackupService::validateExtraPath(''));
        $this->assertNotNull(BackupService::validateExtraPath('/tmp/../etc'));
        $this->assertNotNull(BackupService::validateExtraPath(public_path()));
        $this->assertNotNull(BackupService::validateExtraPath(public_path('backups')));
        $this->assertNotNull(BackupService::validateExtraPath('/path/that/definitely/does-not-exist-ce-yuli'));

        $tmpDir = storage_path('app/test-extra-backup-'.uniqid());
        File::ensureDirectoryExists($tmpDir);

        try {
            $this->assertNull(BackupService::validateExtraPath($tmpDir));
        } finally {
            File::deleteDirectory($tmpDir);
        }
    }
}
