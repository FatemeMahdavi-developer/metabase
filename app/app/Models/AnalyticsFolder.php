<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AnalyticsFolder extends Model
{
    protected $table = 'analytics_folders';

    protected $guarded = ['id'];

    public function reports(): HasMany
    {
        return $this->hasMany(AnalyticsReport::class, 'folder_id');
    }

    public function dashboards(): HasMany
    {
        return $this->hasMany(AnalyticsDashboard::class, 'folder_id');
    }
}
