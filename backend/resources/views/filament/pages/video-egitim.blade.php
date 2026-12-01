<x-filament-panels::page>
    @php($s = $this->stats())
    @php($rows = $this->rows())

    {{-- Döngü özeti --}}
    <div style="border:1px solid {{ $s['pending'] > 0 ? '#16a34a' : '#e5e7eb' }};border-radius:12px;padding:16px;background:{{ $s['pending'] > 0 ? '#f0fdf4' : '#fff' }}">
        <div style="display:flex;align-items:baseline;gap:10px;flex-wrap:wrap">
            <span style="font-size:26px;font-weight:800;color:{{ $s['pending'] > 0 ? '#15803d' : '#1b2730' }}">{{ $s['pending'] }}</span>
            <span style="font-size:14px;color:#6b7280">düzeltilmiş video eğitime hazır (crop bekliyor)</span>
            <span style="margin-left:auto;font-size:12px;color:#6b7280">Aktarılmış: <b>{{ $s['trained'] }}</b></span>
        </div>
        <div style="margin-top:8px;font-size:12px;color:#6b7280">
            İncele'de hamle düzelt → burada birikir → <b>Crop Üret</b> (eğitim seti) → <b>Yeniden Eğit</b> (point-reader).
        </div>
    </div>

    {{-- Aksiyonlar --}}
    <div style="display:flex;gap:16px;align-items:flex-end;flex-wrap:wrap;margin-top:4px">
        <button type="button" wire:click="cropUret"
            wire:confirm="{{ $s['pending'] }} düzeltilmiş video crop'a aktarılsın mı? (training kuyruğunda çalışır)"
            wire:loading.attr="disabled" wire:target="cropUret" @disabled($s['pending'] === 0)
            style="height:40px;padding:0 22px;border-radius:9px;border:0;background:{{ $s['pending'] === 0 ? '#9ca3af' : '#15803d' }};color:#fff;font-size:14px;font-weight:700;cursor:{{ $s['pending'] === 0 ? 'not-allowed' : 'pointer' }}">
            ✂️ Crop Üret
        </button>

        <div style="display:flex;flex-direction:column;gap:4px">
            <label style="font-size:12px;color:#6b7280;font-weight:600">Retrain eşiği (held-out dolu-nokta acc)</label>
            <div style="display:flex;gap:8px;align-items:center">
                <input type="number" step="0.01" min="0" max="1" wire:model="threshold"
                    style="height:38px;width:110px;border-radius:8px;border:1px solid #d1d5db;padding:0 10px;font-size:14px"/>
                <button type="button" wire:click="retrain"
                    wire:confirm="Point-reader yeniden eğitilsin mi? (saatler sürebilir; aday canlıdan kötüyse KURULMAZ)"
                    wire:loading.attr="disabled" wire:target="retrain"
                    style="height:38px;padding:0 18px;border-radius:8px;border:0;background:#1d4ed8;color:#fff;font-size:13px;font-weight:700;cursor:pointer">
                    🎓 Yeniden Eğit
                </button>
            </div>
        </div>
        <span wire:loading wire:target="cropUret,retrain" style="font-size:12px;color:#6b7280">Kuyruğa alınıyor…</span>
    </div>

    {{-- Bekleyen video'lar --}}
    <div style="margin-top:8px;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden">
        <div style="padding:10px 14px;background:#f9fafb;font-size:13px;font-weight:700;border-bottom:1px solid #e5e7eb">
            Eğitime hazır düzeltilmiş video'lar ({{ count($rows) }})
        </div>
        @if (count($rows) === 0)
            <div style="padding:20px;text-align:center;color:#6b7280;font-size:13px">Bekleyen yok. Video Analiz → İncele'de düzelt → burada birikir.</div>
        @else
            <table style="width:100%;border-collapse:collapse;font-size:13px">
                <thead>
                    <tr style="text-align:left;color:#6b7280;background:#fff">
                        <th style="padding:8px 14px;border-bottom:1px solid #f0f0f0">#</th>
                        <th style="padding:8px 14px;border-bottom:1px solid #f0f0f0">Kullanıcı</th>
                        <th style="padding:8px 14px;border-bottom:1px solid #f0f0f0">Başlık</th>
                        <th style="padding:8px 14px;border-bottom:1px solid #f0f0f0">Uzunluk</th>
                        <th style="padding:8px 14px;border-bottom:1px solid #f0f0f0">Sürüm</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td style="padding:8px 14px;border-bottom:1px solid #f7f7f7">{{ $row['id'] }}</td>
                            <td style="padding:8px 14px;border-bottom:1px solid #f7f7f7">{{ $row['user'] }}</td>
                            <td style="padding:8px 14px;border-bottom:1px solid #f7f7f7">{{ $row['title'] }}</td>
                            <td style="padding:8px 14px;border-bottom:1px solid #f7f7f7">{{ $row['len'] }}</td>
                            <td style="padding:8px 14px;border-bottom:1px solid #f7f7f7">v{{ $row['version'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
</x-filament-panels::page>
