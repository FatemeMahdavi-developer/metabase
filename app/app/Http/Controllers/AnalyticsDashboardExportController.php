<?php

namespace App\Http\Controllers;

use App\Domain\Analytics\DashboardExport;
use App\Models\AnalyticsDashboard;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

class AnalyticsDashboardExportController extends Controller
{
    public function __invoke(Request $request, AnalyticsDashboard $dashboard, DashboardExport $exports)
    {
        abort_unless($dashboard->canRead((int) $request->user()->id), 403);
        abort_if(strlen($request->getContent()) > 10_000_000, 413);
        if ($request->isJson()) {
            // Preserve cell whitespace, BOM and CSV line endings after the
            // TrimStrings middleware, then validate the original value.
            $original = json_decode($request->getContent(), true);
            if (is_array($original) && array_key_exists('csv', $original)) {
                $request->merge(['csv' => $original['csv']]);
            }
        }
        $data = $request->validate([
            'widget_key' => ['required', 'string', 'max:80'],
            'csv' => ['required', 'string', 'max:10000000'],
            'password' => ['prohibited'],
            'grant' => ['prohibited'],
        ]);
        $widget = $dashboard->widgets()->with('report')
            ->where('key', $data['widget_key'])->where('type', 'report')->firstOrFail();
        $title = $widget->settings['title'] ?? null;
        $title = is_string($title) && trim($title) !== '' ? $title : ($widget->report?->name ?: $dashboard->name);
        $name = Str::limit(preg_replace('/[\x00-\x1f\x7f\\\\\/:*?"<>|]/u', '-', $title), 100, '');

        return response($exports->zip($data['csv'], $name.'.csv'))->withHeaders([
            'Content-Type' => 'application/zip',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $name.'.zip', 'card-'.$widget->id.'.zip'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }
}
