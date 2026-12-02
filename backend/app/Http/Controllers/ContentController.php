<?php

namespace App\Http\Controllers;

use App\Drive\Drive;
use App\Drive\StorageManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

final class ContentController
{
    public function __construct(private StorageManager $storage) {}

    public function download(Request $request, string $id)
    {
        return $this->respond($request, Drive::node($request->user()->id, $id));
    }

    public function preview(Request $request, string $id)
    {
        return $this->respond($request, Drive::node($request->user()->id, $id), true);
    }

    public function respond(Request $request, object $node, bool $preview = false)
    {
        abort_unless($node->type === 'file', 422, 'Выберите файл.');
        $version = DB::table('drive_uploads')->where('id', $node->version_id)->whereIn('status', ['completed', 'degraded'])->first();
        abort_unless($version, 503, 'Манифест файла недоступен.');
        $size = (int) $node->size;
        $start = 0;
        $end = $size - 1;
        $range = $request->header('Range');
        $headers = ['Accept-Ranges' => 'bytes', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Accel-Buffering' => 'no'];
        if ($range !== null) {
            if ($size === 0 || !preg_match('/^bytes=([0-9]{0,15})-([0-9]{0,15})$/D', $range, $match) || ($match[1] === '' && (int) $match[2] === 0)) {
                return response('', 416, [...$headers, 'Content-Range' => 'bytes */'.$size]);
            }
            $start = $match[1] === '' ? max(0, $size - (int) $match[2]) : (int) $match[1];
            $end = $match[1] === '' || $match[2] === '' ? $size - 1 : min($size - 1, (int) $match[2]);
            if ($start >= $size || $end < $start) {
                return response('', 416, [...$headers, 'Content-Range' => 'bytes */'.$size]);
            }
            $headers['Content-Range'] = "bytes $start-$end/$size";
        }

        $type = $node->mime ?: 'application/octet-stream';
        $media = preg_match('#^(image/(png|jpeg|gif|webp|avif|bmp)|audio/(mpeg|wav|ogg|mp4|flac)|video/(mp4|webm|ogg)|application/pdf)$#D', $type);
        if ($preview && !$media) {
            abort_unless(str_starts_with($type, 'text/') || $type === 'image/svg+xml' || $type === 'application/json', 415, 'Предпросмотр этого формата недоступен.');
            $type = 'text/plain; charset=utf-8';
        }
        $headers['Content-Type'] = $preview ? $type : 'application/octet-stream';
        $headers['Content-Disposition'] = HeaderUtils::makeDisposition($preview ? 'inline' : 'attachment', $node->name, 'file');
        $headers['Content-Security-Policy'] = "sandbox; default-src 'none'";
        $headers['Content-Length'] = (string) max(0, $end - $start + 1);
        if ($size === 0 || $request->isMethod('HEAD')) {
            return response('', $range === null ? 200 : 206, $headers);
        }

        $firstIndex = intdiv($start, $version->chunk_size);
        $lastIndex = intdiv($end, $version->chunk_size);
        $chunks = DB::table('drive_chunks')->where('upload_id', $version->id)->whereBetween('idx', [$firstIndex, $lastIndex])->orderBy('idx')->get();
        abort_unless($chunks->count() === $lastIndex - $firstIndex + 1, 503, 'Манифест файла неполон.');
        $lease = (string) Str::uuid();
        DB::transaction(function () use ($version, $lease) {
            $record = DB::table('drive_uploads')->where('id', $version->id)->lockForUpdate()->first();
            abort_unless($record && in_array($record->status, ['completed', 'degraded'], true), 404, 'Файл больше недоступен.');
            DB::table('drive_downloads')->insert(['id' => $lease, 'upload_id' => $version->id, 'expires_at' => now()->addMinutes(30)]);
        });
        try {
            [$firstPart] = $this->storage->read($version, $chunks->first());
        } catch (Throwable $failure) {
            DB::table('drive_downloads')->where('id', $lease)->delete();
            throw $failure;
        }

        return response()->stream(function () use ($chunks, $firstPart, $version, $start, $end, $lease) {
            try {
                foreach ($chunks as $position => $chunk) {
                    if (connection_aborted()) {
                        return;
                    }
                    if ($position === 0) {
                        $plain = $firstPart;
                        unset($firstPart);
                    } else {
                        [$plain] = $this->storage->read($version, $chunk);
                    }
                    $offset = $chunk->idx * $version->chunk_size;
                    $localStart = max(0, $start - $offset);
                    $length = min((int) $chunk->size - $localStart, $end - ($offset + $localStart) + 1);
                    echo substr($plain, $localStart, $length);
                    flush();
                    unset($plain);
                }
            } catch (\RuntimeException) {
                // A truncated response keeps the announced length so clients can detect failure.
            } finally {
                DB::table('drive_downloads')->where('id', $lease)->delete();
            }
        }, $range === null ? 200 : 206, $headers);
    }
}
