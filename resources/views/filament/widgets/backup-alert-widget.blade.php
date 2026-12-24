@php
    $alert = $this->getAlertData();
@endphp

<x-filament-widgets::widget>
    @if ($alert['show'])
        <div class="space-y-4">
            @if ($alert['show_backup_button'])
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

            @foreach ($alert['notices'] as $notice)
                <x-filament::section icon="heroicon-o-exclamation-circle" :icon-color="$notice['color']">
                    <x-slot name="heading">
                        {{ $notice['heading'] }}
                    </x-slot>

                    <x-slot name="description">
                        {{ $notice['description'] }}
                    </x-slot>
                </x-filament::section>
            @endforeach
        </div>
    @endif
</x-filament-widgets::widget>
