<?php

namespace App\Services\Alerts;

use App\Contracts\Clock;
use App\Enums\DeliveryState;
use App\Jobs\DeliverAlertJob;
use App\Mail\AlertNotification;
use App\Models\AlertDelivery;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Claims and delivers durable alert intents with honest SMTP semantics.
 */
class AlertDeliveryService
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SmtpFailureClassifier $classifier,
    ) {}

    /**
     * Process one pending delivery. Safe to call multiple times (idempotent claim).
     */
    public function process(int $deliveryId, ?DeliverAlertJob $job = null): void
    {
        $now = $this->clock->now();
        $maxAttempts = max(1, (int) config('certwatch.alerts.max_attempts', 3));

        /** @var AlertDelivery|null $claimed */
        $claimed = DB::transaction(function () use ($deliveryId, $now, $maxAttempts): ?AlertDelivery {
            $delivery = AlertDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if (! $delivery || $delivery->state !== DeliveryState::Pending) {
                return null;
            }

            if ($delivery->attempt_count >= $maxAttempts) {
                $delivery->state = DeliveryState::Failed;
                $delivery->reserved_at = null;
                $delivery->last_error_safe = 'Delivery attempts were exhausted before the message could be handed off.';
                $delivery->save();

                return null;
            }

            $delivery->state = DeliveryState::Sending;
            $delivery->reserved_at = $now;
            $delivery->attempt_count = $delivery->attempt_count + 1;
            $delivery->save();

            return $delivery;
        });

        if (! $claimed) {
            return;
        }

        $claimed->loadMissing(['user', 'endpoint', 'checkResult']);

        try {
            if (! $claimed->user || ! $claimed->user->email) {
                $this->finalizePreSendFailure($claimed, 'No verified recipient email is available for this delivery.');
                $this->markFailedIfExhausted($claimed->id);

                return;
            }

            Mail::to($claimed->user->email)->send(new AlertNotification($claimed));

            DB::transaction(function () use ($claimed, $now): void {
                $fresh = AlertDelivery::query()->whereKey($claimed->id)->lockForUpdate()->first();

                if (! $fresh || $fresh->state !== DeliveryState::Sending) {
                    return;
                }

                $fresh->state = DeliveryState::Sent;
                $fresh->sent_at = $now;
                $fresh->reserved_at = null;
                $fresh->last_error_safe = null;
                $fresh->save();
            });

            Log::info('alert.sent_to_transport', [
                'delivery_id' => $claimed->id,
                'endpoint_id' => $claimed->endpoint_id,
                'notification_type' => $claimed->notification_type->value,
                'attempt' => $claimed->attempt_count,
            ]);
        } catch (Throwable $e) {
            if ($this->classifier->isDefinitelyPreSend($e)) {
                $this->handlePreSendFailure($claimed, $job);
            } else {
                $this->markUnknown($claimed->id, 'The SMTP outcome could not be confirmed after the handoff began.');

                Log::warning('alert.delivery_unknown', [
                    'delivery_id' => $claimed->id,
                    'endpoint_id' => $claimed->endpoint_id,
                    'notification_type' => $claimed->notification_type->value,
                ]);
            }
        }
    }

    private function handlePreSendFailure(AlertDelivery $claimed, ?DeliverAlertJob $job): void
    {
        $now = $this->clock->now();
        $maxAttempts = max(1, (int) config('certwatch.alerts.max_attempts', 3));
        $backoff = config('certwatch.alerts.backoff_seconds', [30, 120, 300]);
        $willRetry = false;
        $delay = 30;

        DB::transaction(function () use ($claimed, $maxAttempts, &$willRetry, &$delay): void {
            $fresh = AlertDelivery::query()->whereKey($claimed->id)->lockForUpdate()->first();

            if (! $fresh || $fresh->state !== DeliveryState::Sending) {
                return;
            }

            $fresh->reserved_at = null;
            $fresh->last_error_safe = 'The mail transport connection failed before handoff.';

            if ($fresh->attempt_count >= $maxAttempts) {
                $fresh->state = DeliveryState::Failed;
                $willRetry = false;
            } else {
                $fresh->state = DeliveryState::Pending;
                $willRetry = true;
                $backoff = config('certwatch.alerts.backoff_seconds', [30, 120, 300]);
                $delay = (int) ($backoff[$fresh->attempt_count - 1] ?? end($backoff) ?: 60);
            }

            $fresh->save();
        });

        if ($willRetry && $job !== null) {
            $job->release($delay);
        }
    }

    private function finalizePreSendFailure(AlertDelivery $delivery, string $message): void
    {
        DB::transaction(function () use ($delivery, $message): void {
            $fresh = AlertDelivery::query()->whereKey($delivery->id)->lockForUpdate()->first();

            if (! $fresh || $fresh->state !== DeliveryState::Sending) {
                return;
            }

            $fresh->state = DeliveryState::Failed;
            $fresh->reserved_at = null;
            $fresh->last_error_safe = $message;
            $fresh->save();
        });
    }

    private function markFailedIfExhausted(int $deliveryId): void
    {
        DB::transaction(function () use ($deliveryId): void {
            $fresh = AlertDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if (! $fresh || $fresh->state !== DeliveryState::Failed) {
                return;
            }

            $fresh->state = DeliveryState::Failed;
            $fresh->save();
        });
    }

    public function markUnknown(int $deliveryId, string $message): void
    {
        DB::transaction(function () use ($deliveryId, $message): void {
            $fresh = AlertDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if (! $fresh || $fresh->state !== DeliveryState::Sending) {
                return;
            }

            $fresh->state = DeliveryState::Unknown;
            $fresh->reserved_at = null;
            $fresh->last_error_safe = mb_substr($message, 0, 480);
            $fresh->save();
        });
    }

    public function markUnknownIfSending(int $deliveryId, string $message): void
    {
        $this->markUnknown($deliveryId, $message);
    }

    /**
     * Mark sending deliveries whose worker vanished as unknown (never auto-retry).
     */
    public function sweepStaleSending(?CarbonImmutable $now = null): int
    {
        $now ??= $this->clock->now();
        $threshold = $now->subSeconds((int) config('certwatch.alerts.stale_sending_seconds', 300));
        $count = 0;

        $stale = AlertDelivery::query()
            ->where('state', DeliveryState::Sending)
            ->where(function ($query) use ($threshold): void {
                $query->whereNull('reserved_at')->orWhere('reserved_at', '<', $threshold);
            })
            ->orderBy('id')
            ->limit(200)
            ->get();

        foreach ($stale as $delivery) {
            $this->markUnknown($delivery->id, 'The delivery worker stopped after the SMTP handoff window began; the outcome is unknown.');
            $count++;

            Log::warning('alert.delivery_unknown', [
                'delivery_id' => $delivery->id,
                'endpoint_id' => $delivery->endpoint_id,
                'notification_type' => $delivery->notification_type->value,
                'reason' => 'stale_sending',
            ]);
        }

        return $count;
    }

    /**
     * Re-dispatch pending deliveries that were never picked up.
     */
    public function sweepPending(?CarbonImmutable $now = null): int
    {
        $now ??= $this->clock->now();
        $grace = (int) config('certwatch.alerts.pending_dispatch_grace_seconds', 60);
        $count = 0;

        $pending = AlertDelivery::query()
            ->where('state', DeliveryState::Pending)
            ->where('created_at', '<', $now->subSeconds($grace))
            ->orderBy('id')
            ->limit(100)
            ->get();

        foreach ($pending as $delivery) {
            DeliverAlertJob::dispatch($delivery->id)->onQueue((string) config('queue.connections.redis.queue', 'certwatch-queue'));
            $count++;
        }

        return $count;
    }

    /**
     * Explicit manual resolution of an unknown delivery by its owner.
     *
     * @param  'retry'|'resolve'  $action
     */
    public function resolveUnknown(int $deliveryId, User $actor, string $action, ?string $note = null): bool
    {
        $now = $this->clock->now();
        $shouldDispatch = false;

        $ok = DB::transaction(function () use ($deliveryId, $actor, $action, $note, $now, &$shouldDispatch): bool {
            $delivery = AlertDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if (! $delivery || $delivery->user_id !== $actor->id || $delivery->state !== DeliveryState::Unknown || $delivery->resolved_at !== null) {
                return false;
            }

            $delivery->resolved_at = $now;
            $delivery->resolved_by = $actor->id;
            $delivery->resolution_note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 480) : null;

            if ($action === 'retry') {
                $delivery->state = DeliveryState::Pending;
                $delivery->attempt_count = 0;
                $delivery->reserved_at = null;
                $delivery->last_error_safe = 'Manually retried after an unknown outcome; a duplicate email may be delivered.';
                $shouldDispatch = true;
            }

            $delivery->save();

            return true;
        });

        if ($ok && $shouldDispatch) {
            DeliverAlertJob::dispatch($deliveryId)->onQueue((string) config('queue.connections.redis.queue', 'certwatch-queue'));
        }

        return $ok;
    }
}
