<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** A read-only projection of existing reports and dashboards, without a backing table. */
class AnalyticsCollectionItem extends Model
{
    protected $table = 'analytics_collection_items';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['source_id' => 'integer', 'updated_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(fn () => throw new LogicException('Collection items are a read-only projection.'));
        static::deleting(fn () => throw new LogicException('Collection items are a read-only projection.'));
    }

    public static function fromFolder(AnalyticsFolder $folder, int $ownerId): Builder
    {
        $model = (new static)->setConnection($folder->getConnectionName());
        $key = match ($model->getConnection()->getDriverName()) {
            'sqlite' => '? || id',
            'pgsql' => 'concat(cast(? as text), id)',
            default => 'concat(?, id)',
        };
        $items = fn (string $source, string $type) => $source::on($model->getConnectionName())
            ->where('folder_id', $folder->id)
            ->where('owner_id', $ownerId)
            ->select(['id as source_id', 'name', 'description', 'updated_at'])
            ->selectRaw($key.' as id, ? as item_type', [$type.':', $type])
            ->toBase();

        return $model->newQuery()->fromSub(
            $items(AnalyticsReport::class, 'report')->unionAll($items(AnalyticsDashboard::class, 'dashboard')),
            $model->getTable(),
        );
    }
}
