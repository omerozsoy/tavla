<?php

return [
    // Python yorumlayıcı (ML pipeline). Sunucuda venv yolu verilir.
    'python' => env('VIDEO_PYTHON', 'python3'),

    // fmgammon/reconstruct/pointreader.onnx'in bulunduğu dizin (recognition servisi gibi ayrı provizyon).
    'yenimodel_path' => env('VIDEO_YENIMODEL_PATH', ''),
];
