<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('drive_uploads', function (Blueprint $table) {
            $table->string('storage_mode', 16)->default('mirror');
        });

        DB::table('drive_uploads')->where('wrapped_key', 'like', 'test:%')->update(['storage_mode' => 'test']);
    }

    public function down(): void
    {
        Schema::table('drive_uploads', fn (Blueprint $table) => $table->dropColumn('storage_mode'));
    }
};
