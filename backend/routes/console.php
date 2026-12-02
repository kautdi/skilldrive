<?php

use App\Drive\Maintenance;
use App\Drive\SqliteImport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('drive:maintain', function () {
    app(Maintenance::class)->run();
})->purpose('Repair degraded replicas and remove expired objects');

Artisan::command('drive:make-admin {email}', function (string $email) {
    $updated = \App\Models\User::where('email', strtolower($email))->update(['is_admin' => true]);
    $updated ? $this->info('Administrator enabled.') : $this->error('Account not found.');
    return $updated ? 0 : 1;
});

Artisan::command('drive:import-sqlite {snapshot}', function (string $snapshot) {
    $counts = app(SqliteImport::class)->run($snapshot);
    foreach ($counts as $table => $count) {
        $this->line("$table: $count");
    }
})->purpose('Import a CloudDrive SQLite snapshot into an empty PostgreSQL database');

Schedule::command('drive:maintain')->everyMinute()->withoutOverlapping(10);
