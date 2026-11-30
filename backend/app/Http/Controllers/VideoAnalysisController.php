<?php

namespace App\Http\Controllers;

use App\Models\VideoJob;
use App\Support\VideoFrame;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class VideoAnalysisController extends Controller
{
    /** Video yükle -> kaydet + ffmpeg kare çıkar -> VideoJob (geometri oturtmaya hazır). */
    public function store(Request $request, VideoFrame $frame)
    {
        $data = $request->validate([
            'video' => [
                'required', 'file',
                'mimetypes:video/mp4,video/x-msvideo,video/quicktime,video/x-matroska',
                'max:512000',   // 500 MB (KB cinsi)
            ],
            'match_length' => [
                'required', 'integer', 'between:1,25',
                function (string $attr, mixed $value, \Closure $fail) {
                    if ((int) $value % 2 === 0) {
                        $fail('Maç uzunluğu tek sayı olmalı (1–25).');
                    }
                },
            ],
            'title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'winner' => ['sometimes', 'nullable', 'string', 'max:60'],
            'loser' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);

        $path = $request->file('video')->store('video-analysis', 'local');
        $framePath = $frame->extract(Storage::disk('local')->path($path));

        $job = VideoJob::create([
            'user_id' => $request->user()->id,
            'title' => $data['title'] ?? null,
            'winner' => $data['winner'] ?? null,
            'loser' => $data['loser'] ?? null,
            'match_length' => $data['match_length'],
            'path' => $path,
            'frame_path' => $framePath,
            'status' => VideoJob::UPLOADED,
        ]);

        return response()->json([
            'id' => $job->id,
            'status' => $job->status,
            'frame_url' => $framePath ? "/api/video/{$job->id}/frame" : null,
        ], 201);
    }
}
