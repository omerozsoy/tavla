<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VideoJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Video Maç Analizi YALNIZ ADMIN: UI gizlemesi (App.tsx) + route-admin-gate. Admin olmayan
// giriş yapmış kullanıcı doğrudan API'ye istek atsa da 403 almalı; misafir 401.
class VideoAdminGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_forbidden_on_all_video_routes(): void
    {
        $user = User::factory()->create(); // is_admin = false
        $job = VideoJob::create(['user_id' => $user->id, 'match_length' => 7, 'path' => 'x.mp4']);

        // Kendi job'u bile olsa admin değilse 403 (route-admin-gate owner-check'ten ÖNCE çalışır).
        $this->actingAs($user)->getJson('/api/video')->assertStatus(403);
        $this->actingAs($user)->postJson('/api/video/upload', ['match_length' => 7])->assertStatus(403);
        $this->actingAs($user)->getJson("/api/video/{$job->id}")->assertStatus(403);
        $this->actingAs($user)->getJson("/api/video/{$job->id}/frame")->assertStatus(403);
        $this->actingAs($user)->postJson("/api/video/{$job->id}/geometry", ['geometry' => []])->assertStatus(403);
        $this->actingAs($user)->postJson("/api/video/{$job->id}/analyze")->assertStatus(403);
        $this->actingAs($user)->postJson("/api/video/{$job->id}/correct", ['turns' => []])->assertStatus(403);
        $this->actingAs($user)->getJson("/api/video/{$job->id}/media-url")->assertStatus(403);
    }

    public function test_guest_unauthorized_not_forbidden(): void
    {
        // auth:sanctum admin-gate'ten ÖNCE -> misafir 401 (403 değil): sızıntı yok, doğru katman.
        $this->getJson('/api/video')->assertStatus(401);
    }

    public function test_admin_passes_gate(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->getJson('/api/video')->assertStatus(200)->assertJsonCount(0, 'jobs');
    }
}
