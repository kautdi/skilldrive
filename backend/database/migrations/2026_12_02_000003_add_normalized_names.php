<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('drive_nodes', function (Blueprint $table) {
            $table->string('name_key')->default('');
            $table->index(['owner_id', 'parent_id', 'name_key'], 'drive_nodes_name_lookup');
        });
        DB::table('drive_nodes')->select(['id', 'name'])->orderBy('id')->chunkById(200, function ($nodes) {
            foreach ($nodes as $node) {
                DB::table('drive_nodes')->where('id', $node->id)->update(['name_key' => Str::lower($node->name)]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('drive_nodes', function (Blueprint $table) {
            $table->dropIndex('drive_nodes_name_lookup');
            $table->dropColumn('name_key');
        });
    }
};
