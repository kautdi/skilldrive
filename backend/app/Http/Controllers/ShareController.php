<?php

namespace App\Http\Controllers;

use App\Drive\Drive;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class ShareController
{
    public function create(Request $request, string $id)
    {
        $data = $request->validate(['password' => 'nullable|string|min:6|max:72', 'expires_at' => 'nullable|date|after:now', 'max_downloads' => 'nullable|integer|min:1|max:100000']);
        $owner = $request->user()->id;
        $node = Drive::node($owner, $id);
        abort_unless($node->type === 'file', 422, 'Публичная ссылка доступна для файлов.');
        $token = Str::random(48);
        $share = (string) Str::uuid();
        DB::table('drive_shares')->insert([
            'id' => $share, 'node_id' => $id, 'token_hash' => hash('sha256', $token),
            'password' => empty($data['password']) ? null : Hash::make($data['password']),
            'expires_at' => isset($data['expires_at']) ? \Illuminate\Support\Carbon::parse($data['expires_at'])->utc() : null,
            'max_downloads' => $data['max_downloads'] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Drive::audit($owner, 'share.created', $id);
        return response()->json(['id' => $share, 'path' => '/s/'.$token], 201);
    }

    public function index(Request $request, string $id): array
    {
        Drive::node($request->user()->id, $id);
        return DB::table('drive_shares')->where('node_id', $id)->whereNull('revoked_at')->latest()
            ->get(['id', 'expires_at', 'max_downloads', 'downloads', 'created_at'])->all();
    }

    public function revoke(Request $request, string $id, string $share)
    {
        $owner = $request->user()->id;
        Drive::node($owner, $id);
        $changed = DB::table('drive_shares')->where('node_id', $id)->where('id', $share)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        abort_unless($changed, 404, 'Ссылка не найдена.');
        Drive::audit($owner, 'share.revoked', $id);
        return response()->noContent();
    }

    private function resolve(Request $request, string $token, bool $locked = false): array
    {
        $query = DB::table('drive_shares')->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
        $share = ($locked ? $query->lockForUpdate() : $query)->first();
        abort_unless($share, 404, 'Ссылка недоступна.');
        $node = DB::table('drive_nodes')->where('id', $share->node_id)->whereNull('deleted_at')->first();
        abort_unless($node, 404, 'Ссылка недоступна.');
        $open = !$share->password || (int) $request->session()->get('drive-share:'.$share->id) > time();
        return [$share, $node, $open];
    }

    public function show(Request $request, string $token): array
    {
        [$share, $node, $open] = $this->resolve($request, $token);
        return $open ? ['locked' => false, 'name' => $node->name, 'size' => (int) $node->size,
            'downloadable' => $share->max_downloads === null || $share->downloads < $share->max_downloads] : ['locked' => true];
    }

    public function unlock(Request $request, string $token): array
    {
        [$share] = $this->resolve($request, $token);
        $data = $request->validate(['password' => 'required|string|max:72']);
        abort_if($share->password && !Hash::check($data['password'], $share->password), 403, 'Неверный пароль.');
        $request->session()->put('drive-share:'.$share->id, time() + 900);
        return $this->show($request, $token);
    }

    public function download(Request $request, string $token, ContentController $content)
    {
        return DB::transaction(function () use ($request, $token, $content) {
            [$share, $node, $open] = $this->resolve($request, $token, true);
            abort_unless($open, 403, 'Для скачивания нужен пароль.');
            abort_if($share->max_downloads !== null && $share->downloads >= $share->max_downloads, 403, 'Лимит скачиваний исчерпан.');
            // A public link has one quota event per accepted GET. Disable Range here to keep its meaning stable.
            $request->headers->remove('Range');
            $result = $content->respond($request, $node);
            if ($request->isMethod('GET')) {
                DB::table('drive_shares')->where('id', $share->id)->increment('downloads');
            }
            return $result;
        });
    }
}
