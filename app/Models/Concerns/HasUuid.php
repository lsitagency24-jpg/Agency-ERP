<?php

namespace App\Models\Concerns;

use Illuminate\Support\Str;

/** Public identifier (ULID) so APIs never expose sequential database ids. */
trait HasUuid
{
    protected static function bootHasUuid(): void
    {
        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::ulid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
