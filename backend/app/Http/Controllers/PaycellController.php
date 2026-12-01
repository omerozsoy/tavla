<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Paycell (Turkcell Dijital Ödeme) ödeme dönüşü + sunucu-sunucu bildirimi.
 * Mimari Shopier ile AYNI: pending Payment -> gateway -> bildirim (server-to-server) imza doğrulanır,
 * sipariş gateway'den TEKRAR okunur (gövdeye güvenilmez), ödendiyse PaymentController::settle
 * (TEK fulfillment noktası, idempotent) çağrılır.
 *
 * ⚠ VERIFY: Paycell API spec'i (hashData algoritması, alan adları, base URL, merchant/terminal creds)
 * başvuru onaylanınca gelen ENTEGRASYON DÖKÜMANI + TEST MERCHANT bilgilerinden doldurulur. ŞU AN uçlar
 * yalnızca ERİŞİLEBİLİR (onboarding reachability 404 vermesin) — imza doğrulama + settle çağrısı doc
 * gelmeden YAZILMAZ: para yolu, test edilmeden ship edilmez. Doldurulacak şablon: ShopierController.
 */
class PaycellController extends Controller
{
    // GET /pay/paycell/return — kullanıcı tarayıcısı 3DS sonrası buraya döner. Fulfillment BURADA DEĞİL
    // (tarayıcı dönüşüne güvenilmez); gerçek tahsilat notification (server-to-server) + settle ile olur.
    // SPA /pay/status/{order} pollar -> gerçek durumu oradan öğrenir. Bu sayfa yalnızca kozmetik.
    public function paymentReturn(Request $request)
    {
        return redirect()->route('pay.result', ['ok' => 1]);
    }

    // POST /api/pay/paycell/callback — Paycell bildirimi (server-to-server, CSRF'siz). Her durumda 200 ack.
    // ponytail: imza doğrulama + sipariş re-read + settle, Paycell entegrasyon dökümanı gelince eklenir
    // (money path — DOĞRULANMAMIŞ callback ASLA settle ETMEZ). Şu an yalnız logla + ack.
    public function callback(Request $request)
    {
        Log::info('paycell notification', ['ip' => $request->ip(), 'body' => $request->all()]);

        return response()->json(['ok' => true]);
    }
}
