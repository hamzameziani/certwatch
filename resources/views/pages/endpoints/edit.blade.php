<?php

use App\Models\Endpoint;
use App\Services\Endpoints\EndpointService;
use App\Support\Format;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Edit endpoint')] class extends Component
{
    public Endpoint $endpoint;

    public string $label = '';

    public string $check_interval_minutes = '60';

    public bool $enabled = true;

    public string $tags = '';

    public string $notes = '';

    public function mount(Endpoint $endpoint): void
    {
        // Ownership is enforced as a 404 so other accounts cannot probe endpoint IDs.
        abort_unless($endpoint->user_id === auth()->id(), 404);

        $this->endpoint = $endpoint;
        Gate::authorize('update', $this->endpoint);

        $this->label = $this->endpoint->label ?? '';
        $this->check_interval_minutes = (string) $this->endpoint->check_interval_minutes;
        $this->enabled = $this->endpoint->enabled;
        $this->tags = implode(', ', $this->endpoint->normalizedTags());
        $this->notes = $this->endpoint->notes ?? '';
    }

    public function save(EndpointService $service): void
    {
        $endpoint = auth()->user()->endpoints()->findOrFail($this->endpoint->id);
        Gate::authorize('update', $endpoint);

        $endpoint = $service->update($endpoint, [
            'label' => $this->label,
            'check_interval_minutes' => $this->check_interval_minutes,
            'enabled' => $this->enabled,
            'tags' => $this->tags,
            'notes' => $this->notes,
        ]);

        session()->flash('status', 'Endpoint settings saved.');

        $this->redirectRoute('endpoints.show', ['endpoint' => $endpoint], navigate: true);
    }

    public function delete(EndpointService $service): void
    {
        $endpoint = auth()->user()->endpoints()->findOrFail($this->endpoint->id);
        Gate::authorize('delete', $endpoint);

        $service->delete($endpoint);

        session()->flash('status', 'Endpoint deleted along with its check history, alert delivery history and incident state.');

        $this->redirectRoute('endpoints.index', navigate: true);
    }

    public function with(): array
    {
        $intervals = [];

        foreach ((array) config('certwatch.intervals', [15, 30, 60, 360, 1440]) as $minutes) {
            $intervals[(string) $minutes] = Format::interval((int) $minutes);
        }

        return [
            'intervalOptions' => $intervals,
        ];
    }
};
?>

<div>
    <div class="mb-4">
        <a href="{{ route('endpoints.show', $endpoint) }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm font-medium text-ink-soft hover:text-ink">
            <x-ui.icon name="chevron-left" class="h-4 w-4" />
            Back to {{ $endpoint->displayName() }}
        </a>
    </div>

    <x-ui.page-header
        title="Edit endpoint"
        description="Change the label, check interval or paused state. The monitored hostname and port are fixed."
        eyebrow="Endpoint settings"
    />

    <div class="grid gap-6 lg:grid-cols-[1.3fr_0.7fr] lg:items-start">
        <x-ui.card>
            <form wire:submit="save" class="space-y-5" novalidate>
                <div>
                    <p class="cw-label">Target (immutable)</p>
                    <div class="flex flex-wrap items-center gap-2 rounded-md border border-line bg-subtle/60 px-3 py-2.5">
                        <span class="cw-mono font-semibold text-ink">{{ $endpoint->target() }}</span>
                        <span class="rounded-full border border-line bg-surface px-2 py-0.5 text-xs font-medium text-ink-muted">Cannot be changed</span>
                    </div>
                    <p class="cw-hint">Hostname and port are fixed after creation so old results can never be attached to a different target. To monitor another target, delete this endpoint and add a new one.</p>
                </div>

                <x-ui.input
                    name="label"
                    label="Label (optional)"
                    wire:model="label"
                    maxlength="100"
                    placeholder="e.g. Company website"
                    hint="A short name to recognise this endpoint. Leave empty to show the hostname and port."
                    autocomplete="off"
                />

                <x-ui.select
                    name="check_interval_minutes"
                    label="Check interval"
                    :options="$intervalOptions"
                    wire:model="check_interval_minutes"
                    hint="Changing the interval reschedules the next check from the last completed check."
                    required
                />

                <x-ui.checkbox
                    name="enabled"
                    label="Monitoring enabled"
                    wire:model="enabled"
                    hint="Pausing stops scheduled checks. A check already in flight may still finish. Re-enabling schedules a check promptly. Pausing does not send a recovery email."
                />

                <div class="border-t border-line pt-5">
                    <x-ui.input
                        name="tags"
                        label="Tags (optional)"
                        wire:model="tags"
                        maxlength="220"
                        placeholder="production, payments"
                        hint="Comma-separated tags used to group and filter endpoints. Up to 8 tags, 24 characters each."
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

                <div class="flex flex-wrap items-center gap-2 border-t border-line pt-5">
                    <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">Save changes</span>
                        <span wire:loading wire:target="save">Saving…</span>
                    </x-ui.button>
                    <x-ui.button :href="route('endpoints.show', $endpoint)" variant="secondary" wire:navigate>Cancel</x-ui.button>
                </div>
            </form>
        </x-ui.card>

        <aside class="space-y-4">
            <x-ui.card>
                <h2 class="text-sm font-semibold text-ink">Current state</h2>
                <dl class="mt-3 space-y-2 text-sm">
                    <div class="flex justify-between gap-3">
                        <dt class="text-ink-muted">Monitoring</dt>
                        <dd class="font-medium text-ink">{{ $endpoint->enabled ? 'Enabled' : 'Paused' }}</dd>
                    </div>
                    <div class="flex justify-between gap-3">
                        <dt class="text-ink-muted">Last completed check</dt>
                        <dd class="text-right text-ink">
                            @if ($endpoint->last_checked_at)
                                <x-ui.time :value="$endpoint->last_checked_at" />
                            @else
                                Never
                            @endif
                        </dd>
                    </div>
                    <div class="flex justify-between gap-3">
                        <dt class="text-ink-muted">Next scheduled check</dt>
                        <dd class="text-right text-ink"><x-ui.time :value="$endpoint->next_check_at" /></dd>
                    </div>
                </dl>
            </x-ui.card>

            <x-ui.card class="border-danger-line">
                <h2 class="text-sm font-semibold text-danger-strong">Delete endpoint</h2>
                <p class="mt-2 text-sm leading-6 text-ink-muted">
                    Deleting permanently removes this endpoint, its check history, its alert delivery history, its threshold records and its incident state. Queued or running checks are abandoned without a result. No recovery email is sent. This cannot be undone.
                </p>
                <div class="mt-4">
                    <x-ui.button
                        variant="danger-ghost"
                        wire:click="delete"
                        wire:confirm="Delete {{ $endpoint->displayName() }} and all of its history? This cannot be undone."
                        wire:loading.attr="disabled"
                        wire:target="delete"
                    >
                        <x-ui.icon name="trash" class="h-4 w-4" />
                        <span wire:loading.remove wire:target="delete">Delete endpoint…</span>
                        <span wire:loading wire:target="delete">Deleting…</span>
                    </x-ui.button>
                </div>
            </x-ui.card>
        </aside>
    </div>
</div>
