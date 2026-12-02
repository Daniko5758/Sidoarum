<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

trait GeneratesSystemId
{
    public static function bootGeneratesSystemId(): void
    {
        static::creating(function (Model $model): void {
            if (blank($model->getKey())) {
                $model->setAttribute($model->getKeyName(), static::nextSystemId());
            }
        });

        static::updating(function (Model $model): void {
            $model->setAttribute($model->getKeyName(), $model->getOriginal($model->getKeyName()));
        });
    }

    protected static function nextSystemId(): string
    {
        $prefix = static::$idPrefix;
        $key = (new static)->getKeyName();
        $ids = DB::table((new static)->getTable())
            ->where($key, 'like', $prefix . '%')
            ->pluck($key);

        $nextNumber = $ids
            ->map(fn (string $id): int => (int) preg_replace('/^' . preg_quote($prefix, '/') . '/', '', $id))
            ->max() + 1;

        return $prefix . str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);
    }
}
