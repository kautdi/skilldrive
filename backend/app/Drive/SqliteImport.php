<?php

namespace App\Drive;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

final class SqliteImport
{
    private const TABLES = [
        'users', 'password_reset_tokens', 'sessions', 'drive_nodes',
        'drive_uploads', 'drive_chunks', 'drive_shares', 'drive_audit',
    ];

    public function run(string $path): array
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new RuntimeException('Import requires an empty PostgreSQL destination.');
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('SQLite snapshot is missing or unreadable.');
        }

        $source = new PDO('sqlite:'.$path, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
        $source->beginTransaction();
        try {
            return DB::transaction(function () use ($source) {
                DB::statement('LOCK TABLE users IN ACCESS EXCLUSIVE MODE');
                $counts = [];
                foreach (self::TABLES as $table) {
                    if (DB::table($table)->exists()) {
                        throw new RuntimeException('The PostgreSQL destination already contains records.');
                    }
                    $counts[$table] = $this->copy($source, $table);
                }

                // An existing file can have been moved under a folder created later.
                $parents = $source->query('SELECT id, parent_id FROM drive_nodes WHERE parent_id IS NOT NULL');
                while ($node = $parents->fetch(PDO::FETCH_ASSOC)) {
                    DB::table('drive_nodes')->where('id', $node['id'])->update(['parent_id' => $node['parent_id']]);
                }

                foreach (['users', 'drive_audit'] as $table) {
                    DB::selectOne("SELECT setval(pg_get_serial_sequence(?, 'id'), COALESCE(MAX(id), 1), COUNT(*) > 0) FROM $table", [$table]);
                }

                return $counts;
            });
        } finally {
            $source->rollBack();
        }
    }

    private function copy(PDO $source, string $table): int
    {
        $rows = $source->query("SELECT * FROM $table");
        $batch = [];
        $count = 0;
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            if ($table === 'drive_nodes') {
                $row['parent_id'] = null;
            }
            $batch[] = $row;
            if (count($batch) === 200) {
                DB::table($table)->insert($batch);
                $count += count($batch);
                $batch = [];
            }
        }
        if ($batch) {
            DB::table($table)->insert($batch);
            $count += count($batch);
        }

        return $count;
    }
}
