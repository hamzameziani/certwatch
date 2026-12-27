@props([
    'name',
    'label',
    'options' => [],
    'selected' => null,
    'hint' => null,
    'required' => false,
    'disabled' => false,
    'placeholder' => null,
])

@php
    $id = $attributes->get('id', $name);
    $error = $errors->first($name) ?: null;
    $bound = $attributes->whereStartsWith('wire:model')->isNotEmpty();
    $current = $bound ? null : (string) old($name, $selected ?? '');
    $describedBy = trim(($hint ? $id.'-hint ' : '').($error ? $id.'-error' : ''));
@endphp

<div {{ $attributes->only('class')->merge(['class' => '']) }}>
    <label for="{{ $id }}" class="cw-label">
        {{ $label }}
        @if ($required)
            <span class="text-danger-strong" aria-hidden="true">*</span>
            <span class="sr-only">(required)</span>
        @endif
    </label>

    <select
        id="{{ $id }}"
        name="{{ $name }}"
        @if ($required) required @endif
        @if ($disabled) disabled aria-disabled="true" @endif
        @if ($error) aria-invalid="true" @endif
        @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
        {{ $attributes->except(['class', 'id'])->merge(['class' => 'cw-input']) }}
    >
        @if ($placeholder !== null)
            <option value="">{{ $placeholder }}</option>
        @endif
        @foreach ($options as $optionValue => $optionLabel)
            <option value="{{ $optionValue }}" @if (! $bound && $current === (string) $optionValue) selected @endif>{{ $optionLabel }}</option>
        @endforeach
    </select>

    @if ($hint)
        <p id="{{ $id }}-hint" class="cw-hint">{{ $hint }}</p>
    @endif

    @if ($error)
        <p id="{{ $id }}-error" class="cw-error">{{ $error }}</p>
    @endif
</div>
