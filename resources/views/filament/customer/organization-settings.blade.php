<x-filament-panels::page>
    <x-filament::section :heading="__('Organization details')">
        <form class="fi-sc-form" wire:submit="save">
            {{ $this->form }}

            <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="save">
                {{ __('Save changes') }}
            </x-filament::button>
        </form>
    </x-filament::section>
</x-filament-panels::page>
