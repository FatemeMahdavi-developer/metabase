<?php

namespace App\Models;

use App\Domain\Analytics\ReportDates;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class AnalyticsDashboardRevision extends Model
{
    protected $table = 'analytics_dashboard_revisions';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'created_at' => 'datetime'];
    }

    protected function createdAtDisplay(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->created_at
            ? ReportDates::format($this->created_at->toIso8601String())
            : null);
    }
}
