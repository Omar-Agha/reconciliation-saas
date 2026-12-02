<x-filament-panels::page>
    <x-filament::section :heading="$name" :description="__('Your access is :role.', ['role' => $role])">
        <x-filament::empty-state
            :contained="false"
            :heading="__('No reconciliation activity yet')"
            heading-tag="h3"
            :description="__('Financial activity will appear here when data sources and reconciliation are available.')"
            :icon="\Filament\Support\Icons\Heroicon::OutlinedDocumentMagnifyingGlass"
        />
    </x-filament::section>
</x-filament-panels::page>
