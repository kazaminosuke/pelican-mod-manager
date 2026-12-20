<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @if ($mode === \Kazaminosuke\ModManager\Filament\Components\ModpackCatalogTable::MODE_SERVER)
        <div role="status">
            <span class="text-sm" wire:loading.delay wire:target="selectModpackRelease" style="display: none;">
                {{ __('pelican-mod-manager::strings.modpack_updates.preparing_preview') }}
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
