<?php

namespace App\Drive;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Drive
{
    public static function nodes(int $owner): Builder
    {
        return DB::table('drive_nodes')->where('owner_id', $owner);
    }

    public static function node(int $owner, string $id, bool $trashed = false): object
    {
        $node = self::nodes($owner)->where('id', $id)->whereNull('deleted_at', 'and', $trashed)->first();
        abort_unless($node, 404, 'Объект не найден.');
        return $node;
    }

    public static function parent(int $owner, ?string $id): ?object
    {
        if ($id === null) {
            return null;
        }
        $node = self::node($owner, $id);
        abort_unless($node->type === 'folder', 422, 'Назначение должно быть папкой.');
        return $node;
    }

    public static function name(string $name): string
    {
        $name = trim($name);
        abort_if($name === '' || $name === '.' || $name === '..' || preg_match('~[\x00-\x1f\x7f/\\\\]~u', $name), 422, 'Укажите корректное имя.');
        return $name;
    }

    public static function assertName(int $owner, ?string $parent, string $name, ?string $except = null): void
    {
        abort_if(self::nodes($owner)->where('parent_id', $parent)->whereNull('deleted_at')
            ->where('name_key', Str::lower($name))->when($except, fn ($q) => $q->where('id', '!=', $except))->exists(), 409, 'Это имя уже используется.');
    }

    public static function lockOwner(int $owner): void
    {
        DB::table('users')->where('id', $owner)->lockForUpdate()->first();
    }

    public static function audit(int $owner, string $action, ?string $node = null): void
    {
        DB::table('drive_audit')->insert(['actor_id' => $owner, 'action' => $action, 'node_id' => $node, 'created_at' => now()]);
    }

    public static function shape(object $node): array
    {
        return [
            'id' => $node->id, 'parent_id' => $node->parent_id, 'type' => $node->type,
            'name' => $node->name, 'mime' => $node->mime, 'color' => $node->color,
            'size' => (int) $node->size, 'starred' => (bool) $node->starred,
            'created_at' => self::date($node->created_at), 'updated_at' => self::date($node->updated_at),
            'deleted_at' => self::date($node->deleted_at), 'etag' => self::etag($node),
        ];
    }

    public static function date(?string $date): ?string
    {
        return $date ? \Illuminate\Support\Carbon::parse($date, 'UTC')->toIso8601String() : null;
    }

    public static function etag(object $node): string
    {
        return '"'.hash('sha256', json_encode($node, JSON_THROW_ON_ERROR)).'"';
    }

    public static function descendants(int $owner, string $root, bool $activeOnly): array
    {
        $all = [$root];
        $frontier = [$root];
        while ($frontier) {
            $children = [];
            foreach (array_chunk($frontier, 300) as $ids) {
                $children = [...$children, ...self::nodes($owner)->whereIn('parent_id', $ids)
                    ->when($activeOnly, fn ($q) => $q->whereNull('deleted_at'))->pluck('id')->all()];
            }
            $all = [...$all, ...$children];
            $frontier = $children;
        }
        return $all;
    }

    public static function folder(int $owner, ?string $parent, string $name, ?string $color): object
    {
        return DB::transaction(function () use ($owner, $parent, $name, $color) {
            self::lockOwner($owner);
            self::parent($owner, $parent);
            self::assertName($owner, $parent, $name);
            $id = (string) Str::uuid();
            DB::table('drive_nodes')->insert([
                'id' => $id, 'owner_id' => $owner, 'parent_id' => $parent, 'name' => $name,
                'type' => 'folder', 'color' => $color, 'name_key' => Str::lower($name), 'created_at' => now(), 'updated_at' => now(),
            ]);
            self::audit($owner, 'folder.created', $id);
            return self::node($owner, $id);
        });
    }
}
