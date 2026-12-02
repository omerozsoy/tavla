<?php

namespace Tests\Feature;

use App\Services\GnuBg\GnuBgClient;
use Tests\TestCase;

class MotorPoolBasesTest extends TestCase
{
    // motorHeavyBases: hepsi boş -> [] (guard)
    public function test_motor_heavy_bases_empty_when_unconfigured(): void
    {
        config(['gnubg.motor_url' => '', 'gnubg.motor_heavy_urls' => '', 'gnubg.motor_analysis_urls' => '']);
        $this->assertSame([], app(GnuBgClient::class)->motorHeavyBases());
    }

    // Faz-3 uyumu: motor_url set + heavy bos -> [motor_url]
    public function test_motor_heavy_bases_falls_back_to_motor_url(): void
    {
        config(['gnubg.motor_url' => 'http://127.0.0.1:8200', 'gnubg.motor_heavy_urls' => '', 'gnubg.motor_analysis_urls' => '']);
        $this->assertSame(['http://127.0.0.1:8200'], app(GnuBgClient::class)->motorHeavyBases());
    }

    // havuz + background son-care
    public function test_motor_heavy_bases_pool_plus_background(): void
    {
        config([
            'gnubg.motor_heavy_urls' => 'http://127.0.0.1:8216,http://127.0.0.1:8217',
            'gnubg.motor_analysis_urls' => 'http://127.0.0.1:8204',
        ]);
        $bases = app(GnuBgClient::class)->motorHeavyBases();
        sort($bases);
        $this->assertSame(['http://127.0.0.1:8204', 'http://127.0.0.1:8216', 'http://127.0.0.1:8217'], $bases);
    }

    // foreground + background + units
    public function test_motor_foreground_background_units(): void
    {
        config([
            'gnubg.motor_url' => 'http://127.0.0.1:8200/', 'gnubg.motor_url_backup' => 'http://127.0.0.1:8201',
            'gnubg.motor_analysis_urls' => 'http://127.0.0.1:8204,http://127.0.0.1:8205',
            'gnubg.motor_units' => 'tavlatv-motor-8200,tavlatv-motor-8201',
        ]);
        $c = app(GnuBgClient::class);
        $this->assertSame(['http://127.0.0.1:8200', 'http://127.0.0.1:8201'], $c->motorForegroundBases());
        $this->assertSame(['http://127.0.0.1:8204', 'http://127.0.0.1:8205'], $c->motorBackgroundBases());
        $this->assertSame(['tavlatv-motor-8200', 'tavlatv-motor-8201'], $c->motorUnitNames());
    }

    // REGRESYON: gnubg heavyBases refactor sonrasi degismez
    public function test_gnubg_heavy_bases_unchanged(): void
    {
        config(['gnubg.heavy_urls' => 'http://127.0.0.1:8098,http://127.0.0.1:8099', 'gnubg.analysis_urls' => '']);
        $bases = app(GnuBgClient::class)->heavyBases();
        sort($bases);
        $this->assertSame(['http://127.0.0.1:8098', 'http://127.0.0.1:8099'], $bases);
    }
}
