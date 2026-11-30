<?php

return [
    // Python yorumlayıcı (ML pipeline). Sunucuda venv yolu verilir.
    'python' => env('VIDEO_PYTHON', 'python3'),

    // fmgammon/reconstruct/pointreader.onnx'in bulunduğu dizin (recognition servisi gibi ayrı provizyon).
    'yenimodel_path' => env('VIDEO_YENIMODEL_PATH', ''),

    // İnceleme oynatıcısı için web-optimize kopya: downscale yüksekliği (admin tahtayı OKUMALI -> 720),
    // ses atma (transkript doğrulamada gereksiz + boyut/gizlilik), eski video dosyası saklama süresi.
    'optimize_height' => (int) env('VIDEO_OPTIMIZE_HEIGHT', 720),
    'optimize_drop_audio' => (bool) env('VIDEO_OPTIMIZE_DROP_AUDIO', true),
    'retention_days' => (int) env('VIDEO_RETENTION_DAYS', 30),
];
