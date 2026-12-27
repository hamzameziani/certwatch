<?php

namespace App\Jobs;

use App\Services\Alerts\AlertDeliveryService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class DeliverAlertJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(AlertDeliveryService $service): void
    {
        $service->process($this->deliveryId, $this);
    }

    public function failed(?Throwable $e): void
    {
        app(AlertDeliveryService::class)->markUnknownIfSending(
            $this->deliveryId,
            'The delivery worker stopped after the SMTP handoff window began; the outcome is unknown.',
        );
    }
}
