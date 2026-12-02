<?php

namespace Tests\Feature;

use App\Drive\Maintenance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DriveTest extends TestCase
{
    use RefreshDatabase;

    private string $replicas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->replicas = sys_get_temp_dir().'/clouddrive-tests-'.Str::uuid();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'drive.driver' => 'test', 'drive.test_path' => $this->replicas]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->replicas);
        parent::tearDown();
    }

    private function chunk(string $id, int $index, string $bytes)
    {
        return $this->call('PUT', "/api/v1/uploads/$id/chunks/$index", [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_CHUNK_SHA256' => hash('sha256', $bytes), 'CONTENT_LENGTH' => strlen($bytes),
        ], $bytes);
    }

    private function start(string $name, string $bytes): array
    {
        return $this->postJson('/api/v1/uploads', [
            'name' => $name, 'size' => strlen($bytes), 'mime' => 'text/plain', 'fingerprint' => hash('sha256', $bytes),
        ])->assertCreated()->json();
    }

    public function test_registration_and_isolation(): void
    {
        $this->getJson('/api/v1/nodes')->assertUnauthorized();
        $this->postJson('/api/v1/auth/register', ['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'Secret1234!'])->assertCreated();
        $first = $this->postJson('/api/v1/folders', ['name' => 'Prototypes'])->assertCreated()->json();
        $this->postJson('/api/v1/folders', ['name' => 'Проекты'])->assertCreated();
        $this->postJson('/api/v1/folders', ['name' => 'ПРОЕКТЫ'])->assertConflict();
        $this->getJson('/api/v1/search?'.http_build_query(['q' => 'ПРОЕКТЫ']))->assertOk()->assertJsonCount(1, 'items');
        $second = $this->postJson('/api/v1/folders', ['name' => 'Subdirectory', 'parent_id' => $first['id']])->assertCreated()->json();
        $this->patchJson('/api/v1/nodes/'.$first['id'], ['parent_id' => $second['id']])->assertConflict();
        $this->patchJson('/api/v1/nodes/'.$first['id'], ['name' => 'Test'], ['If-Match' => '"other"'])->assertStatus(412);
        $this->postJson('/api/v1/folders', ['name' => '../invalid'])->assertUnprocessable();
        $this->actingAs(User::factory()->create());
        $this->getJson('/api/v1/nodes/'.$first['id'])->assertNotFound();
        $this->postJson('/api/v1/folders', ['name' => 'Injected', 'parent_id' => $first['id']])->assertNotFound();
        $this->getJson('/api/v1/admin/health')->assertForbidden();
    }

    public function test_transfer_resumes_and_falls_back_to_another_replica(): void
    {
        $this->actingAs(User::factory()->create());
        $payload = str_repeat('x', 8 * 1024 ** 2).'!';
        $upload = $this->start('large.txt', $payload);
        $id = $upload['id'];
        $first = substr($payload, 0, $upload['chunk_size']);
        $this->chunk($id, 0, $first)->assertOk()->assertJsonPath('status', 'completed');
        $this->chunk($id, 0, $first)->assertOk();
        $this->postJson("/api/v1/uploads/$id/complete")->assertConflict();
        $this->getJson("/api/v1/uploads/$id")->assertJsonPath('received', [0]);
        touch($this->replicas.'/b/.offline');
        $this->chunk($id, 1, '!')->assertOk()->assertJsonPath('status', 'degraded');
        $node = $this->postJson("/api/v1/uploads/$id/complete")->assertCreated()->assertJsonPath('status','degraded')->json('node.id');
        $this->postJson("/api/v1/uploads/$id/complete")->assertOk()->assertJsonPath('node.id', $node);
        unlink($this->replicas.'/b/.offline');
        app(Maintenance::class)->run();
        $this->getJson("/api/v1/uploads/$id")->assertJsonPath('status','completed');
        touch($this->replicas.'/a/.offline');
        $this->get("/api/v1/nodes/$node/download", ['Range' => 'bytes=8388607-8388608'])->assertStatus(206)
            ->assertHeader('Content-Range','bytes 8388607-8388608/8388609')->assertStreamedContent('x!');
        $response = $this->get("/api/v1/nodes/$node/download")->assertOk();
        $this->assertSame(hash('sha256',$payload), hash('sha256',$response->streamedContent()));
        $this->get("/api/v1/nodes/$node/download", ['Range' => 'bytes=8388609-'])->assertStatus(416)
            ->assertHeader('Content-Range', 'bytes */8388609');
        $this->deleteJson("/api/v1/nodes/$node")->assertNoContent();
        $this->getJson("/api/v1/nodes/$node")->assertNotFound();
        $this->postJson("/api/v1/nodes/$node/restore")->assertNoContent();
        $this->getJson("/api/v1/nodes/$node")->assertOk();
        $this->deleteJson("/api/v1/nodes/$node")->assertNoContent();
        $this->deleteJson("/api/v1/trash/$node")->assertNoContent();
        app(Maintenance::class)->run();
        $this->assertDatabaseMissing('drive_uploads', ['id' => $id]);
    }

    public function test_telegram_only_stores_one_remote_copy_and_keeps_test_files_readable(): void
    {
        $this->actingAs(User::factory()->create());
        $old = $this->start('local.txt', 'old file')['id'];
        $this->chunk($old, 0, 'old file')->assertOk();
        $local = $this->postJson("/api/v1/uploads/$old/complete")->assertCreated()->json('node.id');

        config([
            'drive.driver' => 'telegram', 'drive.kek' => base64_encode(random_bytes(32)),
            'drive.telegram_chat' => '-100123', 'drive.telegram_token' => 'fake-for-test',
        ]);
        Http::preventStrayRequests();
        $original = 'file stored on Telegram only';
        $sealed = '';
        Http::fake([
            'https://api.telegram.org/botfake-for-test/sendDocument' => function ($request) use (&$sealed, $original) {
                $part = collect($request->data())->firstWhere('name', 'document');
                $sealed = $part['contents'];
                $this->assertNotSame($original, $sealed);
                $this->assertSame(strlen($original) + 28, strlen($sealed));
                return Http::response(['ok' => true, 'result' => ['document' => ['file_id' => 'part-1'], 'message_id' => 42, 'chat' => ['id' => -100123]]]);
            },
            'https://api.telegram.org/botfake-for-test/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'documents/part.bin']]),
            'https://api.telegram.org/file/botfake-for-test/documents/part.bin' => function () use (&$sealed) { return Http::response($sealed); },
            'https://api.telegram.org/botfake-for-test/deleteMessage' => Http::response(['ok' => true]),
        ]);

        $id = $this->start('remote.txt', $original)['id'];
        $this->chunk($id, 0, $original)->assertOk()->assertJsonPath('status', 'completed');
        $online = $this->postJson("/api/v1/uploads/$id/complete")->assertCreated()->assertJsonPath('status', 'completed')->json('node.id');
        $this->assertDatabaseHas('drive_uploads', ['id' => $id, 'storage_mode' => 'telegram']);
        $this->assertDatabaseHas('drive_chunks', ['upload_id' => $id, 'discord' => null]);
        $this->get("/api/v1/nodes/$local/download")->assertOk()->assertStreamedContent('old file');

        config(['drive.driver' => 'disabled']);
        $this->get("/api/v1/nodes/$online/download")->assertOk()->assertStreamedContent($original);
        $this->deleteJson("/api/v1/nodes/$online")->assertNoContent();
        $this->deleteJson("/api/v1/trash/$online")->assertNoContent();
        app(Maintenance::class)->run();
        $this->assertDatabaseMissing('drive_uploads', ['id' => $id]);
        Http::assertSentCount(4);
    }

    public function test_password_and_download_limit_apply_to_guest(): void
    {
        $this->actingAs(User::factory()->create());
        $bytes = random_bytes(1024);
        $id = $this->start('sample.txt', $bytes)['id'];
        $this->chunk($id, 0, $bytes)->assertOk();
        $node = $this->postJson("/api/v1/uploads/$id/complete")->assertCreated()->json('node.id');
        $share = $this->postJson("/api/v1/nodes/$node/share-links",
            ['password' => 'private-code', 'max_downloads' => 1])->assertCreated()->json();
        $token = basename($share['path']);
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->getJson("/api/v1/public/$token")->assertJsonPath('locked', true);
        $this->getJson("/api/v1/public/$token/download")->assertForbidden();
        $this->postJson("/api/v1/public/$token/unlock", ['password' => 'wrong'])->assertForbidden();
        $this->postJson("/api/v1/public/$token/unlock", ['password' => 'private-code'])->assertOk()->assertJsonPath('downloadable', true);
        $this->get("/api/v1/public/$token/download")->assertOk()->assertStreamedContent($bytes);
        $this->getJson("/api/v1/public/$token/download")->assertForbidden();
        $this->assertDatabaseHas('drive_shares', ['id' => $share['id'], 'downloads' => 1]);
    }

    public function test_total_upload_storage_is_unlimited_and_cancellation_cleans_up(): void
    {
        $this->actingAs(User::factory()->create());
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('quota', null);
        for ($index = 0; $index < 6; $index++) {
            $this->postJson('/api/v1/uploads', [
                'name' => "large-$index.bin", 'size' => 1024 ** 3, 'fingerprint' => hash('sha256', (string) $index),
            ])->assertCreated();
        }
        $id = $this->start('test.txt', '1234567890')['id'];
        $this->chunk($id, 0, 'wrong')->assertUnprocessable();
        $this->chunk($id, 0, '1234567890')->assertOk();
        $this->deleteJson("/api/v1/uploads/$id")->assertNoContent();
        app(Maintenance::class)->run();
        $this->assertDatabaseMissing('drive_uploads', ['id' => $id]);
        $this->start('next.txt', 'xyz');
    }
}
