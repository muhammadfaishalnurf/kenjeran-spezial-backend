<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;
use App\Services\GoogleSheetsStockSyncService;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('pos:make-admin {email}', function (string $email) {
    $name = $this->ask('Nama admin');
    $password = $this->secret('Password admin (minimal 12 karakter)');

    if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! is_string($name) || trim($name) === '') {
        $this->error('Email dan nama admin harus valid.');

        return 1;
    }

    if (! is_string($password) || strlen($password) < 12) {
        $this->error('Password harus minimal 12 karakter.');

        return 1;
    }

    User::updateOrCreate(
        ['email' => $email],
        ['name' => $name, 'password' => Hash::make($password), 'role' => 'admin']
    );

    $this->info('Akun admin berhasil disiapkan.');

    return 0;
})->purpose('Create or update a POS administrator');

Artisan::command('pos:sync-google-sheets', function (GoogleSheetsStockSyncService $sync) {
    try {
        $result = $sync->runScheduled();
        if ($result === null) {
            $this->info('Google Sheets belum dikonfigurasi; sinkronisasi dilewati.');

            return 0;
        }

        $this->info($result['message']);

        return 0;
    } catch (\Throwable $error) {
        report($error);
        $this->error($error->getMessage());

        return 1;
    }
})->purpose('Synchronize POS stock with the selected Google spreadsheet');

Schedule::command('pos:sync-google-sheets')->everyFiveMinutes();
