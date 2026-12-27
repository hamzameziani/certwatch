@props([
    'name',
    'label',
    'checked' => false,
    'hint' => null,
    'disabled' => false,
])

@php
    $id = $attributes->get('id', $name);
    $error = $errors->first($name) ?: null;
    $bound = $attributes->whereStartsWith('wire:model')->isNotEmpty();
    $isChecked = $bound ? false : (bool) old($name, $checked);
    $describedBy = trim(($hint ? $id.'-hint ' : '').($error ? $id.'-error' : ''));
@endphp

<div {{ $attributes->only('class')->merge(['class' => '']) }}>
    <div class="flex items-start gap-2.5">
        <input
            id="{{ $id }}"
            name="{{ $name }}"
            type="checkbox"
            value="1"
            @unless ($bound) @if ($isChecked) checked @endif @endunless
            @if ($disabled) disabled aria-disabled="true" @endif
            @if ($error) aria-invalid="true" @endif
            @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
            {{ $attributes->except(['class', 'id'])->merge(['class' => 'mt-0.5 h-4 w-4 shrink-0 rounded border-line-strong bg-void text-brand accent-[#2dd4bf] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand disabled:opacity-50']) }}
        />
        <div class="min-w-0">
            <label for="{{ $id }}" class="text-sm font-medium text-ink">{{ $label }}</label>
            @if ($hint)
                <p id="{{ $id }}-hint" class="cw-hint !mt-0.5">{{ $hint }}</p>
            @endif
            @if ($error)
                <p id="{{ $id }}-error" class="cw-error">{{ $error }}</p>
            @endif
        </div>
    </div>
</div>
