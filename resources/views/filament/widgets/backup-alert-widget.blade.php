@php
    $alert = $this->getAlertData();
@endphp

<x-filament-widgets::widget>
    @if ($alert['show'])
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="danger">
            <x-slot name="heading">
                {{ $alert['heading'] }}
            </x-slot>

            <x-slot name="description">
                {{ $alert['description'] }}
            </x-slot>

            <x-slot name="afterHeader">
                <x-filament::button
                    color="warning"
                    icon="heroicon-o-arrow-down-tray"
                    wire:click="runBackupNow"
                    wire:loading.attr="disabled"
                >
                    Backup sekarang
                </x-filament::button>
            </x-slot>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
