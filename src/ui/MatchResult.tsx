import { useEffect, useRef, useState } from 'react'
import { useT } from '../i18n'
import { Icon } from './Icon'
import { Button } from '@/components/ui/button'
import { divisionOf, divisionByKey } from '../badges'

type Side = 'white' | 'black'

interface Props {
  winnerName: string
  loserName: string
  winnerAvatar?: string | null
  loserAvatar?: string | null
  winnerColor: Side
  loserColor: Side
  winnerScore: number
  loserScore: number
  winnerPr: number | null
  loserPr: number | null
  analyzing?: boolean // HAKEM=gnubg: insanın PR'ı gnubg ile hesaplanıyor (async) -> sayı yerine "…"
  analyzingBoth?: boolean // pvb: tek gnubg job İKİ tarafı da (insan+bot) hesaplar -> ikisinde de "…"
  oppAnalyzing?: boolean // online: RAKİBİN PR'ı ayrı/geç gelir -> gelene kadar onun hücresinde de "…" (boş — değil)
  prSettled?: boolean // sunucu "analiz KESİN bitti" dedi -> PR null ise "değerlendirilmedi"; değilse "henüz hazır değil"
  luckPending?: boolean // online: ŞANS PR'dan GEÇ gelir (~9sn) -> poll sürerken şans hücresinde loader (yanlış "—" değil)
  // GERÇEK PR ilerleme yüzdesi (0-100): gnubg'ye giden pozisyonların analiz oranı (matchGnubgPr poll'u).
  // null -> gerçek veri yok (online rakip tarafı / eski maç) -> zaman-tabanlı tahmine düşülür.
  progressPct?: number | null
  // XG kırılım: checker-yalnız + küp-yalnız PR (overall = winnerPr/loserPr). null -> —.
  winnerCheckerPr?: number | null
  winnerCubePr?: number | null
  loserCheckerPr?: number | null
  loserCubePr?: number | null
  winnerBand: string
  loserBand: string
  // Şans = yalnız Tavlai Luck V1 (gnubg NATIVE MWC-luck, YÜZDE), BAĞIMSIZ per-oyuncu. İKİSİ de
  // doluysa gösterilir; değilse loader/"—" (istemci HAM luck fallback KALDIRILDI — güvenilmezdi).
  winnerLuckPct?: number | null
  loserLuckPct?: number | null
  // Bahisli macta coin transfer tutari (mutlak); kazanan +, kaybeden -. null = bahissiz
  coinAmount: number | null
  // Komisyon (rake): kazananin ALDIGI (won) ve kaybedenin ODEDIGI (lost) ayri (asimetrik). İkisi
  // de doluysa bunlar gosterilir (kazanan +won / kaybeden -lost); null -> coinAmount simetrik fallback.
  winnerCoin?: number | null
  loserCoin?: number | null
  // Rating degisimi (giris yapmis insan icin). Hangi tarafta gosterilecegi:
  ratingBefore: number | null
  ratingAfter: number | null
  ratingIsWinner: boolean // true: rating kazanan tarafta
  // PR ×2 ÖDÜLÜ: yerel oyuncu HEM kazandı HEM PR'ı rakipten iyi -> sunucu ek rating verdi (= orijinal
  // kazanç). >0 ise sonuç kartının ÖNÜNDE tebrik penceresi açılır + rating satırı ×2 gösterir. Yalnız
  // kazanana döner (kaybeden null). null/0 -> pencere yok, normal rating.
  ratingBonus?: number | null
  oppRating: number | null // rakip rating (online rakip / AI zorluga gore) — maç ÖNCESİ
  // Rakip rating değişimi (online puanlı maçta). Elo sıfır-toplamlı -> = -(kendi delta). null ->
  // gösterme (pvb/AI kalıcı rating yok, veya puansız). Her iki ekranda TUTARLI (deterministik).
  oppRatingDelta?: number | null
  // OTORİTER rating (PR analizi bitince, PR ×2 bonusu DAHİL): doluysa rating satırı TAHMİN yerine
  // bunları gösterir (winner/loser perspektifli, iki taraf da gerçek değer). null -> eski tahmin yolu.
  winnerRatingFinal?: number | null
  winnerRatingDelta?: number | null
  loserRatingFinal?: number | null
  loserRatingDelta?: number | null
  // Puansız maç açıklaması: neden rating/PR değişmedi. null -> puanlı (not gösterilmez).
  ratingReason?: 'bot' | 'unrated' | 'guest' | 'friendly_cap' | 'friendly' | 'casual' | null
  friendlyLimit?: number | null // 'friendly_cap' metninde "limit (N)" göstermek için
  onNewMatch: () => void
  onRematch: () => void
  // ROVANS (yalniz online): iki tarafin cevabi. null -> offline, dogrudan yeniden baslar.
  rematchState?: { mine: string | null; theirs: string | null; code: string | null } | null
  onRematchDecline?: () => void
  onHome: () => void
  /** Turnuva maci: verilirse rovans/yeni mac gizlenir, "Turnuva Lobisi" gosterilir. */
  onTournamentLobby?: () => void
  onAnalysis: () => void
  hasReport: boolean
  // Ayrı "Analiz" butonu: bu maçın hamle-hamle analiz detay sayfasını (/mac-analizleri-detay/<id>,
  // MatchAnalytics) açar. "Maç Özeti" (onAnalysis) rapor özetini açar — bu farklı görünüm. undefined
  // -> gizli (sunucu maç id'si yoksa detay sayfası açılamaz).
  onMoveAnalysis?: () => void
  // Zar Kontrol (provably-fair): online puanlı/paralı/bot maçında sunucu zarını doğrula. undefined -> gizli.
  onDiceCheck?: () => void
  matchCode?: string | null // online maç kodu (kopyalanabilir; hata bildirimi/destek için)
  // Maç saat/terk ile bittiyse sebep: 'TIMEOUT' | 'AFK_TIMEOUT' | 'ABANDON'. null -> normal bitiş
  // (pul bitirme / pes). Kaybeden "kimse çıkmadan kendi kendine bitti" sanmasın diye gösterilir.
  endReason?: string | null
  // İZLEYİCİ/MİSAFİR modu: oyuncuya-özel aksiyonlar (rövanş/yeni maç/turnuva lobisi) gizlenir,
  // yalnız Analiz/İstatistik + Kapat kalır. Rating değişimi yok -> iki tarafın GÜNCEL rating'i
  // doğrudan gösterilir (winnerRating/loserRating). coin/rövanş prop'ları null geçilir.
  spectator?: boolean
  winnerRating?: number | null
  loserRating?: number | null
  // KLASIK TAVLA: PR satırları (Hata Oranı / Pul Oyunu PR / Küp PR) + "PR hesaplanıyor" notu gizlenir.
  classic?: boolean
  // Küp hiç olmayan maç (1 puanlık, para değil): Küp PR satırı gizlenir ("—" bile yazılmaz).
  noCube?: boolean
  // OTORİTER rütbe anahtarı (div.*, 3-kriter: rating+PR+EP). Verilirse rating'in ALTINDAKİ rütbe
  // etiketi puan-only divisionOf yerine BUNU kullanır (site/rozet ile tutarlı). null/yok -> eski
  // divisionOf(rating) fallback. (Şu an yalnız KENDİ oyuncunun rank_key'i elde; rakip/izleyici
  // tarafı veri olmadığından fallback'te kalır.)
  winnerRankKey?: string | null
  loserRankKey?: string | null
}

function Avatar({ url, color }: { url?: string | null; color: Side }) {
  return (
    <div className={`mr-avatar ${color}`}>
      {url ? <img src={url} alt="" /> : <span>{color === 'white' ? '🧑‍🚀' : '🐱'}</span>}
    </div>
  )
}

export default function MatchResult({
  winnerName,
  loserName,
  winnerAvatar,
  loserAvatar,
  winnerColor,
  loserColor,
  winnerScore,
  loserScore,
  winnerPr,
  loserPr,
  winnerCubePr,
  loserCubePr,
  analyzing = false,
  analyzingBoth = false,
  oppAnalyzing = false,
  luckPending = false,
  prSettled = false,
  progressPct = null,
  winnerBand,
  loserBand,
  winnerLuckPct,
  loserLuckPct,
  coinAmount,
  winnerCoin,
  loserCoin,
  ratingBefore,
  ratingAfter,
  ratingIsWinner,
  ratingBonus = null,
  oppRating,
  oppRatingDelta,
  winnerRatingFinal = null,
  winnerRatingDelta = null,
  loserRatingFinal = null,
  loserRatingDelta = null,
  ratingReason,
  friendlyLimit,
  onNewMatch,
  onRematch,
  rematchState,
  onRematchDecline,
  onHome,
  onTournamentLobby,
  onAnalysis,
  hasReport,
  onDiceCheck,
  matchCode,
  endReason,
  spectator = false,
  winnerRating,
  loserRating,
  classic = false,
  noCube = false,
  winnerRankKey,
  loserRankKey,
}: Props) {
  const { t } = useT()
  const [codeCopied, setCodeCopied] = useState(false)
  // PR ×2 tebrik penceresi: OK'e basana kadar sonuç kartının önünde durur, sonra arkadaki ekran görünür.
  const [bonusSeen, setBonusSeen] = useState(false)
  const showBonus = ratingBonus != null && ratingBonus > 0 && !bonusSeen
  const copyCode = () => {
    if (!matchCode) return
    navigator.clipboard
      ?.writeText(matchCode)
      .then(() => {
        setCodeCopied(true)
        window.setTimeout(() => setCodeCopied(false), 1500)
      })
      .catch(() => {})
  }
  // ROVANS asamasi (online): idle = teklif edilebilir, waiting = rakip bekleniyor,
  // asked = rakip istedi (kabul/reddet), done = taraflardan biri reddetti -> buton yok.
  const rmPhase: 'idle' | 'waiting' | 'asked' | 'done' = !rematchState
    ? 'idle'
    : rematchState.theirs === 'no' || rematchState.mine === 'no'
      ? 'done'
      : rematchState.mine === 'yes'
        ? 'waiting'
        : rematchState.theirs === 'yes'
          ? 'asked'
          : 'idle'
  const fmtPr = (p: number | null) => (p == null ? '—' : p.toFixed(2))
  // İnsan tarafı: ratingIsWinner ? kazanan(mr-a) : kaybeden(mr-b). Analiz sürerken o tarafın PR
  // hücrelerinde sayı yerine nabızlı "…" gösterilir (wildbg sayısı ASLA gösterilmez).
  // pvb'de tek gnubg job hem insanı hem botu hesaplar -> analyzingBoth ile İKİ tarafta da loader
  // (aksi halde bot tarafı analiz boyunca "—" gösterip sonra sayıya sıçrardı).
  // Rakip tarafı (= yerel oyuncu OLMAYAN taraf): kazanan-görenin rakibi kaybeden(b), kaybeden-görenin
  // rakibi kazanan(a). Rakip PR'ı ayrı/geç geldiğinden, gelene kadar onun hücresinde de "…" göster
  // (boş "—" değil -> "rakibin PR'ı yok" sanılmaz; birkaç sn sonra dolar).
  const aAnalyzing = (analyzing && (analyzingBoth || ratingIsWinner)) || (oppAnalyzing && !ratingIsWinner)
  const bAnalyzing = (analyzing && (analyzingBoth || !ratingIsWinner)) || (oppAnalyzing && ratingIsWinner)
  // gnubg (sunucu) PR hesaplanana kadar DÖNEN loader; wildbg sayısı ASLA gösterilmez.
  const dots = () => <span className="mr-pr-loader" role="status" aria-label={t('mr.prCalculating')} />
  // İLERLEME YÜZDESİ: ÖNCELİK gerçek per-pozisyon oranı (progressPct — gnubg'ye giden pozisyonların
  // analiz edilen oranı, backend Cache'ten). Gerçek veri YOKSA (online rakip tarafı / eski maç)
  // zaman-tabanlı asimptotik tahmine düşülür. MONOTON (geri gitmez) + ASLA %99'u geçmez; gerçek sonuç
  // gelince (analyzing false) hücre sayıya döner. Adımlar CSS width transition'ıyla yumuşatılır.
  const analyzingAny = aAnalyzing || bAnalyzing
  const progressPctRef = useRef<number | null>(null)
  progressPctRef.current = progressPct ?? null
  const [progress, setProgress] = useState(0)
  // Geçen süre (sn): gnubg ort ~86sn/en kötü ~6.5dk sürer -> kullanıcı "takıldı mı?" demesin diye
  // DÜRÜST geçen-süre sayacı göster (sabit yanıltıcı ETA değil; "hesaplanıyor 0:42" güven verir).
  const [elapsed, setElapsed] = useState(0)
  // BİTİRME FAZI: gerçek-oran 2sn poll'den kaba geldiği için bar ~%30'da kesilip PR beliriyordu
  // ("bir anda %30'da bitti"). Analiz bitince bar'ı 100'e ÇEK + kısa süre göster (CSS 0.5s width
  // transition dolumu görünsün) -> sonra gizle. Böylece loader "tamamlandı" hissiyle 100'e dolar.
  const [finishing, setFinishing] = useState(false)
  const wasAnalyzingRef = useRef(false)
  useEffect(() => {
    if (!analyzingAny) {
      if (wasAnalyzingRef.current) {
        wasAnalyzingRef.current = false
        setProgress(100) // son (kaba) değerden 100'e: CSS transition dolumu oynar
        setFinishing(true)
        const t = setTimeout(() => {
          setFinishing(false)
          setProgress(0)
          setElapsed(0)
        }, 600) // >0.5s: dolum animasyonu tamamlansın
        return () => clearTimeout(t)
      }
      setProgress(0)
      setElapsed(0)
      return
    }
    wasAnalyzingRef.current = true
    const start = Date.now()
    const TAU = 12500 // tahmin: ~15sn'de %70, ~30sn'de %91, ~45sn'de %97
    const tick = () => {
      const real = progressPctRef.current
      const est = Math.round(100 * (1 - Math.exp(-(Date.now() - start) / TAU)))
      // GERÇEK per-pozisyon oranı varsa %99'a dek; YOKSA zaman-TAHMİNİ en çok %90'da TUTULUR.
      // (Aksi halde tahmin ~%97'ye koşup "bitti ama PR yok" yanılsaması veriyordu — PR gecikince
      // kullanıcı "göremedim" diyordu. %90'da sabit + dönen loader = "hâlâ hesaplanıyor" nettir.)
      const candidate = real != null ? Math.min(99, real) : Math.min(90, est)
      setProgress((p) => Math.max(p, candidate)) // monoton: geri gitme (iki kaynak arası blip yok)
      setElapsed(Math.round((Date.now() - start) / 1000))
    }
    tick()
    const id = setInterval(tick, 500)
    return () => clearInterval(id)
  }, [analyzingAny])
  const fmtElapsed = (s: number) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`

  // Dusuk PR daha iyi -> tac dusuk olanda
  const wBetter = winnerPr != null && loserPr != null && winnerPr <= loserPr
  const lBetter = winnerPr != null && loserPr != null && loserPr < winnerPr

  // Rating: insan (rating raporlanan) tarafi degisimli; diger taraf = rakip (online
  // rakip rating / AI zorluk). ratingIsWinner: insan kazanan tarafta mi.
  // PR ×2 ödülü: sunucu kazanca eşit ek rating verdi -> kendi tarafın rating satırında da ×2 göster
  // (after + bonus; delta iki katına çıkar). Yalnız kazanana >0 gelir.
  const ratingBonusVal = ratingBonus && ratingBonus > 0 ? ratingBonus : 0
  // OTORİTER çift (PR analizi bitince): doluysa iki tarafın GERÇEK değeri (PR ×2 bonusu DAHİL) ->
  // tahmin/bonus-ekleme YOK. Böylece kazanan +20 / kaybeden −10 iki ekranda da tutarlı görünür.
  const authFinal = (winnerSide: boolean) => (winnerSide ? winnerRatingFinal : loserRatingFinal)
  const authDelta = (winnerSide: boolean) => (winnerSide ? winnerRatingDelta : loserRatingDelta)
  const ratingText = (winnerSide: boolean) => {
    const af = authFinal(winnerSide)
    if (af != null) {
      const d = authDelta(winnerSide) ?? 0
      return d !== 0 ? `${af} (${d >= 0 ? '+' : ''}${d})` : String(af)
    }
    // KENDİ tarafı: sunucudan gelen before/after (+ varsa X2 bonusu).
    if (winnerSide === ratingIsWinner) {
      if (ratingBefore != null && ratingAfter != null) {
        const after = ratingAfter + ratingBonusVal
        const d = Math.round(after - ratingBefore)
        return d !== 0 ? `${Math.round(after)} (${d >= 0 ? '+' : ''}${d})` : String(Math.round(after))
      }
      return oppRating != null ? String(Math.round(oppRating)) : '—'
    }
    // RAKİP tarafı: Elo sıfır-toplamlı -> rakip delta = -(kendi delta); after = oppRating(before) + delta.
    // Böylece HER İKİ ekranda iki tarafın rating değişimi TUTARLI görünür (kullanıcı isteği).
    if (oppRating != null) {
      if (oppRatingDelta != null && oppRatingDelta !== 0) {
        return `${Math.round(oppRating + oppRatingDelta)} (${oppRatingDelta >= 0 ? '+' : ''}${oppRatingDelta})`
      }
      return String(Math.round(oppRating))
    }
    return '—'
  }
  // Rating'in SON (maç-sonrası) sayısal değeri -> gerçek RATING seviyesi (rütbe) etiketi için.
  // SEVİYE satırı tek-maç PR bandı; bu ise kalıcı rating rütbesi (divisionOf) — rating'in ALTINA ufak yazılır.
  const ratingFinal = (winnerSide: boolean): number | null => {
    if (spectator) return winnerSide ? (winnerRating ?? null) : (loserRating ?? null)
    const af = authFinal(winnerSide)
    if (af != null) return af
    if (winnerSide === ratingIsWinner) {
      if (ratingBefore != null && ratingAfter != null) return Math.round(ratingAfter + ratingBonusVal)
      return oppRating != null ? Math.round(oppRating) : null
    }
    return oppRating != null ? Math.round(oppRating + (oppRatingDelta ?? 0)) : null
  }
  // Rating'in ALTINA ince rütbe metni (ör. "Advanced A1") — rütbe renginde, kutu/ikon YOK.
  const ratingRankEl = (winnerSide: boolean) => {
    const r = ratingFinal(winnerSide)
    if (r == null) return null
    // OTORİTER rank_key öncelikli (3-kriter: PR/EP dahil); yoksa puan-only divisionOf fallback.
    // Puan-only rütbe yüksek-puan/düşük-PR oyuncuyu şişiriyordu (site I2 ama ekran M3 — pcKOpat).
    const rk = winnerSide ? winnerRankKey : loserRankKey
    const d = (rk ? divisionByKey(rk) : undefined) ?? divisionOf(r)
    return <span className="mr-rank-sub" style={{ color: d.color }}>{t(d.key)}</span>
  }
  // Tavlai Luck V1: gnubg NATIVE MWC-luck (%) — İKİSİ de hazırsa gösterilir (BAĞIMSIZ per-oyuncu,
  // sıfır-toplam DEĞİL; her oyuncu kendi zarlarından). HAZIR DEĞİLSE ASLA ham/istemci luck'ına
  // DÜŞME: ham değer yetkili gnubg ile TERS işaret verip "şanslıydım ama kaybettim" yanılgısı
  // yaratıyordu. Hazır olana kadar render'da loader; analiz yoksa "—" (bkz. aşağıdaki Şans satırı).
  const useGnubgPct = winnerLuckPct != null && loserLuckPct != null
  const luckAnalyzing = analyzing || analyzingBoth || oppAnalyzing || luckPending
  // Yuvarlanmış değere göre işaret/renk: -0.3 gibi küçük negatif "-0%" veriyordu
  // (toFixed(0) === "-0" + v>=0 false). round==0 -> işaretsiz "0%" + nötr renk.
  const fmtPct = (v: number) => {
    const r = Math.round(v)
    return `${r > 0 ? '+' : r < 0 ? '-' : ''}${Math.abs(r)}%`
  }
  const luckCls = (v: number | null | undefined) => {
    if (!useGnubgPct || v == null) return ''
    const r = Math.round(v)
    return r > 0 ? 'mr-pos' : r < 0 ? 'mr-neg' : ''
  }
  const wLuckText = useGnubgPct ? fmtPct(winnerLuckPct as number) : null
  const lLuckText = useGnubgPct ? fmtPct(loserLuckPct as number) : null
  // Komisyon (asimetrik): kazanan +won / kaybeden -lost. Yoksa simetrik coinAmount.
  const asymCoin = winnerCoin != null && loserCoin != null
  const fmtCoins = (isWinner: boolean) => {
    if (asymCoin) return isWinner ? `+${winnerCoin} GC` : `-${loserCoin} GC`
    return coinAmount == null ? '—' : `${isWinner ? '+' : '-'}${coinAmount} GC`
  }
  // Kazanandan site komisyonu: kaybeden TAM potu (loserCoin) öder, kazanan komisyon sonrası
  // (winnerCoin) alır -> fark = komisyon. Pot başına açıklayıcı not (kullanıcı neden +/- eşit
  // değil görsün). loserCoin = pot; pct = komisyon/pot. Yalnız para maçında (asymCoin) + >0.
  const commission = asymCoin && winnerCoin != null && loserCoin != null ? loserCoin - winnerCoin : 0

  return (
    <>
    {/* PR ×2 ÖDÜL PENCERESİ: sonuç kartının ÖNÜNDE; OK -> kapanır, arkadaki sonuç ekranı görünür.
        Yalnız kazanan + PR'ı daha iyi oyuncuya gösterilir (ratingBonus>0). */}
    {showBonus && (
      <div className="mr-bonus-overlay" role="dialog" aria-modal="true" onClick={() => setBonusSeen(true)}>
        <div className="mr-bonus-card" onClick={(e) => e.stopPropagation()}>
          <div className="mr-bonus-x2"><Icon name="crown" size={22} /> ×2</div>
          <div className="mr-bonus-title">{t('mr.bonusTitle')}</div>
          <div className="mr-bonus-body">{t('mr.bonusBody', { n: ratingBonus as number })}</div>
          <Button variant="default" onClick={() => setBonusSeen(true)}>{t('mr.bonusOk')}</Button>
        </div>
      </div>
    )}
    <div className="register-overlay modal mr-overlay">
      <div className="mr-card">
        <div className="mr-head">
          <div className="mr-player">
            <div className="mr-role win">{t('mr.winner')} <Icon name="crown" size={16} /></div>
            <Avatar url={winnerAvatar} color={winnerColor} />
            <div className="mr-name">
              <span className={`dot ${winnerColor}`} /> {winnerName}
            </div>
          </div>

          <div className="mr-center">
            <div className="mr-title">{t('mr.title')}</div>
            <div className="mr-score">
              <span>{winnerScore}</span>
              <em>–</em>
              <span>{loserScore}</span>
            </div>
            {endReason && (
              <div className="mr-endreason">
                <Icon name={endReason === 'ABANDON' ? 'flag' : 'clock'} size={13} />
                {endReason === 'AFK_TIMEOUT'
                  ? t('mr.endAfk')
                  : endReason === 'ABANDON'
                    ? t('mr.endAbandon')
                    : t('mr.endTimeout')}
                {endReason !== 'ABANDON' && (
                  <a className="mr-howclock" href="/bilgi/sure-nasil-isler" target="_blank" rel="noopener noreferrer">
                    {t('mr.howClock')}
                  </a>
                )}
              </div>
            )}
          </div>

          <div className="mr-player">
            <div className="mr-role">{t('mr.loser')}</div>
            <Avatar url={loserAvatar} color={loserColor} />
            <div className="mr-name">
              <span className={`dot ${loserColor}`} /> {loserName}
            </div>
          </div>
        </div>

        <div className="mr-table">
          <div className="mr-row">
            <span className="mr-a">{winnerBand}</span>
            <span className="mr-label">{t('mr.level')}</span>
            <span className="mr-b">{loserBand}</span>
          </div>
          {/* KLASIK TAVLA: PR satırları (Hata Oranı / Pul Oyunu PR / Küp PR) + hesaplanıyor notu
              GİZLİ (kullanıcı direktifi; yalnız klasikte). Seviye / Rating / Şans görünür kalır. */}
          {!classic && (
            <>
              <div className="mr-row">
                <span className="mr-a">
                  {aAnalyzing ? dots() : <>{fmtPr(winnerPr)} {wBetter && <Icon name="crown" size={14} />}</>}
                </span>
                <span className="mr-label">{t('mr.errorRate')}</span>
                <span className="mr-b">
                  {bAnalyzing ? dots() : <>{fmtPr(loserPr)} {lBetter && <Icon name="crown" size={14} />}</>}
                </span>
              </div>
              {/* KÜP PR satırı (kullanıcı kararı: açıklayıcı not yerine değeri göster).
                  Genel PR (Hata Oranı) = pul (checker) oyunu; bu satır küp PR'ı gösterir. */}
              {!noCube && (
                <div className="mr-row mr-sub">
                  <span className="mr-a">{aAnalyzing ? dots() : fmtPr(winnerCubePr ?? null)}</span>
                  <span className="mr-label">{t('mr.cubePr')}</span>
                  <span className="mr-b">{bAnalyzing ? dots() : fmtPr(loserCubePr ?? null)}</span>
                </div>
              )}
              {/* PR hesaplanırken (gnubg async) kullanıcıya açıklayıcı not: "…" spinner'ları tek başına
                  anlaşılmıyordu -> tam genişlik bilgi satırı. */}
              {(analyzingAny || finishing) && (
                <div className="mr-pr-note mr-pr-progress" role="status" aria-live="polite">
                  <div className="mr-pr-progress-head">
                    <span className="mr-pr-loader" aria-hidden="true" /> {t('mr.prCalculating')}
                    <span className="mr-pr-pct">%{progress} · {fmtElapsed(elapsed)}</span>
                  </div>
                  <div className="mr-pr-bar" aria-hidden="true">
                    <div className="mr-pr-bar-fill" style={{ width: `${progress}%` }} />
                  </div>
                </div>
              )}
              {/* ANALİZ BİTTİ AMA PR "—": çok kısa / zorunlu-hamleli maçta gnubg'nin skorlayacağı karar
                  yoktur (mezar taşı). Eskiden kullanıcı boş "—"ya bakıp "hesaplanıyor mu?" diye bekliyordu
                  -> dürüst açıklama göster (loader zaten durdu). */}
              {!analyzingAny && !finishing && (winnerPr == null || loserPr == null) && (
                <div className="mr-pr-note" role="note">
                  <Icon name="info" size={14} aria-hidden="true" />{' '}
                  {/* Yalnız sunucu settled dediyse "değerlendirilmedi"; zaman aşımında (Snowie kuyrukta /
                      gnubg yavaş) yanlış "çok kısa" yerine PR'ın sonra Maç Analizleri'nde çıkacağını söyle. */}
                  {prSettled ? t('mr.prUnavailable') : t('mr.prLate')}
                </div>
              )}
            </>
          )}
          <div className="mr-row">
            <span className="mr-a">
              {spectator ? (winnerRating != null ? String(Math.round(winnerRating)) : '—') : ratingText(true)}
              {ratingRankEl(true)}
            </span>
            <span className="mr-label">{t('mr.rating')}</span>
            <span className="mr-b">
              {spectator ? (loserRating != null ? String(Math.round(loserRating)) : '—') : ratingText(false)}
              {ratingRankEl(false)}
            </span>
          </div>
          {/* PUANSIZ MAÇ notu: kullanıcı kılıç/casual maçta rating değişmeyince "bozuk mu?" diyordu ->
              tam genişlik açıklayıcı satır. Puanlı maçta ratingReason null -> gösterilmez. */}
          {ratingReason && (
            <div className="mr-pr-note" role="note">
              <Icon name="info" size={14} aria-hidden="true" />{' '}
              {ratingReason === 'friendly_cap'
                ? t('mr.unratedCap', { n: friendlyLimit ?? 3 })
                : ratingReason === 'unrated'
                  ? t('mr.unratedChosen')
                  : ratingReason === 'guest'
                    ? t('mr.unratedGuest')
                    : t('mr.unratedFriendly')}
            </div>
          )}
          {(coinAmount != null || asymCoin) && (
            <div className="mr-row">
              <span className="mr-a mr-pos">{fmtCoins(true)}</span>
              <span className="mr-label">{t('mr.coins')}</span>
              <span className="mr-b mr-neg">{fmtCoins(false)}</span>
            </div>
          )}
          {commission > 0 && (
            <div className="mr-pr-note" role="note">
              <Icon name="info" size={14} aria-hidden="true" />{' '}
              {t('mr.commission', { n: commission })}
            </div>
          )}
          <div className="mr-row">
            <span className={`mr-a ${luckCls(winnerLuckPct)}`}>
              {wLuckText ?? (luckAnalyzing ? dots() : '—')}
            </span>
            <span className="mr-label">{t('mr.luck')}</span>
            <span className={`mr-b ${luckCls(loserLuckPct)}`}>
              {lLuckText ?? (luckAnalyzing ? dots() : '—')}
            </span>
          </div>
        </div>

        {(hasReport || onDiceCheck) && (
          <div className="mr-actions mr-report-actions">
            {/* "Maç Analizi": bu maçın hamle-hamle analiz detay sayfasını (/mac-analizleri-detay/<id>)
                açar. Ayrı "Analiz" butonu kaldırıldı (kullanıcı isteği) -> tek giriş. */}
            {hasReport && (
              <Button variant="outline" onClick={onAnalysis}>
                <Icon name="search" /> {t('mr.matchAnalysis')}
              </Button>
            )}
            {/* Zar Kontrol: sunucu zarını (commit-reveal) bağımsız doğrula. */}
            {onDiceCheck && (
              <Button variant="outline" onClick={onDiceCheck}>
                <Icon name="dice" /> {t('dc.open')}
              </Button>
            )}
          </div>
        )}
        {!spectator && rmPhase === 'asked' && (
          <div className="mr-rematch-note">
            <Icon name="refresh" size={14} /> {t('mr.rematchAsk')}
          </div>
        )}
        {!spectator && rematchState?.theirs === 'no' && (
          <div className="mr-rematch-note declined">{t('mr.rematchDeclined')}</div>
        )}
        {spectator ? (
          <div className="mr-actions">
            <Button variant="default" onClick={onHome}>
              <Icon name="x" /> {t('common.close')}
            </Button>
          </div>
        ) : (
        <div className="mr-actions">
          {onTournamentLobby ? (
            <Button variant="default" onClick={onTournamentLobby}>
              <Icon name="trophy" /> {t('tourn.lobby')}
            </Button>
          ) : rmPhase === 'waiting' ? (
            <>
              <Button variant="default" disabled>
                <Icon name="refresh" /> {t('mr.rematchWait')}
              </Button>
              {onRematchDecline && (
                <Button variant="outline" onClick={onRematchDecline}>
                  {t('mr.rematchCancel')}
                </Button>
              )}
            </>
          ) : rmPhase === 'asked' ? (
            <>
              <Button variant="default" onClick={onRematch}>
                <Icon name="refresh" /> {t('mr.rematchAccept')}
              </Button>
              <Button variant="outline" onClick={onRematchDecline}>
                {t('mr.rematchDecline')}
              </Button>
            </>
          ) : rmPhase === 'done' ? null : (
            <Button variant="default" onClick={onRematch}>
              <Icon name="refresh" /> {t('mr.rematch')}
            </Button>
          )}
          {!onTournamentLobby && (
            <Button variant="outline" onClick={onNewMatch}>
              {t('mr.newMatch')}
            </Button>
          )}
          <Button variant="outline" onClick={onHome}>
            <Icon name="home" /> {t('home.title')}
          </Button>
        </div>
        )}
        {matchCode && (
          <button
            type="button"
            className={`mr-code${codeCopied ? ' copied' : ''}`}
            onClick={copyCode}
            title={t('mr.copyCode')}
          >
            <span className="mr-code-lbl">{t('mr.matchCode')}</span>
            <span className="mr-code-val">{matchCode}</span>
            <Icon name={codeCopied ? 'check' : 'copy'} size={15} />
          </button>
        )}
      </div>
    </div>
    </>
  )
}
