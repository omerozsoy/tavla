<x-filament-panels::page>
    @php($s = $this->stats())
    @php($rows = $this->rows())

    {{-- İlerleme + gönderilmiş (stat kartları) --}}
    <div class="grid gap-6 sm:grid-cols-2">
        <div class="rounded-xl bg-white p-6 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="flex items-center justify-between">
                <span class="text-sm font-medium text-gray-500 dark:text-gray-400">Eğitime hazır (bekliyor)</span>
                <x-filament::badge :color="$s['ready'] ? 'success' : 'warning'" :icon="$s['ready'] ? 'heroicon-m-check-circle' : 'heroicon-m-clock'">
                    {{ $s['ready'] ? 'limit doldu' : max(0, $s['limit'] - $s['pending']).' kaldı' }}
                </x-filament::badge>
            </div>
            <div class="mt-2 flex items-baseline gap-1.5">
                <span class="text-3xl font-bold tracking-tight text-gray-950 dark:text-white">{{ $s['pending'] }}</span>
                <span class="text-sm text-gray-500 dark:text-gray-400">/ {{ $s['limit'] }}</span>
            </div>
            <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                <div @class(['h-full rounded-full', 'bg-success-500' => $s['ready'], 'bg-warning-500' => ! $s['ready']]) style="width: {{ $s['pct'] }}%"></div>
            </div>
        </div>

        <div class="rounded-xl bg-white p-6 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="flex items-center justify-between">
                <span class="text-sm font-medium text-gray-500 dark:text-gray-400">Gönderilmiş</span>
                <x-filament::badge color="gray" icon="heroicon-m-check-badge">eğitime</x-filament::badge>
            </div>
            <div class="mt-2 text-3xl font-bold tracking-tight text-gray-950 dark:text-white">{{ $s['sent'] }}</div>
            <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">Bugüne dek eğitime gönderilmiş etiket</div>
        </div>
    </div>

    {{-- Limit + Eğitime Gönder --}}
    <x-filament::section>
        <x-slot name="heading">Eğitim gönderimi</x-slot>
        <x-slot name="description">Etiketli (foto → doğru konum) çiftleri recognition eğitim setine dök.</x-slot>

        <div class="flex flex-col gap-6 sm:flex-row sm:items-end sm:justify-between">
            <div class="space-y-2">
                <div class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Eğitim limiti</div>
                <div class="flex items-end gap-2">
                    <div class="w-32">
                        <x-filament::input.wrapper>
                            <x-filament::input type="number" min="1" wire:model="limit" />
                        </x-filament::input.wrapper>
                    </div>
                    <x-filament::button color="gray" icon="heroicon-m-bookmark-square" wire:click="saveLimit">Kaydet</x-filament::button>
                </div>
            </div>

            <div class="space-y-2">
                <div class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Gönder</div>
                <x-filament::button
                    color="success"
                    icon="heroicon-m-academic-cap"
                    wire:click="sendToTraining"
                    wire:confirm="{{ $s['ready'] ? $s['pending'].' etiket eğitime gönderilsin mi?' : 'Limitin ALTINDASIN ('.$s['pending'].'/'.$s['limit'].'). Yine de '.$s['pending'].' etiketi göndermek istiyor musun?' }}"
                    wire:loading.attr="disabled"
                    wire:target="sendToTraining"
                    :disabled="$s['pending'] === 0"
                >
                    Eğitime Gönder ({{ $s['pending'] }})
                </x-filament::button>
            </div>
        </div>

        <div wire:loading wire:target="sendToTraining,saveLimit" class="mt-4 flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
            <x-filament::loading-indicator class="h-4 w-4" /> İşleniyor…
        </div>
    </x-filament::section>

    {{-- Bekleyen etiketler --}}
    <x-filament::section>
        <x-slot name="heading">
            <span class="inline-flex items-center gap-2">Gönderilmeyi bekleyen etiketler <x-filament::badge>{{ count($rows) }}</x-filament::badge></span>
        </x-slot>

        @if (count($rows) === 0)
            <div class="flex flex-col items-center gap-3 py-10 text-center">
                <x-filament::icon icon="heroicon-o-inbox" class="h-10 w-10 text-gray-300 dark:text-gray-600" />
                <p class="text-sm text-gray-500 dark:text-gray-400">Bekleyen etiket yok. Foto Analizleri'nde düzelt/onayla → burada birikir.</p>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                            <th class="px-3 py-2 text-start font-medium">#</th>
                            <th class="px-3 py-2 text-start font-medium">Kullanıcı</th>
                            <th class="px-3 py-2 text-start font-medium">Durum</th>
                            <th class="px-3 py-2 text-start font-medium">Bildirildi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="px-3 py-2.5 text-gray-500 dark:text-gray-400">{{ $row['id'] }}</td>
                                <td class="px-3 py-2.5 font-medium text-gray-950 dark:text-white">{{ $row['user'] }}</td>
                                <td class="px-3 py-2.5"><x-filament::badge :color="$row['status'] === 'otomatik doğru' ? 'info' : 'success'" size="sm">{{ $row['status'] }}</x-filament::badge></td>
                                <td class="px-3 py-2.5 text-gray-500 dark:text-gray-400">{{ $row['reported_at'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
