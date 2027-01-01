@props([
    'label' => null,
    'name' => null,
    'id' => null,
])

<label for="{{ $id ?? '' }}" class="select-none flex cursor-pointer items-center space-x-2 text-sm font-medium text-neutral-600 dark:text-neutral-400">
    <input
        type="checkbox"
        {{ $attributes->whereStartsWith('wire:model') }}
        id="{{ $id ?? '' }}"
        name="{{ $name ?? '' }}"
        style="appearance: auto; accent-color: {{ config('devdojo.auth.appearance.color.button') }}; width: 1.25rem; height: 1.25rem; flex: 0 0 auto;"
    >
    <span>{{ $label ?? '' }}</span>
</label>
