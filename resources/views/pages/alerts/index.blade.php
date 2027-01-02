<?php

use App\Enums\DeliveryState;
use App\Enums\NotificationType;
use App\Models\AlertDelivery;
use App\Services\Alerts\AlertDeliveryService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Alerts')] class extends Component
{
    use WithPagination;

    public string $thresholds = '';

    public bool $incident_alerts_enabled = true;

    public bool $recovery_alerts_enabled = true;

    public bool $certificate_change_alerts_enabled = true;

    #[Url(as: 'state', except: 'all')]
    public string $deliveryState = 'all';

    #[Url(as: 'type', except: 'all')]
    public string $deliveryType = 'all';

    /** @var array<int|string, string> */
    public array $resolutionNotes = [];

    public ?string $feedbackTone = null;

    public ?string $feedbackMessage = null;

    public ?string $preferencesMessage = null;

    public function mount(): void
    {
        $prefs = auth()->user()->ensureAlertPreference();

        $thresholds = $prefs->normalizedThresholds();
        rsort($thresholds);

        $this->thresholds = implode(', ', $thresholds);
        $this->incident_alerts_enabled = (bool) $prefs->incident_alerts_enabled;
        $this->recovery_alerts_enabled = (bool) $prefs->recovery_alerts_enabled;
        $this->certificate_change_alerts_enabled = (bool) $prefs->certificate_change_alerts_enabled;
    }

    public function updatedDeliveryState(): void
    {
        $this->resetPage('deliveriesPage');
    }

    public function updatedDeliveryType(): void
    {
        $this->resetPage('deliveriesPage');
    }

    public function clearDeliveryFilters(): void
    {
        $this->deliveryState = 'all';
        $this->deliveryType = 'all';
        $this->resetPage('deliveriesPage');
    }

    public function savePreferences(): void
    {
        $maxThresholds = max(1, (int) config('certwatch.max_thresholds', 10));
        $maxDays = max(1, (int) config('certwatch.max_threshold_days', 365));

        $raw = trim($this->thresholds);

        if ($raw === '') {
            throw ValidationException::withMessages([
                'thresholds' => 'Enter at least one expiry threshold in days.',
            ]);
        }

        $parts = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $values = [];
        $errors = [];

        foreach ($parts as $part) {
            if (preg_match('/^\d+$/', $part) !== 1) {
                $errors[] = sprintf('“%s” is not a whole number of days.', mb_substr($part, 0, 20));

                continue;
            }

            $days = (int) $part;

            if ($days < 1 || $days > $maxDays) {
                $errors[] = sprintf('Each threshold must be between 1 and %d days.', $maxDays);

                continue;
            }

            $values[] = $days;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['thresholds' => $errors[0]]);
        }

        $values = array_values(array_unique($values));
        sort($values);

        if ($values === []) {
            throw ValidationException::withMessages([
                'thresholds' => 'Enter at least one expiry threshold in days.',
            ]);
        }

        if (count($values) > $maxThresholds) {
            throw ValidationException::withMessages([
                'thresholds' => sprintf('You can configure at most %d thresholds.', $maxThresholds),
            ]);
        }

        $prefs = auth()->user()->ensureAlertPreference();
        $prefs->expiry_threshold_days = $values;
        $prefs->incident_alerts_enabled = $this->incident_alerts_enabled;
        $prefs->recovery_alerts_enabled = $this->recovery_alerts_enabled;
        $prefs->certificate_change_alerts_enabled = $this->certificate_change_alerts_enabled;
        $prefs->save();

        // Show the normalized, de-duplicated result back to the user.
        $display = $values;
        rsort($display);
        $this->thresholds = implode(', ', $display);

        $this->preferencesMessage = 'Alert preferences saved. New thresholds apply to checks completed from now on.';
    }

    public function resolveUnknown(int $deliveryId, string $action, AlertDeliveryService $service): void
    {
        if (! in_array($action, ['retry', 'resolve'], true)) {
            return;
        }

        /** @var AlertDelivery $delivery */
        $delivery = auth()->user()->alertDeliveries()->findOrFail($deliveryId);

        if (Gate::denies('resolve', $delivery)) {
            $this->feedbackTone = 'warn';
            $this->feedbackMessage = 'This delivery is no longer unresolved; nothing was changed.';

            return;
        }

        $note = $this->resolutionNotes[$deliveryId] ?? null;
        $ok = $service->resolveUnknown($delivery->id, auth()->user(), $action, is_string($note) ? $note : null);

        unset($this->resolutionNotes[$deliveryId]);

        if (! $ok) {
            $this->feedbackTone = 'warn';
            $this->feedbackMessage = 'This delivery is no longer unresolved; nothing was changed.';

            return;
        }

        if ($action === 'retry') {
            $this->feedbackTone = 'warn';
            $this->feedbackMessage = 'Delivery queued for another attempt. A duplicate email may be delivered.';
        } else {
            $this->feedbackTone = 'success';
            $this->feedbackMessage = 'Marked as resolved without retrying.';
        }
    }

    public function with(): array
    {
        $user = auth()->user();
        $prefs = $user->ensureAlertPreference();

        $query = AlertDelivery::query()
            ->where('user_id', $user->id)
            ->with(['endpoint', 'checkResult']);

        if ($this->deliveryState === 'unknown_unresolved') {
            $query->where('state', DeliveryState::Unknown)->whereNull('resolved_at');
        } elseif ($this->deliveryState === 'unknown') {
            $query->where('state', DeliveryState::Unknown);
        } elseif (in_array($this->deliveryState, ['pending', 'sending', 'sent', 'failed'], true)) {
            $query->where('state', $this->deliveryState);
        }

        if (in_array($this->deliveryType, ['threshold', 'incident', 'recovery', 'certificate_change'], true)) {
            $query->where('notification_type', $this->deliveryType);
        }

        $deliveries = $query
            ->orderByDesc('id')
            ->paginate(10, ['*'], 'deliveriesPage')
            ->withQueryString();

        $thresholds = $prefs->normalizedThresholds();
        $largest = $thresholds === [] ? null : max($thresholds);

        return [
            'deliveries' => $deliveries,
            'recipientEmail' => $user->email,
            'maxThresholdDays' => (int) config('certwatch.max_threshold_days', 365),
            'maxThresholds' => (int) config('certwatch.max_thresholds', 10),
            'largestThreshold' => $largest,
            'hasDeliveryFilters' => $this->deliveryState !== 'all' || $this->deliveryType !== 'all',
            'deliveryStateOptions' => [
                'all' => 'All delivery states',
                'unknown_unresolved' => 'Unknown — needs resolution',
                'pending' => 'Queued',
                'sending' => 'Sending',
                'sent' => 'Sent to transport',
                'failed' => 'Failed before handoff',
                'unknown' => 'Unknown (all)',
            ],
            'deliveryTypeOptions' => [
                'all' => 'All alert types',
                'threshold' => 'Expiry threshold',
                'incident' => 'Incident opened',
                'recovery' => 'Recovered',
                'certificate_change' => 'Certificate changed',
            ],
            'openUnknownCount' => AlertDelivery::query()
                ->where('user_id', $user->id)
                ->where('state', DeliveryState::Unknown)
                ->whereNull('resolved_at')
                ->count(),
        ];
    }
};
?>

<div>
    <x-ui.page-header
        title="Alerts"
        description="Choose when CertWatch emails you, and review the honest delivery history for every alert it attempted to send."
        eyebrow="Notifications"
    />

    <div aria-live="polite" class="space-y-3">
        @if ($feedbackMessage)
            <x-ui.alert :tone="$feedbackTone ?? 'info'">{{ $feedbackMessage }}</x-ui.alert>
        @endif
    </div>

    <div class="grid gap-6 lg:grid-cols-[1.05fr_0.95fr] lg:items-start">
        <x-ui.card>
            <h2 class="text-base font-semibold text-ink">Alert preferences</h2>
            <p class="mt-1 text-sm leading-6 text-ink-muted">
                Preferences apply to every endpoint you monitor. Each threshold is sent at most once per certificate fingerprint; if a certificate is already inside several thresholds when it is first seen, only the smallest (most urgent) one is emailed.
            </p>

            <form wire:submit="savePreferences" class="mt-5 space-y-5" novalidate>
                <div>
                    <label for="thresholds" class="cw-label">Expiry thresholds (days before expiry)</label>
                    <input
                        id="thresholds"
                        name="thresholds"
                        type="text"
                        wire:model="thresholds"
                        inputmode="numeric"
                        autocomplete="off"
                        placeholder="30, 14, 7, 1"
                        @if ($errors->has('thresholds')) aria-invalid="true" aria-describedby="thresholds-hint thresholds-error" @else aria-describedby="thresholds-hint" @endif
                        class="cw-input"
                    />
                    <p id="thresholds-hint" class="cw-hint">
                        Comma-separated whole numbers of days, from 1 to {{ $maxThresholdDays }}, at most {{ $maxThresholds }} thresholds. Defaults: {{ implode(', ', config('certwatch.default_thresholds', [30, 14, 7, 1])) }}. A verified certificate is “Expiring soon” when it is within your largest threshold{{ $largestThreshold ? ' (currently '.$largestThreshold.' days)' : '' }}.
                    </p>
                    @error('thresholds')
                        <p id="thresholds-error" class="cw-error">{{ $message }}</p>
                    @enderror
                </div>

                <fieldset class="space-y-3">
                    <legend class="cw-label">Incident emails</legend>
                    <x-ui.checkbox
                        name="incident_alerts_enabled"
                        label="Email me when an endpoint enters an incident"
                        wire:model="incident_alerts_enabled"
                        hint="An incident opens when a completed check reports expired, not yet valid, verification failed or check failed. Only the first problem check opens it; later problem checks do not send repeat emails."
                    />
                    <x-ui.checkbox
                        name="recovery_alerts_enabled"
                        label="Email me when an incident recovers"
                        wire:model="recovery_alerts_enabled"
                        hint="Recovery is sent only after a later check returns a verified, healthy or expiring certificate. Pausing or deleting an endpoint never sends a recovery email."
                    />
                </fieldset>

                <fieldset class="space-y-3">
                    <legend class="cw-label">Certificate change emails</legend>
                    <x-ui.checkbox
                        name="certificate_change_alerts_enabled"
                        label="Email me when the leaf certificate is replaced"
                        wire:model="certificate_change_alerts_enabled"
                        hint="Sent when a completed check captures a leaf certificate with a different SHA-256 fingerprint than the previously recorded one. This typically means a renewal, but may indicate an unexpected replacement. Failed checks without a captured certificate never trigger it."
                    />
                </fieldset>

                <div class="rounded-md border border-line bg-subtle/50 px-4 py-3 text-xs leading-5 text-ink-muted">
                    <p>
                        <span class="font-semibold text-ink-soft">Alerts are sent to your verified account email:</span>
                        <span class="cw-mono text-ink">{{ $recipientEmail }}</span>.
                        Changing it is done in account settings; CertWatch never sends alerts to arbitrary unverified addresses.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-3 border-t border-line pt-5">
                    <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="savePreferences">
                        <span wire:loading.remove wire:target="savePreferences">Save preferences</span>
                        <span wire:loading wire:target="savePreferences">Saving…</span>
                    </x-ui.button>
                    @if ($preferencesMessage)
                        <p class="text-sm font-medium text-ok" role="status">{{ $preferencesMessage }}</p>
                    @endif
                </div>
            </form>
        </x-ui.card>

        <div class="space-y-4">
            <x-ui.card>
                <h2 class="text-sm font-semibold text-ink">How alert timing works</h2>
                <ul class="mt-3 space-y-3 text-sm leading-6 text-ink-soft">
                    <li class="flex gap-2.5">
                        <x-ui.icon name="check" class="mt-1 h-4 w-4 shrink-0 text-brand" />
                        <span><span class="font-medium text-ink">Expiry thresholds</span> are evaluated only for a verified, currently valid leaf certificate with captured validity dates and fingerprint.</span>
                    </li>
                    <li class="flex gap-2.5">
                        <x-ui.icon name="check" class="mt-1 h-4 w-4 shrink-0 text-brand" />
                        <span><span class="font-medium text-ink">One email per threshold.</span> When several thresholds become eligible at once, only the smallest one is sent and the larger ones are recorded as superseded.</span>
                    </li>
                    <li class="flex gap-2.5">
                        <x-ui.icon name="check" class="mt-1 h-4 w-4 shrink-0 text-brand" />
                        <span><span class="font-medium text-ink">A renewed certificate starts over.</span> Threshold records are tied to the certificate fingerprint, so a renewed certificate is evaluated against your thresholds again.</span>
                    </li>
                    <li class="flex gap-2.5">
                        <x-ui.icon name="check" class="mt-1 h-4 w-4 shrink-0 text-brand" />
                        <span><span class="font-medium text-ink">Certificate changes are tracked by fingerprint.</span> When a check captures a different leaf fingerprint than the previous recorded one, the change is recorded in history and can send one email for that result. Failed checks that capture no certificate never reset the comparison.</span>
                    </li>
                </ul>
            </x-ui.card>

            <div class="rounded-lg border border-warn-line bg-warn-soft/60 px-4 py-3.5 text-xs leading-5 text-warn">
                <p class="font-semibold">What “Sent to transport” means</p>
                <p class="mt-1">
                    “Sent to transport” means the configured mail server accepted the message for delivery. It is not proof that the email reached an inbox or avoided a spam filter. If the SMTP outcome after handoff cannot be confirmed, the delivery is recorded as <span class="font-semibold">Unknown</span> and is never retried automatically, because that could send duplicates. You can resolve or explicitly retry an unknown delivery below.
                </p>
            </div>
        </div>
    </div>

    <section class="mt-8" aria-labelledby="deliveries-heading">
        <x-ui.card padding="p-0">
            <div class="flex flex-col gap-3 border-b border-line px-5 py-4 lg:flex-row lg:items-end lg:justify-between">
                <div>
                    <h2 id="deliveries-heading" class="text-base font-semibold text-ink">Delivery history</h2>
                    <p class="mt-0.5 text-xs leading-5 text-ink-muted">
                        Every alert CertWatch tried to email you, newest first. Delivery records are kept for {{ config('certwatch.retention.alert_days') }} days; unresolved deliveries are preserved until resolved.
                    </p>
                </div>

                <div class="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end lg:w-[34rem]">
                    <x-ui.select
                        id="delivery-state"
                        name="delivery-state"
                        label="Delivery state"
                        :options="$deliveryStateOptions"
                        wire:model.live="deliveryState"
                    />
                    <x-ui.select
                        id="delivery-type"
                        name="delivery-type"
                        label="Alert type"
                        :options="$deliveryTypeOptions"
                        wire:model.live="deliveryType"
                    />
                    <div class="pb-0.5">
                        @if ($hasDeliveryFilters)
                            <x-ui.button variant="secondary" size="sm" wire:click="clearDeliveryFilters">Clear</x-ui.button>
                        @endif
                    </div>
                </div>
            </div>

            @if ($openUnknownCount > 0)
                <div class="border-b border-warn-line bg-warn-soft/60 px-5 py-3 text-xs leading-5 text-warn" role="status">
                    <span class="font-semibold">{{ $openUnknownCount }} delivery{{ $openUnknownCount === 1 ? '' : 'ies' }} need{{ $openUnknownCount === 1 ? 's' : '' }} manual resolution.</span>
                    Filter by “Unknown — needs resolution” or use the buttons on each affected row. CertWatch will not retry an unknown delivery on its own.
                </div>
            @endif

            @if ($deliveries->isEmpty())
                <div class="px-5 py-12 text-center">
                    <p class="text-sm font-medium text-ink">{{ $hasDeliveryFilters ? 'No deliveries match these filters' : 'No alerts have been generated yet' }}</p>
                    <p class="mx-auto mt-1 max-w-md text-xs leading-5 text-ink-muted">
                        @if ($hasDeliveryFilters)
                            Try a different delivery state or alert type.
                        @else
                            When a check enters one of your expiry thresholds, opens an incident or recovers from one, the email attempt appears here with its delivery state.
                        @endif
                    </p>
                    @if ($hasDeliveryFilters)
                        <div class="mt-4">
                            <x-ui.button variant="secondary" size="sm" wire:click="clearDeliveryFilters">Clear filters</x-ui.button>
                        </div>
                    @endif
                </div>
            @else
                <ul role="list" class="divide-y divide-line">
                    @foreach ($deliveries as $delivery)
                        @php
                            $endpoint = $delivery->endpoint;
                            $needsResolution = $delivery->state === DeliveryState::Unknown && $delivery->resolved_at === null;
                        @endphp
                        <li wire:key="delivery-{{ $delivery->id }}" class="px-5 py-4">
                            <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="text-sm font-semibold text-ink">{{ $delivery->notification_type->label() }}</p>
                                        @if ($delivery->notification_type === NotificationType::Threshold && $delivery->threshold_days !== null)
                                            <span class="rounded-full border border-line bg-subtle px-2 py-0.5 text-xs font-medium text-ink-soft">{{ $delivery->threshold_days }} day{{ $delivery->threshold_days === 1 ? '' : 's' }} before expiry</span>
                                        @endif
                                        @if ($delivery->notification_type !== NotificationType::Threshold && $delivery->incident_generation !== null)
                                            <span class="rounded-full border border-line bg-subtle px-2 py-0.5 text-xs font-medium text-ink-soft">Incident #{{ $delivery->incident_generation }}</span>
                                        @endif
                                        <x-ui.delivery-badge :state="$delivery->state" :resolved="$delivery->resolved_at !== null" />
                                    </div>

                                    <p class="mt-1.5 text-xs text-ink-muted">
                                        @if ($endpoint)
                                            <a href="{{ route('endpoints.show', $endpoint) }}" wire:navigate class="font-medium text-ink-soft hover:text-brand-strong">{{ $endpoint->displayName() }}</a>
                                            <span class="cw-mono"> · {{ $endpoint->target() }}</span>
                                        @else
                                            Deleted endpoint
                                        @endif
                                    </p>

                                    <dl class="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-xs text-ink-muted">
                                        <div class="flex gap-1.5"><dt>Created:</dt><dd><x-ui.time :value="$delivery->created_at" format="Y-m-d H:i:s" /></dd></div>
                                        <div class="flex gap-1.5"><dt>Attempts:</dt><dd class="tabular-nums">{{ $delivery->attempt_count }}</dd></div>
                                        @if ($delivery->sent_at)
                                            <div class="flex gap-1.5"><dt>Sent to transport:</dt><dd><x-ui.time :value="$delivery->sent_at" format="Y-m-d H:i:s" /></dd></div>
                                        @endif
                                        @if ($delivery->resolved_at)
                                            <div class="flex gap-1.5"><dt>Resolved:</dt><dd><x-ui.time :value="$delivery->resolved_at" format="Y-m-d H:i:s" /></dd></div>
                                        @endif
                                    </dl>

                                    @if ($delivery->state === DeliveryState::Sent)
                                        <p class="mt-1.5 text-xs leading-5 text-ink-muted">The mail server accepted this message. Inbox delivery is not confirmed by CertWatch.</p>
                                    @endif

                                    @if ($delivery->last_error_safe)
                                        <p class="mt-2 rounded-md border border-line bg-subtle/50 px-3 py-2 text-xs leading-5 text-ink-soft">
                                            <span class="font-semibold text-ink">Last recorded detail:</span> {{ $delivery->last_error_safe }}
                                        </p>
                                    @endif

                                    @if ($delivery->resolved_at)
                                        <p class="mt-2 text-xs leading-5 text-ink-muted">
                                            Resolved manually @if ($delivery->resolution_note): "{{ $delivery->resolution_note }}"@else without a note.@endif
                                        </p>
                                    @endif
                                </div>

                                @if ($needsResolution)
                                    <div class="w-full shrink-0 rounded-md border border-warn-line bg-warn-soft/40 p-3 lg:w-80">
                                        <p class="text-xs font-semibold text-warn">Manual resolution required</p>
                                        <p class="mt-1 text-xs leading-5 text-ink-soft">
                                            CertWatch could not confirm whether the mail server accepted this message. Check the recipient inbox and mail server logs before deciding.
                                        </p>
                                        <label for="resolution-note-{{ $delivery->id }}" class="mt-2.5 block text-xs font-medium text-ink">Note (optional)</label>
                                        <input
                                            id="resolution-note-{{ $delivery->id }}"
                                            type="text"
                                            wire:model="resolutionNotes.{{ $delivery->id }}"
                                            maxlength="480"
                                            placeholder="e.g. found in inbox, or not received"
                                            class="cw-input mt-1 !py-1.5 text-xs"
                                            autocomplete="off"
                                        />
                                        <div class="mt-2.5 flex flex-col gap-2">
                                            <x-ui.button
                                                size="sm"
                                                variant="secondary"
                                                wire:click="resolveUnknown({{ $delivery->id }}, 'resolve')"
                                                wire:loading.attr="disabled"
                                                wire:target="resolveUnknown({{ $delivery->id }}, 'resolve')"
                                            >
                                                <x-ui.icon name="check" class="h-3.5 w-3.5" />
                                                Mark resolved — do not retry
                                            </x-ui.button>
                                            <x-ui.button
                                                size="sm"
                                                variant="danger-ghost"
                                                wire:click="resolveUnknown({{ $delivery->id }}, 'retry')"
                                                wire:confirm="Retry this delivery? The recipient may receive a duplicate email if the original message was in fact delivered."
                                                wire:loading.attr="disabled"
                                                wire:target="resolveUnknown({{ $delivery->id }}, 'retry')"
                                            >
                                                <x-ui.icon name="refresh" class="h-3.5 w-3.5" />
                                                Retry delivery (may duplicate)
                                            </x-ui.button>
                                        </div>
                                    </div>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>

                <x-ui.pagination :paginator="$deliveries" label="deliveries" />
            @endif
        </x-ui.card>
    </section>
</div>
