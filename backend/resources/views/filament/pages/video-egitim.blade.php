<x-filament-panels::page>
    @php($s = $this->stats())
    @php($rows = $this->rows())

    {{-- Döngü akışı ipucu --}}
    <x-filament::section>
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-gray-500 dark:text-gray-400">
            <span class="font-medium text-gray-700 dark:text-gray-300">Döngü</span>
            <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 text-gray-400" />
            <span>İncele'de düzelt</span>
            <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 text-gray-400" />
            <span>Crop Üret</span>
            <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 text-gray-400" />
            <span>Yeniden Eğit</span>
            <span class="ms-auto text-xs text-gray-400 dark:text-gray-500">Kalkan: aday canlıdan kötüyse kurulmaz.</span>
        </div>
    </x-filament::section>

    {{-- Stat kartları --}}
    <div class="grid gap-6 sm:grid-cols-2">
        <div class="rounded-xl bg-white p-6 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="flex items-center justify-between">
                <span class="text-sm font-medium text-gray-500 dark:text-gray-400">Eğitime hazır</span>
                <x-filament::badge :color="$s['pending'] > 0 ? 'success' : 'gray'" icon="heroicon-m-film">
                    {{ $s['pending'] > 0 ? 'işlenebilir' : 'boş' }}
                </x-filament::badge>
            </div>
            <div class="mt-3 text-3xl font-bold tracking-tight text-gray-950 dark:text-white">{{ $s['pending'] }}</div>
            <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">İncele'de düzeltilmiş, crop'a aktarılmamış video</div>
        </div>

        <div class="rounded-xl bg-white p-6 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="flex items-center justify-between">
                <span class="text-sm font-medium text-gray-500 dark:text-gray-400">Aktarıldı</span>
                <x-filament::badge color="gray" icon="heroicon-m-check-circle">crop üretildi</x-filament::badge>
            </div>
            <div class="mt-3 text-3xl font-bold tracking-tight text-gray-950 dark:text-white">{{ $s['trained'] }}</div>
            <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">Eğitim setine dönüştürülmüş düzeltme</div>
        </div>
    </div>

    {{-- Pipeline aksiyonları --}}
    <x-filament::section>
        <x-slot name="heading">Pipeline</x-slot>
        <x-slot name="description">Düzeltmeleri eğitim verisine (crop) dönüştür, sonra point-reader'ı yeniden eğit.</x-slot>

        <div class="flex flex-col gap-6 sm:flex-row sm:items-end sm:justify-between">
            <div class="space-y-2">
                <div class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">1 · Eğitim verisi</div>
                <x-filament::button
                    color="success"
                    icon="heroicon-m-scissors"
                    wire:click="cropUret"
                    wire:confirm="{{ $s['pending'] }} düzeltilmiş video crop'a aktarılsın mı? (training kuyruğunda çalışır)"
                    wire:loading.attr="disabled"
                    wire:target="cropUret"
                    :disabled="$s['pending'] === 0"
                >
                    Crop Üret ({{ $s['pending'] }})
                </x-filament::button>
            </div>

            <div class="space-y-2">
                <div class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">2 · Model</div>
                <div class="flex items-end gap-2">
                    <div class="w-32">
                        <x-filament::input.wrapper>
                            <x-slot name="prefix">eşik</x-slot>
                            <x-filament::input type="number" step="0.01" min="0" max="1" wire:model="threshold" />
                        </x-filament::input.wrapper>
                    </div>
                    <x-filament::button
                        color="primary"
                        icon="heroicon-m-academic-cap"
                        wire:click="retrain"
                        wire:confirm="Point-reader yeniden eğitilsin mi? (saatler sürebilir; aday canlıdan kötüyse KURULMAZ)"
                        wire:loading.attr="disabled"
                        wire:target="retrain"
                    >
                        Yeniden Eğit
                    </x-filament::button>
                </div>
            </div>
        </div>

        <div wire:loading wire:target="cropUret,retrain" class="mt-4 flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
            <x-filament::loading-indicator class="h-4 w-4" />
            Kuyruğa alınıyor…
        </div>
    </x-filament::section>

    {{-- Bekleyen videolar --}}
    <x-filament::section>
        <x-slot name="heading">
            <span class="inline-flex items-center gap-2">
                Eğitime hazır video'lar
                <x-filament::badge>{{ count($rows) }}</x-filament::badge>
            </span>
        </x-slot>

        @if (count($rows) === 0)
            <div class="flex flex-col items-center gap-3 py-10 text-center">
                <x-filament::icon icon="heroicon-o-inbox" class="h-10 w-10 text-gray-300 dark:text-gray-600" />
                <p class="text-sm text-gray-500 dark:text-gray-400">Bekleyen yok. Video Analiz → İncele'de düzelt → burada birikir.</p>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                            <th class="px-3 py-2 text-start font-medium">#</th>
                            <th class="px-3 py-2 text-start font-medium">Kullanıcı</th>
                            <th class="px-3 py-2 text-start font-medium">Başlık</th>
                            <th class="px-3 py-2 text-start font-medium">Uzunluk</th>
                            <th class="px-3 py-2 text-start font-medium">Sürüm</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="px-3 py-2.5 text-gray-500 dark:text-gray-400">{{ $row['id'] }}</td>
                                <td class="px-3 py-2.5 font-medium text-gray-950 dark:text-white">{{ $row['user'] }}</td>
                                <td class="px-3 py-2.5 text-gray-700 dark:text-gray-300">{{ $row['title'] }}</td>
                                <td class="px-3 py-2.5 text-gray-700 dark:text-gray-300">{{ $row['len'] }} puan</td>
                                <td class="px-3 py-2.5"><x-filament::badge color="gray" size="sm">v{{ $row['version'] }}</x-filament::badge></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
