<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
        });
        Schema::create('drive_nodes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('parent_id')->nullable();
            $table->string('name');
            $table->string('type', 16);
            $table->string('mime')->nullable();
            $table->string('color', 24)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->uuid('version_id')->nullable()->index();
            $table->boolean('starred')->default(false);
            $table->timestamp('deleted_at')->nullable();
            $table->uuid('trash_root')->nullable()->index();
            $table->timestamps();
            $table->index(['owner_id', 'parent_id', 'deleted_at', 'id']);
        });
        Schema::table('drive_nodes', function (Blueprint $table) {
            $table->foreign('parent_id')->references('id')->on('drive_nodes');
        });
        Schema::create('drive_uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('parent_id')->nullable();
            $table->uuid('node_id')->nullable();
            $table->string('name');
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('chunk_size');
            $table->string('fingerprint', 64);
            $table->text('wrapped_key');
            $table->string('status', 20)->default('uploading');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['owner_id', 'status', 'expires_at']);
        });
        Schema::create('drive_chunks', function (Blueprint $table) {
            $table->foreignUuid('upload_id')->constrained('drive_uploads')->cascadeOnDelete();
            $table->unsignedInteger('idx');
            $table->unsignedInteger('size');
            $table->string('sha256', 64);
            $table->text('telegram')->nullable();
            $table->text('discord')->nullable();
            $table->primary(['upload_id', 'idx']);
        });
        Schema::create('drive_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('node_id')->constrained('drive_nodes')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('password')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('max_downloads')->nullable();
            $table->unsignedInteger('downloads')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('drive_audit', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('actor_id');
            $table->string('action', 40);
            $table->uuid('node_id')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        foreach (['drive_audit', 'drive_shares', 'drive_chunks', 'drive_uploads', 'drive_nodes'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_admin'));
    }
};
