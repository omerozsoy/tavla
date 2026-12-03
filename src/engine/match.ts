import type { GameState, Player } from './types'
import { closedOutOnBar } from './board'

// Kup (doubling cube)
export interface Cube {
  value: number // 1, 2, 4, 8, ...
  owner: Player | null // null = ortada (merkez), henuz kimse sahiplenmedi
}

// Mac durumu
export interface MatchState {
  target: number // hedef puan
  score: Record<Player, number>
  cube: Cube
  isCrawford: boolean // su anki oyun Crawford oyunu mu (kup yok)
  crawfordDone: boolean // Crawford oyunu oynandi mi
  classic?: boolean // KLASIK TAVLA: kup YOK + mars sabit 2 (backgammon-3 yok). Diger modlarda undefined/false.
}

export function newMatch(target: number, classic = false): MatchState {
  return {
    target,
    score: { white: 0, black: 0 },
    cube: { value: 1, owner: null },
    isCrawford: false,
    crawfordDone: false,
    classic,
  }
}

// Kup teklif edilemiyorsa GEREKCE kodu (net neden). Backend `cubeAvailability` ile birebir
// ayni kod kumesi -> istemci butonu ile sunucu enforce'u AYNI kurali paylasir.
export type CubeDenyReason =
  | 'DOUBLE_ALREADY_PENDING' // zaten bekleyen bir teklif var (cevap bekleniyor)
  | 'CRAWFORD_GAME' // Crawford oyununda kup yasak
  | 'ONE_POINT_MATCH' // 1 puanlik mac: kup hic yok
  | 'CUBE_AT_MAX' // kup 64 tavanda -> daha fazla katlanamaz
  | 'NOT_CUBE_OWNER' // kup rakibin elinde
  | 'DEAD_CUBE' // olu kup: katlamak teklif edene puan kazandirmaz
  | 'CLASSIC_NO_CUBE' // KLASIK TAVLA: bu modda kup hic yok

export interface CubeAvailability {
  allowed: boolean
  reason?: CubeDenyReason
}

// Bir oyuncu kupu teklif edebilir mi? SONUC = {allowed, reason} (net gerekce).
// OLU KUP TEKLIF EDEN ACISINDAN degerlendirilir (kullanici direktifi): kupun MEVCUT
// degeri, teklif edenin maci bitirmesi icin gereken puani zaten karsiliyorsa katlamak ona
// HICBIR SEY kazandirmaz, yalniz rakibe daha buyuk bir kup verir. Or. 7'lik macta 6-1
// ondeyken rakip katladi (kup 2): bu oyunu kazanmak maci bitiriyor -> 4'e cekmek anlamsiz,
// buton CIKMAZ. Rakip icin (6 puan uzakta) kup hala anlamlidir, ona kapatilmaz.
// Bot da AYNI kurala tabidir (ek kisit YOK) -> insan ve bot birebir ayni kupu kullanir.
// NOT: sira/oyun-bitti/zar-atildi gibi durumlar cagiran tarafta (App handleDouble: diceRolled;
// otoriter online'da backend cubeAvailability) kontrol edilir; burada MAC-DURUMU kurallari.
// isMoney = PARA OYUNU (Tek Oyun: sabit bahis + tek oyun). Küp CANLI: 1-puan kuralı ve ölü-küp
// UYGULANMAZ (coin stake × küp × gammon ile ölçeklendiği için katlamak HER ZAMAN anlamlı); tavan 16
// (en kötü = stake × 16 × 3 = 48, giriş şartıyla rezerve). Backend cubeAvailability ile birebir.
export function cubeAvailability(
  m: MatchState,
  player: Player,
  awaitingResponse: boolean,
  isMoney = false,
): CubeAvailability {
  if (awaitingResponse) return { allowed: false, reason: 'DOUBLE_ALREADY_PENDING' }
  if (m.classic) return { allowed: false, reason: 'CLASSIC_NO_CUBE' } // Klasik Tavla: kup hic yok (backend ile birebir)
  if (m.isCrawford) return { allowed: false, reason: 'CRAWFORD_GAME' } // Crawford: kup yok
  if (!isMoney && m.target <= 1) return { allowed: false, reason: 'ONE_POINT_MATCH' } // 1 puanlik mac: kup yok
  if (m.cube.value >= (isMoney ? 16 : 64)) return { allowed: false, reason: 'CUBE_AT_MAX' } // tavan (para 16)
  if (m.cube.owner !== null && m.cube.owner !== player) {
    return { allowed: false, reason: 'NOT_CUBE_OWNER' } // rakip kupu tutuyor
  }
  // OLU KUP (yalniz puan maci): kup zaten teklif edenin ihtiyaci olan puani karsiliyorsa
  // katlamanin kazanci YOKTUR. Para oyununda hedef yok -> olu kup YOK, kup hep canli.
  if (!isMoney && m.cube.value >= pointsNeeded(m, player)) return { allowed: false, reason: 'DEAD_CUBE' }
  return { allowed: true }
}

// Boolean kisayol (mevcut cagri yerleri icin korunur). cubeAvailability'nin allowed'i.
export function canDouble(m: MatchState, player: Player, awaitingResponse: boolean, isMoney = false): boolean {
  return cubeAvailability(m, player, awaitingResponse, isMoney).allowed
}

// Sira gelen oyuncu icin zar otomatik atilmali mi?
// Kup teklif etme secenegi yoksa (1 puanlik oyun, Crawford, rakip kupu tutuyor veya
// ilk el) beklemenin anlami yok -> otomatik at.
// pref = Oyun Menüsü "Otomatik Zar" kullanıcı tercihi: true = küp teklif edebilsen DE oto-at (küp
// fırsatını atlar — menüde uyarı); false = HİÇ oto-atma (elle at); null/undefined = akıllı varsayılan
// (küplü maçta bekle, küpsüz 1-puanlıkta oto-at — mevcut davranış, verilmezse hiçbir şey değişmez).
export function shouldAutoRoll(
  m: MatchState,
  turn: Player,
  turnsPlayed: number,
  pos?: GameState,
  isMoney = false,
  pref?: boolean | null,
): boolean {
  // KAPALI tercih (pref=false): yalnız GERÇEKTEN katlama imkânı olan turda elle at — küp kararını
  // koruman için. Katlama mümkün DEĞİLSE (küpsüz 1-puan / Crawford / ölü küp / rakip küpü tutuyor /
  // ilk el) "kapalı"nın anlamı yoktur -> oto-at. Böylece pref=false, akıllı-varsayılan (pref=null) ile
  // AYNI davranır (kullanıcı kararı 2026-12-03: "1-puanlık maçta katlama yok ama oto-zar atmıyor").
  // (2026-12-02'deki koşulsuz-kapalı YALNIZ küpsüz turlar için gevşetildi; o günkü asıl bug=hydrate
  // clobber'dı, o fix duruyor. Küplü maçta KAPALI yine elle — aşağıdaki pref!==true dalı sağlar.)
  // KUP TEKLIF EDEBILIYORSAM oto-zar YOK (kullanici direktifi) — AMA kullanıcı pref=true ile açıkça
  // istediyse küp fırsatını atlayıp oto-atmaya razıdır (menüdeki uyarı bunu belirtir).
  if (pref !== true && turnsPlayed > 0 && canDouble(m, turn, false, isMoney)) return false
  // Kup teklifi yok (1 puanlik/Crawford/rakip kupu tutuyor/ilk el) VEYA kullanıcı pref=true: oto-at.
  // BARDA (pozisyon verilmisse): rakip ev bolgesi tamamen kapaliysa hicbir zarla giremem
  // -> kesin dans, oto-at. En az bir giris aciksa (girebilecek duruma geldim) ELLE at -> false.
  // AMA pref=true ise KULLANICI HER ZAMAN OTO-AT İSTEDİ (barda bile — barda tek yapabildiğin zaten
  // zar atmak; küp fırsatını menüdeki uyarıyla waive etti). Bar nüansı YALNIZ akıllı-varsayılan/
  // kapalı tercih için. (Kök fix: kaybeden pozisyonda sürekli barda kalan oyuncuda "oto-zar hiç
  // çalışmıyor" raporu — bar guard'ı pref=true'yu eziyordu.)
  if (pref !== true && pos && pos.bar[turn] > 0) return closedOutOnBar(pos, turn)
  return true
}

// Mac bitti mi? Kazanan doner.
export function matchWinner(m: MatchState): Player | null {
  if (m.score.white >= m.target) return 'white'
  if (m.score.black >= m.target) return 'black'
  return null
}

// Oyun sonucu puanini skora ekle
export function scoreGame(m: MatchState, winner: Player, points: number): MatchState {
  const score = { ...m.score }
  score[winner] += points
  return { ...m, score }
}

// Sonraki oyunu hazirla (kup sifirlanir, Crawford durumu guncellenir)
export function setupNextGame(m: MatchState): MatchState {
  let isCrawford = false
  let crawfordDone = m.crawfordDone
  if (m.isCrawford) {
    crawfordDone = true // Crawford oyunu bitti
  } else if (!crawfordDone && (m.score.white === m.target - 1 || m.score.black === m.target - 1)) {
    isCrawford = true // biri hedefe 1 puan yaklasti -> sonraki oyun Crawford
  }
  return {
    ...m,
    cube: { value: 1, owner: null },
    isCrawford,
    crawfordDone,
  }
}

// Bir oyuncunun kazanmak icin ihtiyaci olan puan
export function pointsNeeded(m: MatchState, player: Player): number {
  return m.target - m.score[player]
}
