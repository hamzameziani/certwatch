<?php

use App\Services\Endpoints\EndpointService;
use App\Support\Format;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Add endpoint')] class extends Component
{
    public string $label = '';

    public string $hostname = '';

    public string $port = '443';

    public string $check_interval_minutes = '60';

    public bool $enabled = true;

    public string $tags = '';

    public string $notes = '';

    public function mount(): void
    {
        $this->port = (string) (config('certwatch.allowed_ports')[0] ?? 443);
        $this->check_interval_minutes = (string) config('certwatch.default_interval', 60);
    }

    public function save(EndpointService $service): void
    {
        $endpoint = $service->create(auth()->user(), [
            'label' => $this->label,
            'hostname' => $this->hostname,
            'port' => $this->port,
            'check_interval_minutes' => $this->check_interval_minutes,
            'enabled' => $this->enabled,
            'tags' => $this->tags,
            'notes' => $this->notes,
        ]);

        session()->flash('status', 'Endpoint added. The first check will run after the scheduler reserves it and a queue worker completes it.');

        $this->redirectRoute('endpoints.show', ['endpoint' => $endpoint], navigate: true);
    }

    public function with(): array
    {
        $ports = [];

        foreach ((array) config('certwatch.allowed_ports', [443, 8443]) as $port) {
            $ports[(string) $port] = $port === 443 ? '443 — HTTPS (standard)' : $port.' — allowed by server policy';
        }

        $intervals = [];

        foreach ((array) config('certwatch.intervals', [15, 30, 60, 360, 1440]) as $minutes) {
            $intervals[(string) $minutes] = Format::interval((int) $minutes);
        }

        return [
            'portOptions' => $ports,
            'intervalOptions' => $intervals,
            'allowedPorts' => implode(', ', (array) config('certwatch.allowed_ports', [443, 8443])),
            'defaultThresholds' => implode(', ', (array) config('certwatch.default_thresholds', [30, 14, 7, 1])),
        ];
    }
};
?>

<div>
    <div class="mb-4">
        <a href="{{ route('endpoints.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm font-medium text-ink-soft hover:text-ink">
            <x-ui.icon name="chevron-left" class="h-4 w-4" />
            Back to endpoints
        </a>
    </div>

    <x-ui.page-header
        title="Add endpoint"
        description="Monitor a publicly reachable hostname that serves TLS directly on an allowed port."
        eyebrow="New endpoint"
    />

    <div class="grid gap-6 lg:grid-cols-[1.3fr_0.7fr] lg:items-start">
        <x-ui.card>
            <form wire:submit="save" class="space-y-5" novalidate>
                <x-ui.input
                    name="label"
                    label="Label (optional)"
                    wire:model="label"
                    maxlength="100"
                    placeholder="e.g. Company website"
                    hint="A short name to recognise this endpoint. Defaults to the hostname and port."
                    autocomplete="off"
                />

                <x-ui.input
                    name="hostname"
                    label="Hostname"
                    wire:model="hostname"
                    placeholder="example.com"
                    hint="A public DNS name only — no scheme (https://), port, path, wildcard or IP address. One trailing dot is removed, uppercase and internationalized names are converted to lowercase ASCII."
                    autocomplete="off"
                    autocapitalize="none"
                    spellcheck="false"
                    required
                />

                <div class="grid gap-5 sm:grid-cols-2">
                    <x-ui.select
                        name="port"
                        label="Port"
                        :options="$portOptions"
                        wire:model="port"
                        hint="Allowed ports are set by the server administrator: {{ $allowedPorts }}."
                        required
                    />

                    <x-ui.select
                        name="check_interval_minutes"
                        label="Check interval"
                        :options="$intervalOptions"
                        wire:model="check_interval_minutes"
                        hint="The scheduler reserves due checks every minute; the worker may add a short delay."
                        required
                    />
                </div>

                <x-ui.checkbox
                    name="enabled"
                    label="Enable monitoring"
                    wire:model="enabled"
                    hint="When paused, no checks are scheduled and no alerts are generated."
                />

                <div class="border-t border-line pt-5">
                    <x-ui.input
                        name="tags"
                        label="Tags (optional)"
                        wire:model="tags"
                        maxlength="220"
                        placeholder="production, payments"
                        hint="Comma-separated tags used to group and filter endpoints. Up to 8 tags, 24 characters each; letters, numbers, spaces, hyphens, underscores and dots."
                        autocomplete="off"
                    />
                </div>

                <div>
                    <label for="notes" class="cw-label">Notes (optional)</label>
                    <textarea
                        id="notes"
                        name="notes"
                        wire:model="notes"
                        rows="3"
                        maxlength="2000"
                        placeholder="Renewal owner, maintenance window, or anything useful during an incident"
                        @if ($errors->has('notes')) aria-invalid="true" aria-describedby="notes-hint notes-error" @else aria-describedby="notes-hint" @endif
                        class="cw-input min-h-24 resize-y"
                    ></textarea>
                    <p id="notes-hint" class="cw-hint">Plain-text notes stored with the endpoint. Up to 2000 characters. Never shown to other accounts or sent in alert emails.</p>
                    @error('notes')
                        <p id="notes-error" class="cw-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="rounded-md border border-line bg-subtle/50 px-4 py-3 text-xs leading-5 text-ink-muted">
                    <p><span class="font-semibold text-ink-soft">Hostname and port cannot be changed later.</span> If you need a different target, delete this endpoint and add the new one.</p>
                </div>

                <div class="flex flex-wrap items-center gap-2 border-t border-line pt-5">
                    <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">Add endpoint</span>
                        <span wire:loading wire:target="save">Adding…</span>
                    </x-ui.button>
                    <x-ui.button :href="route('endpoints.index')" variant="secondary" wire:navigate>Cancel</x-ui.button>
                </div>
            </form>
        </x-ui.card>

        <aside class="space-y-4">
            <x-ui.card>
                <h2 class="text-sm font-semibold text-ink">What happens after you add it</h2>
                <ul class="mt-3 space-y-3 text-sm leading-6 text-ink-soft">
                    <li class="flex gap-2.5"><x-ui.icon name="clock" class="mt-1 h-4 w-4 shrink-0 text-brand" />The scheduler reserves the endpoint within about a minute and queues one check.</li>
                    <li class="flex gap-2.5"><x-ui.icon name="shield" class="mt-1 h-4 w-4 shrink-0 text-brand" />A worker resolves the hostname at check time and refuses to connect to private, loopback, link-local or otherwise non-public addresses.</li>
                    <li class="flex gap-2.5"><x-ui.icon name="check" class="mt-1 h-4 w-4 shrink-0 text-brand" />The certificate is observed and independently verified against the trusted CA store for the original hostname.</li>
                    <li class="flex gap-2.5"><x-ui.icon name="bell" class="mt-1 h-4 w-4 shrink-0 text-brand" />Alerts use your thresholds (default {{ $defaultThresholds }} days) and incident, recovery and certificate-change preferences.</li>
                </ul>
            </x-ui.card>

            <x-ui.card>
                <h2 class="text-sm font-semibold text-ink">Not monitored</h2>
                <p class="mt-2 text-sm leading-6 text-ink-muted">
                    CertWatch does not follow HTTP redirects, does not connect through proxies, does not accept IP addresses or single-label names, and does not check revocation (OCSP/CRL). It observes the certificate presented by the address contacted, not every server or region.
                </p>
            </x-ui.card>
        </aside>
    </div>
</div>
