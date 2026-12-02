<?php

namespace App\Drive;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class Maintenance
{
    public function __construct(private StorageManager $storage) {}

    public static function purge(int $owner, string $id): void
    {
        DB::transaction(function () use ($owner, $id) {
            Drive::lockOwner($owner);
            $node = Drive::node($owner, $id, true);
            abort_unless($node->trash_root === $id, 409, 'Сначала выберите исходный объект в корзине.');
            foreach (array_reverse(Drive::descendants($owner, $id, false)) as $child) {
                $record = Drive::nodes($owner)->where('id', $child)->first();
                if ($record->version_id) {
                    DB::table('drive_uploads')->where('id', $record->version_id)->update(['status' => 'purging', 'updated_at' => now()]);
                }
                Drive::nodes($owner)->where('id', $child)->delete();
            }
            Drive::audit($owner, 'node.purged', $id);
        });
    }

    public function run(): void
    {
        foreach (DB::table('drive_nodes')->whereColumn('id', 'trash_root')->where('deleted_at', '<', now()->subDays(30))->limit(50)->get() as $node) {
            try {
                self::purge($node->owner_id, $node->id);
            } catch (Throwable) {
                continue;
            }
        }

        DB::table('drive_downloads')->where('expires_at', '<=', now())->delete();
        $uploads = DB::table('drive_uploads')->where(function ($q) {
            $q->whereIn('status', ['degraded', 'purging'])->orWhere(fn ($q) => $q->where('status', 'uploading')->where('expires_at', '<=', now()));
        })->orderBy('updated_at')->limit(12)->get();
        foreach ($uploads as $candidate) {
            $lock = Cache::lock('drive:upload:'.$candidate->id, 300);
            if (!$lock->get()) {
                continue;
            }
            try {
                $upload = DB::table('drive_uploads')->where('id', $candidate->id)->first();
                if ($upload->status === 'uploading' && now()->gte($upload->expires_at)) {
                    DB::table('drive_uploads')->where('id', $upload->id)->update(['status' => 'purging']);
                    $upload->status = 'purging';
                }
                if (!in_array($upload->status, ['purging', 'degraded'], true)) {
                    continue;
                }
                $providers = $this->storage->providers($upload->storage_mode);
                if (!$providers) {
                    continue;
                }
                if ($upload->status === 'purging' && DB::table('drive_downloads')->where('upload_id', $upload->id)->where('expires_at', '>', now())->exists()) {
                    continue;
                }
                $chunks = DB::table('drive_chunks')->where('upload_id', $upload->id);
                $work = (clone $chunks)->when($upload->status === 'degraded', fn ($q) => $q->where(fn ($parts) => $parts->whereNull('telegram')->orWhereNull('discord')))
                    ->orderBy('idx')->limit(3)->get();
                foreach ($work as $chunk) {
                    $row = (clone $chunks)->where('idx', $chunk->idx);
                    if ($upload->status === 'purging') {
                        foreach ($providers as $name => $provider) {
                            if (!$chunk->$name) {
                                continue;
                            }
                            $provider->delete(Crypt::decrypt($chunk->$name));
                            $row->update([$name => null]);
                        }
                        $row->delete();
                        continue;
                    }
                    [, $sealed] = $this->storage->read($upload, $chunk);
                    foreach ($providers as $name => $provider) {
                        if (!$chunk->$name) {
                            $reference = $provider->put(Str::uuid().'_'.$chunk->idx.'.bin', $sealed);
                            $row->update([$name => Crypt::encrypt($reference)]);
                        }
                    }
                }
                if ($upload->status === 'purging' && !$chunks->exists()) {
                    DB::table('drive_uploads')->where('id', $upload->id)->where('status', 'purging')->delete();
                } elseif ($upload->status === 'degraded' && !$chunks->where(fn ($q) => $q->whereNull('telegram')->orWhereNull('discord'))->exists()) {
                    DB::table('drive_uploads')->where('id', $upload->id)->where('status', 'degraded')->update(['status' => 'completed']);
                }
            } catch (Throwable) {
                // Retry on the next scheduled run; keep remote coordinates and credentials out of logs.
            } finally {
                DB::table('drive_uploads')->where('id', $candidate->id)->update(['updated_at' => now()]);
                $lock->release();
            }
        }
    }
}
