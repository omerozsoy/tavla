<?php

namespace Tests\Feature;

use App\Services\GnuBg\GnuBgClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

// XG-native .mat hamle satırlarında 'Bar'/'Off' büyük harf + 'Cannot Move' yazar; gnubg-service parser'ı
// küçük harf bekler -> int('Bar') ile oyun ilk Bar'da kesiliyordu (Mat Analiz'de yarım/yanlış PR).
class GnuBgMatNormalizeTest extends TestCase
{
    private const XG = <<<'MAT'
 7 point match

 Game 1
 Barış : 0                              Ofelia : 0
  1) 62: 24/18 13/11                    64: 24/14*
  2) 51: Bar/24 18/13                   43: 14/10 13/10
  3) 63: Cannot Move                    33: 8/5(2) 6/3(2)
  4) 21: 2/Off 1/Off                    Doubles => 2
MAT;

    public function test_move_rows_lowercased_and_dance_blanked_with_same_length(): void
    {
        $out = GnuBgClient::normalizeMat(self::XG);
        $in = explode("\n", self::XG);
        $res = explode("\n", $out);

        $this->assertSame(array_map('strlen', $in), array_map('strlen', $res), 'sağ sütun ofseti korunmalı');
        $this->assertStringContainsString('51: bar/24 18/13', $out);
        $this->assertStringContainsString('21: 2/off 1/off', $out);
        $this->assertMatchesRegularExpression('/3\) 63:\s+33: 8\/5\(2\)/', $out);
        $this->assertStringNotContainsStringIgnoringCase('cannot move', $out);
        $this->assertStringContainsString('Barış : 0', $out, 'başlık/isimler dokunulmamalı');
        $this->assertStringContainsString('Ofelia : 0', $out);
        $this->assertSame($out, GnuBgClient::normalizeMat($out), 'idempotent');
    }

    public function test_review_payload_is_normalized(): void
    {
        config(['gnubg.heavy_urls' => 'http://h1.test', 'gnubg.background_urls' => '', 'gnubg.secret' => 's']);
        $sent = null;
        Http::fake(function (Request $r) use (&$sent) {
            $sent = $r->data()['mat'] ?? null;

            return Http::response(['ok' => true, 'log' => []], 200);
        });

        app(GnuBgClient::class)->reviewMatch(self::XG, 2);

        $this->assertStringContainsString('51: bar/24', (string) $sent);
        $this->assertStringNotContainsStringIgnoringCase('cannot move', (string) $sent);
    }
}
