<?php

namespace Tests\Feature;

use App\Services\GnuBg\GnuBgClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

// Task 2: reviewMatch baseOverride routes ONLY to the given URL (motor), never touches gnubg pool.
class GnuBgReviewBaseOverrideTest extends TestCase
{
    private string $mat = 'fake-mat-content';

    private string $motorUrl = 'http://127.0.0.1:8200';

    private string $gnubgUrl = 'http://127.0.0.1:8092';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'gnubg.url' => $this->gnubgUrl,
            'gnubg.heavy_urls' => '',
            'gnubg.url_backup' => '',
            'gnubg.secret' => 'test-secret',
        ]);
    }

    public function test_base_override_posts_only_to_motor_url(): void
    {
        Http::fake([
            $this->motorUrl.'/reviewmatch' => Http::response(['ok' => true, 'log' => []], 200),
            '*' => Http::response(['ok' => false], 500),
        ]);

        $result = app(GnuBgClient::class)->reviewMatch($this->mat, 2, null, null, 600, $this->motorUrl);

        Http::assertSent(fn (Request $r) => $r->url() === $this->motorUrl.'/reviewmatch');
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), $this->gnubgUrl));
        $this->assertTrue($result['ok'] ?? false);
    }

    public function test_no_override_uses_configured_gnubg_pool(): void
    {
        Http::fake([
            $this->gnubgUrl.'/reviewmatch' => Http::response(['ok' => true, 'log' => []], 200),
            '*' => Http::response(['ok' => false], 500),
        ]);

        $result = app(GnuBgClient::class)->reviewMatch($this->mat);

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), $this->gnubgUrl));
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), $this->motorUrl));
        $this->assertTrue($result['ok'] ?? false);
    }

    public function test_review_match_array_override_fails_over(): void
    {
        Http::fake([
            '127.0.0.1:8216/*' => Http::response(null, 500),           // down
            '127.0.0.1:8217/*' => Http::response(['ok' => true, 'log' => []], 200),
        ]);
        $res = app(GnuBgClient::class)->reviewMatch('mat', 2, null, null, 600,
            ['http://127.0.0.1:8216', 'http://127.0.0.1:8217']);
        $this->assertTrue($res['ok']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '8217'));
    }
}
