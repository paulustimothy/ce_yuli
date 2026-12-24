<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Console\Command;

class UserResetTwoFactorCommand extends Command
{
    protected $signature = 'user:reset-2fa {email : Email akun yang akan di-reset 2FA-nya}';

    protected $description = 'Reset konfigurasi autentikasi dua faktor (2FA) dan kode pemulihan untuk user';

    public function handle(): int
    {
        $email = trim((string) $this->argument('email'));
        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("User dengan email '{$email}' tidak ditemukan.");

            return self::FAILURE;
        }

        $user->forceFill([
            'app_authentication_secret' => null,
            'app_authentication_recovery_codes' => null,
        ])->save();

        ActivityLog::record('reset_2fa', "Mereset 2FA untuk akun {$user->email} melalui CLI", $user);
        $this->info("2FA untuk {$user->email} berhasil direset.");

        return self::SUCCESS;
    }
}
