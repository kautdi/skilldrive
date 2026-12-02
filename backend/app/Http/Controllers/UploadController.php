<?php

namespace App\Http\Controllers;

use App\Drive\Drive;
use App\Drive\StorageManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class UploadController
{
    public function __construct(private StorageManager $storage) {}

    private function owned(int $owner, string $id): object
    {
        $upload = DB::table('drive_uploads')->where('owner_id', $owner)->where('id', $id)->first();
        abort_unless($upload, 404, 'Загрузка не найдена.');
        return $upload;
    }

    private function active(object $upload): void
    {
        abort_unless($upload->status === 'uploading' && now()->lt($upload->expires_at), 409, 'Сессия загрузки закрыта.');
    }

    private function chunks(string $id)
    {
        return DB::table('drive_chunks')->where('upload_id', $id);
    }

    private function state(object $upload): array
    {
        $chunks = $this->chunks($upload->id)->orderBy('idx')->get();
        return [
            'id' => $upload->id, 'parent_id' => $upload->parent_id, 'node_id' => $upload->node_id,
            'status' => $upload->status, 'size' => (int) $upload->size,
            'chunk_size' => (int) $upload->chunk_size, 'fingerprint' => $upload->fingerprint,
            'name' => $upload->name, 'expires_at' => Drive::date($upload->expires_at),
            'received' => $chunks->filter(fn ($chunk) => $this->storage->chunkStatus($upload->storage_mode, $chunk) !== 'uploading')->pluck('idx')->values(),
        ];
    }

    private function lock(string $id, Closure $action): mixed
    {
        $lock = Cache::lock('drive:upload:'.$id, 180);
        abort_unless($lock->get(), 409, 'Сессия занята. Повторите через несколько секунд.');
        try {
            return $action();
        } finally {
            $lock->release();
        }
    }

    public function index(Request $request): array
    {
        return DB::table('drive_uploads')->where('owner_id', $request->user()->id)->where('status', 'uploading')
            ->where('expires_at', '>', now())->latest()->limit(30)->get()->map($this->state(...))->all();
    }

    public function create(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:200','parent_id' => 'nullable|uuid','size' => 'required|integer|min:0|max:1073741824',
            'mime' => 'nullable|string|max:120|regex:~^[a-zA-Z0-9.+-]+/[a-zA-Z0-9.+-]+$~',
            'fingerprint' => 'required|regex:/^[a-f0-9]{64}$/D',
        ]);
        $owner = $request->user()->id;
        $parent = $data['parent_id'] ?? null;
        $name = Drive::name($data['name']);
        return DB::transaction(function () use ($data, $owner, $parent, $name) {
            Drive::lockOwner($owner);
            Drive::parent($owner, $parent);
            $active = DB::table('drive_uploads')->where('owner_id', $owner)->where('status', 'uploading')->where('expires_at', '>', now());
            $existing = (clone $active)->where('parent_id', $parent)->where('name', $name)->where('size', $data['size'])
                ->where('fingerprint', $data['fingerprint'])->first();
            if ($existing) {
                return response()->json($this->state($existing));
            }
            $mode = $this->storage->mode();
            $partSize = $this->storage->chunkSize($mode);
            Drive::assertName($owner, $parent, $name);
            $id = (string) Str::uuid();
            DB::table('drive_uploads')->insert([
                ...$data, 'name' => $name, 'parent_id' => $parent, 'id' => $id, 'owner_id' => $owner,
                'status' => 'uploading', 'chunk_size' => $partSize, 'wrapped_key' => $this->storage->createKey($id, $mode), 'storage_mode' => $mode,
                'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            return response()->json($this->state($this->owned($owner, $id)), 201);
        });
    }

    public function show(Request $request, string $id): array
    {
        return $this->state($this->owned($request->user()->id, $id));
    }

    public function chunk(Request $request, string $id, string $index): array
    {
        $owner = $request->user()->id;
        $upload = $this->owned($owner, $id);
        $this->active($upload);
        $index = (int) $index;
        $offset = $index * $upload->chunk_size;
        abort_if($offset >= $upload->size, 422, 'Индекс части вне файла.');
        $expected = (int) min($upload->chunk_size, $upload->size - $offset);
        $sha = (string) $request->header('X-Chunk-Sha256');
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $sha), 422, 'Укажите SHA-256 части.');
        abort_unless($request->header('Content-Type') === 'application/octet-stream', 415, 'Требуется бинарное тело.');
        if ($request->hasHeader('Content-Length')) {
            abort_if((int) $request->header('Content-Length') > $expected, 413, 'Часть превышает допустимый размер.');
        }
        $stream = $request->getContent(true);
        $part = stream_get_contents($stream, $expected + 1);
        abort_if($part === false || strlen($part) !== $expected || !hash_equals($sha, hash('sha256', $part)), 422, 'Размер или хеш части не совпал.');

        return $this->lock($id, function () use ($owner, $id, $index, $part, $sha, $expected) {
            $upload = $this->owned($owner, $id);
            $this->active($upload);
            $row = $this->chunks($id)->where('idx', $index)->first();
            if ($row) {
                abort_unless(hash_equals($row->sha256, $sha), 409, 'Для этого индекса уже принята другая часть.');
            } else {
                $this->chunks($id)->insert(['upload_id' => $id, 'idx' => $index, 'size' => $expected, 'sha256' => $sha]);
                $row = $this->chunks($id)->where('idx', $index)->first();
            }
            $sealed = null;
            foreach ($this->storage->providers($upload->storage_mode) as $name => $provider) {
                if ($row->$name) {
                    continue;
                }
                $sealed ??= $this->storage->seal($upload, $index, $part);
                try {
                    $reference = $provider->put(Str::uuid().'_'.$index.'.bin', $sealed);
                } catch (Throwable) {
                    continue;
                }
                $row->$name = Crypt::encrypt($reference);
                $this->chunks($id)->where('idx', $index)->update([$name => $row->$name]);
            }
            $status = $this->storage->chunkStatus($upload->storage_mode, $row);
            abort_if($status === 'uploading', 503, 'Хранилище временно недоступно.');
            return ['index' => $index, 'status' => $status];
        });
    }

    public function complete(Request $request, string $id)
    {
        $owner = $request->user()->id;
        $this->owned($owner, $id);
        return $this->lock($id, fn () => DB::transaction(function () use ($owner, $id) {
            Drive::lockOwner($owner);
            $upload = $this->owned($owner, $id);
            if (in_array($upload->status, ['completed', 'degraded'], true)) {
                return response()->json(['status' => $upload->status, 'node' => Drive::shape(Drive::node($owner, $upload->node_id))]);
            }
            $this->active($upload);
            Drive::parent($owner, $upload->parent_id);
            Drive::assertName($owner, $upload->parent_id, $upload->name);
            $chunks = $this->chunks($id)->orderBy('idx')->get();
            $count = (int) ceil($upload->size / $upload->chunk_size);
            abort_unless($count === $chunks->count(), 409, 'Не все части получены.');
            $status = 'completed';
            foreach ($chunks as $index => $chunk) {
                $bytes = min($upload->chunk_size, $upload->size - $index * $upload->chunk_size);
                $partStatus = $this->storage->chunkStatus($upload->storage_mode, $chunk);
                abort_unless((int) $chunk->idx === $index && (int) $chunk->size === (int) $bytes && $partStatus !== 'uploading', 409, 'Файл неполон.');
                if ($partStatus === 'degraded') {
                    $status = 'degraded';
                }
            }
            $node = (string) Str::uuid();
            DB::table('drive_nodes')->insert([
                'id' => $node, 'owner_id' => $owner, 'parent_id' => $upload->parent_id, 'name' => $upload->name,
                'mime' => $upload->mime, 'type' => 'file', 'name_key' => Str::lower($upload->name), 'size' => $upload->size, 'version_id' => $id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('drive_uploads')->where('id', $id)->update(['node_id' => $node, 'status' => $status, 'updated_at' => now()]);
            Drive::audit($owner, 'upload.'.$status, $node);
            return response()->json(['status' => $status, 'node' => Drive::shape(Drive::node($owner, $node))], 201);
        }));
    }

    public function cancel(Request $request, string $id)
    {
        $owner = $request->user()->id;
        $this->owned($owner, $id);
        $this->lock($id, function () use ($owner, $id) {
            $upload = $this->owned($owner, $id);
            abort_unless(in_array($upload->status, ['uploading', 'purging'], true), 409, 'Файл уже опубликован.');
            DB::table('drive_uploads')->where('id', $id)->update(['status' => 'purging', 'updated_at' => now()]);
        });
        return response()->noContent();
    }
}
