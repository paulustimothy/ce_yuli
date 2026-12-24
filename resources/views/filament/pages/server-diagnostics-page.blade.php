<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Hasil Pemeriksaan</x-slot>
        <x-slot name="description">
            Pemeriksaan hanya berjalan saat tombol "Jalankan Cek" ditekan agar tidak membebani server.
        </x-slot>

        @if (! $hasRun)
            <p class="text-sm text-gray-500">
                Belum ada pemeriksaan dijalankan pada sesi ini. Klik <strong>Jalankan Cek</strong> di kanan atas untuk memulai.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-700">
                            <th class="py-2 pr-4 font-semibold">Kategori</th>
                            <th class="py-2 pr-4 font-semibold">Pemeriksaan</th>
                            <th class="py-2 pr-4 font-semibold">Status</th>
                            <th class="py-2 pr-4 font-semibold">Nilai</th>
                            <th class="py-2 font-semibold">Keterangan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($results as $row)
                            @php
                                $badgeColor = match ($row['status']) {
                                    'ok' => 'success',
                                    'warning' => 'warning',
                                    'fail' => 'danger',
                                    'unknown' => 'gray',
                                    default => 'info',
                                };
                                $badgeText = match ($row['status']) {
                                    'ok' => 'OK',
                                    'warning' => 'Peringatan',
                                    'fail' => 'Gagal',
                                    'unknown' => 'Tidak dapat dicek',
                                    default => 'Info',
                                };
                            @endphp
                            <tr>
                                <td class="py-2 pr-4 whitespace-nowrap text-gray-600 dark:text-gray-300">{{ $row['group'] }}</td>
                                <td class="py-2 pr-4 font-medium">{{ $row['label'] }}</td>
                                <td class="py-2 pr-4 whitespace-nowrap">
                                    <x-filament::badge :color="$badgeColor">{{ $badgeText }}</x-filament::badge>
                                </td>
                                <td class="py-2 pr-4 break-all">{{ $row['value'] }}</td>
                                <td class="py-2 text-gray-600 dark:text-gray-300">{{ $row['detail'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
