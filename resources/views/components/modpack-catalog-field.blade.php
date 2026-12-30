@php
    // The release, Egg, confirmation and plan checks are stored in hidden
    // fields, which have no place to show an error. Show them on this field
    // so a refused Next explains itself and the wizard scrolls here.
    $statePath = $getStatePath();
    $statePrefix = str_contains($statePath, '.') ? \Illuminate\Support\Str::beforeLast($statePath, '.').'.' : '';
    $relatedErrors = collect([$statePath, ...array_map(
        static fn (string $name): string => $statePrefix.$name,
        ['mm_version', 'mm_egg', 'mm_confirm_compatibility', 'mm_guard'],
    )])->flatMap(static fn (string $path): array => $errors->get($path))->unique()->values()->all();
@endphp
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field" :error-messages="$relatedErrors === [] ? null : $relatedErrors">
    @if ($mode === \Kazaminosuke\ModManager\Filament\Components\ModpackCatalogTable::MODE_SERVER)
        <div role="status">
            <span class="text-sm" wire:loading.delay wire:target="selectModpackRelease" style="display: none;">
                {{ __('pelican-mod-manager::strings.modpack_updates.preparing_preview') }}
            </span>
        </div>
    @else
        {{-- Install in the plan modal sets these fields one request at a time
             before the wizard moves on, which can take a few seconds. --}}
        <div role="status">
            <span
                class="text-sm"
                wire:loading.delay
                wire:target="{{ implode(',', array_filter([$statePath, $versionStatePath ?? null, $eggStatePath ?? null, $confirmStatePath ?? null])) }}"
                style="display: none;"
            >
                {{ __('pelican-mod-manager::strings.modpack_updates.applying_selection') }}
            </span>
        </div>
    @endif

    @livewire('pelican-mod-manager.modpack-catalog-table', [
        'mode' => $mode,
        'provider' => $provider,
        'query' => $query,
        'minecraft' => $minecraft,
        'loader' => $loader,
        'serverId' => $serverId,
        'selectedKey' => $getState(),
        'selectedVersion' => $selectedVersion,
        'targetStatePath' => $getStatePath(),
        'titleStatePath' => $titleStatePath,
        'versionStatePath' => $versionStatePath,
        'eggStatePath' => $eggStatePath ?? null,
        'confirmStatePath' => $confirmStatePath ?? null,
    ], key($tableKey))
</x-dynamic-component>
