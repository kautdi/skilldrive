<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('drive_downloads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('upload_id')->constrained('drive_uploads')->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
            $table->index(['upload_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drive_downloads');
    }
};
