<x-filament::tabs :label="__('exceptions.title')" style="flex-wrap:wrap;justify-content:center;max-inline-size:100%">
    @foreach ($this->getCachedTabs() as $key => $tab)
        <x-filament::tabs.item :active="$this->activeTab === $key" wire:click="$set('activeTab', '{{ $key }}')" wire:loading.attr="disabled">
            {{ $tab->getLabel() }}
        </x-filament::tabs.item>
    @endforeach
</x-filament::tabs>
