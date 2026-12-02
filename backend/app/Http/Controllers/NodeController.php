<?php

namespace App\Http\Controllers;

use App\Drive\Drive;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class NodeController
{
    public function index(Request $request, ?string $mode = null): array
    {
        $query = $request->validate([
            'parent_id' => 'nullable|uuid', 'q' => 'nullable|string|max:255', 'type' => 'nullable|in:folder,file,image,document,media',
            'cursor' => 'nullable|uuid', 'view' => 'nullable|in:drive,home,recent,starred,shared,trash,search',
            'sort' => 'nullable|in:name,updated_at,size', 'direction' => 'nullable|in:asc,desc',
        ]);
        $owner = $request->user()->id;
        $view = $mode ?? $query['view'] ?? 'drive';
        $sort = $query['sort'] ?? ($view === 'recent' ? 'updated_at' : 'name');
        $direction = $query['direction'] ?? ($view === 'recent' ? 'desc' : 'asc');
        $parent = $query['parent_id'] ?? null;
        $nodes = Drive::nodes($owner)->whereNull('deleted_at', 'and', $view === 'trash');
        $path = [];
        if (in_array($view, ['drive', 'home'], true)) {
            $nodes->where('parent_id', $parent);
            for ($folder = Drive::parent($owner, $parent); $folder; $folder = Drive::parent($owner, $folder->parent_id)) {
                array_unshift($path, ['id' => $folder->id, 'name' => $folder->name]);
            }
        }
        if ($view === 'trash') {
            $nodes->whereColumn('id', 'trash_root');
        }
        if ($view === 'starred') {
            $nodes->where('starred', true);
        }
        if ($view === 'recent') {
            $nodes->where('type', 'file');
        }
        if ($view === 'shared') {
            $nodes->whereExists(function ($sub) {
                $sub->from('drive_shares')->whereColumn('drive_shares.node_id', 'drive_nodes.id')->whereNull('revoked_at')
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
            });
        }
        if ($term = trim($query['q'] ?? '')) {
            $nodes->whereRaw("name_key LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($term)).'%']);
        }
        match ($query['type'] ?? '') {
            'folder', 'file' => $nodes->where('type', $query['type']),
            'image' => $nodes->where('mime', 'like', 'image/%'),
            'media' => $nodes->where(fn ($q) => $q->where('mime', 'like', 'audio/%')->orWhere('mime', 'like', 'video/%')),
            'document' => $nodes->where(fn ($q) => $q->where('mime', 'like', 'application/%')->orWhere('mime', 'like', 'text/%')),
            default => null,
        };
        if ($cursor = $query['cursor'] ?? null) {
            $after = (clone $nodes)->where('id', $cursor)->first();
            abort_unless($after, 422, 'Курсор больше не доступен.');
            $operator = $direction === 'asc' ? '>' : '<';
            $nodes->where(fn ($q) => $q->where($sort, $operator, $after->$sort)
                ->orWhere(fn ($inner) => $inner->where($sort, $after->$sort)->where('id', '>', $cursor)));
        }
        $results = $nodes->orderBy($sort, $direction)->orderBy('id')->limit(101)->get();
        $items = $results->take(100)->map(Drive::shape(...))->values();
        return ['items' => $items, 'path' => $path, 'cursor' => $results->count() > 100 ? $items->last()['id'] : null];
    }

    public function search(Request $request): array { return $this->index($request, 'search'); }
    public function trash(Request $request): array { return $this->index($request, 'trash'); }

    public function show(Request $request, string $id)
    {
        $node = Drive::node($request->user()->id, $id);
        return response()->json(Drive::shape($node))->header('ETag', Drive::etag($node));
    }

    public function create(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:200', 'parent_id' => 'nullable|uuid', 'color' => 'nullable|in:blue,purple,green,orange']);
        $node = Drive::folder($request->user()->id, $data['parent_id'] ?? null, Drive::name($data['name']), $data['color'] ?? null);
        return response()->json(Drive::shape($node), 201);
    }

    public function update(Request $request, string $id): array
    {
        $data = $request->validate(['name' => 'sometimes|required|string|max:200', 'parent_id' => 'nullable|uuid', 'starred' => 'sometimes|boolean', 'color' => 'nullable|in:blue,purple,green,orange']);
        $owner = $request->user()->id;
        return DB::transaction(function () use ($request, $owner, $id, $data) {
            Drive::lockOwner($owner);
            $node = Drive::node($owner, $id);
            abort_if($request->hasHeader('If-Match') && $request->header('If-Match') !== Drive::etag($node), 412, 'Объект уже изменён.');
            $parent = array_key_exists('parent_id', $data) ? $data['parent_id'] : $node->parent_id;
            for ($folder = Drive::parent($owner, $parent); $folder; $folder = Drive::parent($owner, $folder->parent_id)) {
                abort_if($folder->id === $id, 409, 'Нельзя создать цикл папок.');
            }
            if (isset($data['name'])) {
                $data['name'] = Drive::name($data['name']);
                $data['name_key'] = Str::lower($data['name']);
            }
            Drive::assertName($owner, $parent, $data['name'] ?? $node->name, $id);
            Drive::nodes($owner)->where('id', $id)->update([...$data, 'updated_at' => now()]);
            Drive::audit($owner, 'node.updated', $id);
            return Drive::shape(Drive::node($owner, $id));
        });
    }

    public function remove(Request $request, string $id)
    {
        $owner = $request->user()->id;
        DB::transaction(function () use ($owner, $id) {
            Drive::lockOwner($owner);
            Drive::node($owner, $id);
            foreach (array_chunk(Drive::descendants($owner, $id, true), 300) as $ids) {
                Drive::nodes($owner)->whereIn('id', $ids)->update(['deleted_at' => now(), 'trash_root' => $id]);
            }
            Drive::audit($owner, 'node.trashed', $id);
        });
        return response()->noContent();
    }

    public function restore(Request $request, string $id)
    {
        $owner = $request->user()->id;
        DB::transaction(function () use ($owner, $id) {
            Drive::lockOwner($owner);
            $node = Drive::node($owner, $id, true);
            abort_unless($node->trash_root === $id, 409, 'Сначала восстановите родительскую папку.');
            Drive::parent($owner, $node->parent_id);
            Drive::assertName($owner, $node->parent_id, $node->name);
            Drive::nodes($owner)->where('trash_root', $id)->update(['deleted_at' => null, 'trash_root' => null, 'updated_at' => now()]);
            Drive::audit($owner, 'node.restored', $id);
        });
        return response()->noContent();
    }
    public function purge(Request $request, string $id)
    {
        \App\Drive\Maintenance::purge($request->user()->id, $id);
        return response()->noContent();
    }
}
