@props([
    'name',
    'label',
    'type' => 'text',
    'value' => null,
    'hint' => null,
    'required' => false,
    'disabled' => false,
    'placeholder' => '',
    'viewable' => false,
])

@php
    $id = $attributes->get('id', $name);
    $error = $errors->first($name) ?: null;
    $bound = $attributes->whereStartsWith('wire:model')->isNotEmpty();
    $describedBy = trim(($hint ? $id.'-hint ' : '').($error ? $id.'-error' : ''));
    $revealable = $viewable && $type === 'password';
@endphp

<div {{ $attributes->only('class')->merge(['class' => '']) }}>
    <label for="{{ $id }}" class="cw-label">
        {{ $label }}
        @if ($required)
            <span class="text-danger-strong" aria-hidden="true">*</span>
            <span class="sr-only">(required)</span>
        @endif
    </label>

    @if ($revealable)
        <div class="relative" x-data="{ visible: false }">
            <input
                id="{{ $id }}"
                name="{{ $name }}"
                type="password"
                x-bind:type="visible ? 'text' : 'password'"
                @unless ($bound) value="{{ $value ?? old($name) }}" @endunless
                placeholder="{{ $placeholder }}"
                @if ($required) required @endif
                @if ($disabled) disabled aria-disabled="true" @endif
                @if ($error) aria-invalid="true" @endif
                @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
                {{ $attributes->except(['class', 'id'])->merge(['class' => 'cw-input pr-10']) }}
            />
            <button
                type="button"
                x-on:click="visible = !visible"
                class="absolute inset-y-0 right-0 flex w-10 items-center justify-center rounded-r-lg text-ink-muted transition-colors hover:text-ink focus-visible:outline-offset-[-2px]"
                x-bind:aria-label="visible ? 'Hide password' : 'Show password'"
                aria-label="Show password"
                x-bind:aria-pressed="visible.toString()"
                aria-pressed="false"
            >
                <x-ui.icon name="eye" class="h-[1.05rem] w-[1.05rem]" x-show="! visible" />
                <x-ui.icon name="eye-off" class="h-[1.05rem] w-[1.05rem]" x-show="visible" x-cloak />
            </button>
        </div>
    @else
        <input
            id="{{ $id }}"
            name="{{ $name }}"
            type="{{ $type }}"
            @unless ($bound) value="{{ $value ?? old($name) }}" @endunless
            placeholder="{{ $placeholder }}"
            @if ($required) required @endif
            @if ($disabled) disabled aria-disabled="true" @endif
            @if ($error) aria-invalid="true" @endif
            @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
            {{ $attributes->except(['class', 'id'])->merge(['class' => 'cw-input']) }}
        />
    @endif

    @if ($hint)
        <p id="{{ $id }}-hint" class="cw-hint">{{ $hint }}</p>
    @endif

    @if ($error)
        <p id="{{ $id }}-error" class="cw-error">{{ $error }}</p>
    @endif
</div>
