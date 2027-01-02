<?php

namespace App\Http\Controllers;

use App\Contracts\Clock;
use App\Models\User;
use App\Services\Endpoints\EndpointListing;
use App\Services\Endpoints\EndpointView;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Owner-scoped CSV export of the endpoint inventory.
 *
 * Uses the same EndpointListing filters and status engine as the index page so
 * the exported rows always match what the user sees on screen.
 */
class EndpointExportController extends Controller
{
    public function __invoke(Request $request, EndpointListing $listing, Clock $clock): StreamedResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        $filters = [
            'search' => $this->queryString($request, 'q') ?? $this->queryString($request, 'search') ?? '',
            'status' => $this->queryString($request, 'status') ?? 'all',
            'tag' => $this->queryString($request, 'tag') ?? '',
            'sort' => $this->queryString($request, 'sort') ?? 'status',
        ];

        $views = $listing->filter($listing->views($user), $filters);
        $filename = 'certwatch-endpoints-'.$clock->now()->utc()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($views): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, [
                'Name',
                'Hostname',
                'Port',
                'Status',
                'Status Label',
                'Stale',
                'Days Remaining',
                'Valid From (UTC)',
                'Valid Until (UTC)',
                'Last Checked (UTC)',
                'Interval (minutes)',
                'Enabled',
                'Tags',
                'Latest Leaf SHA-256',
                'Notes',
            ], ',', '"', '');

            foreach ($views as $view) {
                /** @var EndpointView $view */
                $endpoint = $view->endpoint;
                $report = $view->report;
                $latest = $endpoint->latestCheck;

                fputcsv($handle, [
                    $this->safeText($view->name()),
                    $endpoint->hostname,
                    $endpoint->port,
                    $report->status->value,
                    $report->status->label(),
                    $report->stale ? 'yes' : 'no',
                    $report->remainingDays ?? '',
                    $latest?->valid_from?->utc()->format('Y-m-d H:i:s') ?? '',
                    $latest?->valid_until?->utc()->format('Y-m-d H:i:s') ?? '',
                    $endpoint->last_checked_at?->utc()->format('Y-m-d H:i:s') ?? '',
                    $endpoint->check_interval_minutes,
                    $endpoint->enabled ? 'yes' : 'no',
                    $this->safeText(implode('; ', $endpoint->normalizedTags())),
                    $latest->leaf_fingerprint_sha256 ?? '',
                    $this->safeText($endpoint->notes),
                ], ',', '"', '');
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : null;
    }

    /**
     * Neutralize spreadsheet formula injection for user-controlled text cells.
     */
    private function safeText(?string $value): string
    {
        $value ??= '';

        if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }
}
