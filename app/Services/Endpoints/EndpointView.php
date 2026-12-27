<?php

namespace App\Services\Endpoints;

use App\Models\Endpoint;
use App\Services\Status\StatusReport;

final readonly class EndpointView
{
    public function __construct(
        public Endpoint $endpoint,
        public StatusReport $report,
    ) {}

    public function name(): string
    {
        return $this->endpoint->displayName();
    }
}
