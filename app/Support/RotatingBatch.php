<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final class RotatingBatch
{
    public static function select(Builder|EloquentBuilder $eligible, string $cursor, int $limit): Collection
    {
        $lock = Cache::lock($cursor.':selection', 30);
        if (! $lock->get()) {
            return collect();
        }

        try {
            $after = (int) Cache::get($cursor, 0);
            $batch = (clone $eligible)->where('id', '>', $after)->orderBy('id')->limit($limit)->get();
            if ($after > 0 && $batch->count() < $limit) {
                $batch = $batch->concat(
                    (clone $eligible)->where('id', '<=', $after)->orderBy('id')
                        ->limit($limit - $batch->count())->get()
                );
            }

            // Keep cursor state separate from provider verification timestamps.
            Cache::forever($cursor, (int) ($batch->last()?->id ?? 0));

            return $batch;
        } finally {
            $lock->release();
        }
    }
}
