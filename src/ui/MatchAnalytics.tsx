import { useEffect, useRef, useState, type CSSProperties } from 'react'
import { useT } from '../i18n'
import { Button } from '@/components/ui/button'
import { Icon } from './Icon'
import Loading from './Loading'
import { useEscape } from './useEscape'
import { useToast } from './Toast'
import { myMatches, myMatchLengths, matchLogById, matchGnubgReview, type MyMatch, type EJPeriod } from '../api'
import MatchReport, { type LogEntry } from './MatchReport'
import MatchSummary from './MatchSummary'
import type { MoveLogEntry } from '../storage'
import type { Player } from '../engine/types'

// Her "Daha fazla goster" 30 mac yukler (sunucu offset/limit).
const PAGE = 30
// Donem filtresi (Hata Gunlugu ile ayni): Bugun/3g/7g/30g/Tumu. Varsayilan Tumu.
const PERIODS: EJPeriod[] = ['today', '3d', '7d', '30d', 'all']
// Donem -> 'from' ISO (created_at >=); 'all' -> filtresiz. Filtreleme SUNUCU tarafinda.
function periodFrom(p: EJPeriod): string | undefined {
  if (p === 'all') return undefined
  if (p === 'today') {
    const s = new Date()
    s.setHours(0, 0, 0, 0)
    return s.toISOString()
  }
  const days = p === '3d' ? 3 : p === '7d' ? 7 : 30
  return new Date(Date.now() - days * 86400000).toISOString()
}

// PR bandi (dusuk = iyi). MatchReport ile ayni ruh: kaba renk sinifi.
function prCls(pr: number | null | undefined): string {
  if (pr == null) return ''
  if (pr < 5) return 'good'
  if (pr < 10) return 'ok'
  return 'bad'
}

// Sans etiketi: Tavlai Luck V1 -> gnubg NATIVE MWC% (bagimsiz per-oyuncu, yuzde) VARSA onu goster;
// yoksa ham equity luck'ini okunur isaretli skora olcekle (x100). Ikisi de null -> gosterme.
// Şans = yalnız gnubg NATIVE MWC% (istemci HAM luck fallback KALDIRILDI). Yoksa null -> "—".
function luckLabel(mwc?: number | null): { text: string; pos: boolean } | null {
  if (mwc != null) {
    const r = Math.round(mwc) // -0.3 "-0%" veriyordu (toFixed(0)==="-0"); yuvarla + işaret yeniden
    return { text: `${r > 0 ? '+' : r < 0 ? '-' : ''}${Math.abs(r)}%`, pos: r >= 0 }
  }
  return null
}

function fmtDate(iso?: string | null, locale?: string): string {
  if (!iso) return ''
  const d = new Date(iso)
  if (isNaN(d.getTime())) return ''
  // Tarih + SAAT:DAKİKA (maçın oynandığı an). 24 saat biçimi (hour12:false) — kullanıcı isteği.
  // Locale aktif UI dilinden (tavlatv -> 'tr' => "16 Eki 2026 21:14"); tarayıcı diline bırakma.
  return d.toLocaleString(locale || undefined, {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  })
}

// Isimden monogram (ilk harf, buyuk). Bos ise '?'.
function initial(name?: string | null): string {
  const c = (name ?? '').trim().charAt(0)
  return c ? c.toUpperCase() : '?'
}

// YZ (bot) rakip isimleri — MatchSetup AI_LEVELS ile senkron. Bu isimlerdeki rakip
// bot demektir; harf monogram yerine robot ikonu gosterilir.
const BOT_NAMES = new Set(
  ['beginner', 'rookie', 'casual', 'skilled', 'expert', 'master', 'grandmaster', 'elite', 'legend', 'neural ai'],
)
function isBot(name?: string | null): boolean {
  return BOT_NAMES.has((name ?? '').trim().toLowerCase())
}

interface Props {
  onClose: () => void
  myName?: string
  myAvatar?: string | null
  initialMatchId?: number // verilirse acilista bu mac bulunup genisletilir (profilden tiklama)
  // Artınca açık detay raporunu kapat (liste görünümüne dön). In-app "Maç Analizleri" linki/menüsü
  // pushState ile gelir -> popstate tetiklenmez -> bu sinyalle report state sıfırlanır.
  resetSignal?: number
  // admin "Sayfa Metni" baslik override'i (bos -> i18n varsayilani)
  titleOverride?: string
}

export default function MatchAnalytics({ onClose, myName, myAvatar, initialMatchId, resetSignal, titleOverride }: Props) {
  const { t, lang } = useT()
  const notify = useToast()
  useEscape(onClose)
  const [rows, setRows] = useState<MyMatch[]>([])
  const [loading, setLoading] = useState(true)
  const [loadingMore, setLoadingMore] = useState(false)
  const [hasMore, setHasMore] = useState(false)
  const [error, setError] = useState(false)
  const [openIdx, setOpenIdx] = useState<number | null>(null)
  const [report, setReport] = useState<
    {
      id: number; log: LogEntry[]; hc: Player; matchLength?: number; whiteName?: string; blackName?: string
      classic?: boolean // Klasik Tavla: .mat indirme gizlenir
      matchResult?: { winner: Player; score: { white: number; black: number } }
      luck?: { white: import('../analysis/matchSummary').LuckInfo | null; black: import('../analysis/matchSummary').LuckInfo | null }
      authPr?: { white: import('../analysis/matchSummary').AuthPr | null; black: import('../analysis/matchSummary').AuthPr | null }
      engine?: 'motor' | 'gnubg' // Hangi motor analizi üretti (rozet için)
      motorError?: boolean // engine=motor + ok=false → görünür hata (gnubg'ye düşme yok)
    } | null
  >(null)
  const [reportBusy, setReportBusy] = useState(false)
  // Analizi olmayan (kayıtlı hamle yok) maçların id'leri -> düğmeler yerine kırmızı not göster.
  const [noAnalysis, setNoAnalysis] = useState<Set<number>>(new Set())
  // Yükleme ~1.2sn'yi geçerse (= önbellek YOK, ilk analiz) loader'a "ilk kez hazırlanıyor" notu ekle.
  // Önbellekli açılışlar anında döndüğü için bu not yalnız gerçekten ilk (yavaş) açılışta görünür.
  const [slowNote, setSlowNote] = useState(false)
  // Rapor hazır olunca hangi ekran açılsın: tam analiz mi (MatchReport) yoksa yalnız Maç Özeti mi.
  const [view, setView] = useState<'report' | 'summary'>('report')
  // Varsayilan 'Tumu': "bazi maclar cikmiyor" sikayetinin bir sebebi 7g filtresiydi.
  const [period, setPeriod] = useState<EJPeriod>('all')
  // MAÇ TİPİ (uzunluk) filtresi: 'all' = tüm tipler; sayı = o puanlık (0 = jeton). Sunucu tarafında.
  const [lenFilter, setLenFilter] = useState<number | 'all'>('all')
  const [lengths, setLengths] = useState<number[]>([]) // oyuncunun oynadığı distinct uzunluklar (sekmeler)
  const [q, setQ] = useState('') // rakip arama (ham input)
  const [qDeb, setQDeb] = useState('') // debounce sonrasi (sunucuya giden)
  const offsetRef = useRef(0)

  // Bir macin tam analizini (log) cek -> v='report' ise MatchReport, v='summary' ise Maç Özeti ac.
  // İki ekran AYNI ağır gnubg review'ini (per-karar loss) kullanır; ayrım yalnız hangi görünüm.
  async function openReport(m: MyMatch, v: 'report' | 'summary' = 'report') {
    // Rapora GİRMEDEN ÖNCE liste scroll konumunu kaydet -> geri dönünce aynı yere dön (en üste atma).
    const sc = findScroller()
    if (sc) listScrollRef.current = { el: sc, top: sc.scrollTop }
    setView(v)
    setReportBusy(true)
    try {
      // Client log olabilir (eski/pvb maçlar) VEYA boş olabilir (sunucu-otoriter online maç:
      // reload/disconnect'te istemci logu kaydedilmez). İkinci durumda analiz match_moves'tan
      // gnubg review ile gelir -> clientLog boş diye ERKEN ÇIKMA.
      const raw = await matchLogById(m.id).catch(() => null)
      let parsed: { hc?: Player; log?: MoveLogEntry[] } = {}
      try {
        if (raw) parsed = JSON.parse(raw)
      } catch {
        /* bozuk/boş log -> gnubg review'e güven */
      }
      const clientLog = (parsed.log ?? []) as unknown as LogEntry[]
      // HAKEM=gnubg: hamle-hamle analizi GNUBG'den (per-karar loss/best/equity). Ağır (~saniyeler);
      // reportBusy loader gösterir. Servis yok/başarısızsa YEREL log'a düş (analiz yine açılır).
      const gr = await matchGnubgReview(m.id).catch(() => null)
      const motorFailed = gr?.engine === 'motor' && !gr?.ok
      const log: LogEntry[] = gr?.ok && gr.log && gr.log.length > 0 ? gr.log : clientLog
      // Ne sunucu (gnubg) ne de client log var -> gerçekten analiz edilecek hamle yok. Sessiz
      // çıkmak yerine kullanıcıya bildir (çok kısa/terk edilmiş maçlarda hamle kaydı olmayabilir).
      // Motor hata durumunda (motorFailed) raporu AÇIYORUZ (hata mesajı göster, erken dönme).
      if (log.length === 0 && !motorFailed) {
        notify.info(t('mh.noAnalysis'))
        setNoAnalysis((s) => new Set(s).add(m.id)) // düğmeler yerine kırmızı not göster
        return
      }
      // Renk (self/opp hizası): client log'dan; yoksa sunucu review'in hc'si; o da yoksa white.
      const hc: Player = parsed.hc ?? (gr?.hc as Player | undefined) ?? 'white'
      // .mat basligi/oyuncu satiri icin GERCEK mac uzunlugu + isimler (varsayilan 1'e/White'a DUSME).
      // matchLength: kayitli maç uzunlugu (yoksa buildMatXg log'daki mctx.matchLen'den turetir).
      const matchLength = m.match_length ?? undefined
      const me = myName || undefined
      const opp = m.opponent_name || undefined
      const whiteName = hc === 'white' ? me : opp
      const blackName = hc === 'white' ? opp : me
      // OTORITER MAC SONUCU (son care sonuc satiri): kazanan renk = ben kazandiysam hc, yoksa rakip.
      // Final skor renk bazina cevrilir (score_self = benim, score_opp = rakip).
      let matchResult: { winner: Player; score: { white: number; black: number } } | undefined
      if (typeof m.score_self === 'number' && typeof m.score_opp === 'number') {
        const winner: Player = m.won ? hc : hc === 'white' ? 'black' : 'white'
        const score = hc === 'white'
          ? { white: m.score_self, black: m.score_opp }
          : { white: m.score_opp, black: m.score_self }
        matchResult = { winner, score }
      }
      // Maç Özeti şansı: self/opp -> renk (hc). gnubg async doldurur; yoksa '—'.
      const luckSelf = { mwc: m.luck_mwc ?? null, cost: m.luck_emg ?? null, jokers: m.luck_jokers ?? null }
      const luckOpp = { mwc: m.opponent_luck_mwc ?? null, cost: m.opponent_luck_emg ?? null, jokers: m.opponent_luck_jokers ?? null }
      const luck = hc === 'white' ? { white: luckSelf, black: luckOpp } : { white: luckOpp, black: luckSelf }
      // TEK-KAYNAK PR: self kendi satırının gnubg_*'ı, rakip karşı satırın gnubg_*'ı (backend verir).
      // renge (hc) eşle -> Maç Özeti Performans/Pul/Küp sonuç kartıyla AYNI otoriter değeri gösterir.
      const prNz = (n: number | null | undefined): number | null => (n != null && n !== 0 ? n : null)
      const authSelf = { pr: prNz(m.gnubg_pr), checker: prNz(m.gnubg_checker_pr), cube: m.gnubg_cube_pr ?? null }
      const authOpp = { pr: prNz(m.opponent_gnubg_pr), checker: prNz(m.opponent_gnubg_checker_pr), cube: m.opponent_gnubg_cube_pr ?? null }
      const authPr = hc === 'white' ? { white: authSelf, black: authOpp } : { white: authOpp, black: authSelf }
      setReport({ id: m.id, log, hc, matchLength, whiteName, blackName, classic: m.classic, matchResult, luck, authPr, engine: gr?.engine, motorError: motorFailed || undefined })
      // Hamle Analizi = GERÇEK sayfa (refresh'te açılır): URL maç id'si taşır -> /mac-analizleri-detay/<id>.
      // applyFromPath bu id ile MatchAnalytics'i initialMatchId'le açar -> otomatik bu maçın raporu.
      if (v === 'report') {
        const target = `/mac-analizleri-detay/${m.id}`
        try { if (window.location.pathname !== target) window.history.pushState(null, '', target) } catch { /* no-op */ }
      }
    } catch {
      /* yoksay */
    } finally {
      setReportBusy(false)
    }
  }

  // Hamle Analizi detayını kapat: liste görünümüne dön + URL'i /mac-analizleri'ye geri al.
  const closeReport = () => {
    setReport(null)
    try {
      if (window.location.pathname.startsWith('/mac-analizleri-detay')) {
        window.history.replaceState(null, '', '/mac-analizleri')
      }
    } catch { /* no-op */ }
  }
  // Tarayıcı geri tuşu (/mac-analizleri-detay) detayı kapatsın.
  useEffect(() => {
    const onPop = () => setReport(null)
    window.addEventListener('popstate', onPop)
    return () => window.removeEventListener('popstate', onPop)
  }, [])
  // resetSignal arttı = "Maç Analizleri" (liste) linkine/menüsüne basıldı -> açık detay raporunu kapat.
  // İlk render atlanır (deep-link detay auto-open'ını iptal etmesin; o zaten report null'ken açar).
  const resetFirst = useRef(true)
  useEffect(() => {
    if (resetFirst.current) { resetFirst.current = false; return }
    setReport(null)
    setOpenIdx(null)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [resetSignal])

  // reset=true -> filtre/ilk yukleme (bastan); false -> "Daha fazla goster" (ekle).
  const load = (reset: boolean) => {
    if (reset) {
      setLoading(true)
      setError(false)
      offsetRef.current = 0
    } else {
      setLoadingMore(true)
    }
    const off = reset ? 0 : offsetRef.current
    myMatches({ offset: off, limit: PAGE, q: qDeb, from: periodFrom(period), len: lenFilter === 'all' ? undefined : lenFilter })
      .then((data) => {
        setRows((prev) => (reset ? data : [...prev, ...data]))
        offsetRef.current = off + data.length
        setHasMore(data.length === PAGE) // tam sayfa geldiyse dahasi olabilir
        setError(false)
      })
      .catch(() => {
        if (reset) setError(true)
      })
      .finally(() => {
        setLoading(false)
        setLoadingMore(false)
      })
  }

  // "İlk kez hazırlanıyor" notunu geciktir: kısa (önbellekli) açılışlarda hiç görünmesin.
  useEffect(() => {
    if (!reportBusy) {
      setSlowNote(false)
      return
    }
    const id = setTimeout(() => setSlowNote(true), 1200)
    return () => clearTimeout(id)
  }, [reportBusy])

  // Rakip aramasini debounce et (her tusa istek atma)
  useEffect(() => {
    const id = setTimeout(() => setQDeb(q.trim()), 350)
    return () => clearTimeout(id)
  }, [q])

  // Filtre degisince (arama/donem/mac-tipi) bastan yukle. Mount'ta da bir kez calisir (ilk yukleme).
  useEffect(() => {
    setOpenIdx(null)
    load(true)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [qDeb, period, lenFilter])

  // Mac tipi sekmeleri: oyuncunun oynadigi distinct uzunluklari bir kez cek (best-effort).
  useEffect(() => {
    myMatchLengths().then(setLengths).catch(() => {})
  }, [])

  // Profilden bir mac id'siyle gelindiyse: o maci bul, genislet, ortala. Ilk sayfada yoksa
  // (eski mac) bulana kadar "Daha fazla" ile sayfalari otomatik cek.
  // GERÇEK scroller'ı bul: body overflow:hidden -> window kaymaz; app'te .app.lobby, masaüstü
  // fixed modda .register-overlay.page kayar. Rapor kabından YUKARI çıkıp ilk gerçekten
  // kaydırılabilir (overflow auto/scroll + taşan) atayı döndür.
  const rootRef = useRef<HTMLDivElement>(null)
  const findScroller = (): HTMLElement | null => {
    let el: HTMLElement | null = rootRef.current
    while (el) {
      const oy = getComputedStyle(el).overflowY
      if ((oy === 'auto' || oy === 'scroll') && el.scrollHeight > el.clientHeight + 4) return el
      el = el.parentElement
    }
    return null
  }
  // Rapor açılmadan ÖNCEki liste scroll konumu (openReport'ta yazılır) -> geri dönünce restore.
  const listScrollRef = useRef<{ el: HTMLElement; top: number } | null>(null)
  useEffect(() => {
    if (report) {
      // Rapor/özet açık: board görünsün diye en üste. (App-level slug efekti de sıfırlar; burada
      // rAF ile garanti + masaüstü fixed konteyner.)
      requestAnimationFrame(() => {
        const sc = findScroller()
        if (sc) sc.scrollTop = 0
        try { window.scrollTo({ top: 0 }) } catch { /* no-op */ }
      })
    } else if (listScrollRef.current) {
      // Listeye dönüldü: raporu açmadan önce kaydedilen konuma dön (en üste ATMA). rAF, App'in
      // slug-değişimi EN-ÜSTE-kaydır efektinden (senkron) SONRA çalışır -> onu ezer.
      const saved = listScrollRef.current
      listScrollRef.current = null
      requestAnimationFrame(() => { saved.el.scrollTop = saved.top })
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [report])

  const didAutoOpen = useRef(false)
  useEffect(() => {
    if (initialMatchId == null || didAutoOpen.current) return
    const idx = rows.findIndex((m) => m.id === initialMatchId)
    if (idx >= 0) {
      didAutoOpen.current = true
      setOpenIdx(idx)
      const m = rows[idx]
      if (m.has_log) {
        // Log varsa (AI maci): dogrudan hamle analizi raporunu ac
        openReport(m)
      } else {
        // Log yoksa (online/PvP): detay satirini genislet + ortaya kaydir
        requestAnimationFrame(() => {
          document.querySelector('.mh-card .mh-item.open')?.scrollIntoView({ block: 'center' })
        })
      }
    } else if (hasMore && !loading && !loadingMore) {
      load(false)
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [rows, hasMore, loading, loadingMore, initialMatchId])

  return (
    <div ref={rootRef} className="register-overlay modal page" role="dialog" aria-modal="true">
      {/* Detay (Hamle Analizi) açıkken Maç Analizleri LİSTESİNİ tamamen gizle -> yalnız analiz kalsın.
          inline display:none kesin (hidden attribute'u .register-overlay.page flex kuralı eziyordu). */}
      <div className="register-card mh-card" style={report != null && view === 'report' ? { display: 'none' } : undefined}>
        <Button
          variant="ghost"
          size="icon"
          className="modal-close"
          onClick={onClose}
          aria-label={t('common.close')}
        >
          <Icon name="x" size={16} />
        </Button>
        <h2>
          <Icon name="chart-line" size={20} /> {titleOverride || t('mh.title')}
        </h2>
        <p className="register-sub">{t('mh.sub')}</p>

        {/* Filtre: EN ÜSTTE maç tipi (uzunluk) sekmeleri + rakip arama + donem sekmeleri. */}
        <div className="mh-filters">
          {/* MAÇ TİPİ: oyuncunun oynadığı tüm uzunluklar (1/3/5/7 puan, jeton). Birden çok tip varsa göster. */}
          {lengths.length > 1 && (
            <div className="ej-periods mh-lentabs" role="tablist" aria-label={t('mh.typeFilter')}>
              <button
                type="button"
                role="tab"
                aria-selected={lenFilter === 'all'}
                className={`ej-period ${lenFilter === 'all' ? 'active' : ''}`}
                onClick={() => setLenFilter('all')}
              >
                {t('errorJournal.period.all')}
              </button>
              {lengths.map((n) => (
                <button
                  key={n}
                  type="button"
                  role="tab"
                  aria-selected={lenFilter === n}
                  className={`ej-period ${lenFilter === n ? 'active' : ''}`}
                  onClick={() => setLenFilter(n)}
                >
                  {n > 0 ? t('mh.ptMatch', { n }) : t('mh.moneyGame')}
                </button>
              ))}
            </div>
          )}
          <input
            className="mh-search"
            type="search"
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder={t('mh.searchOpp')}
            aria-label={t('mh.searchOpp')}
          />
          <div className="ej-periods" role="tablist" aria-label={t('errorJournal.periodLabel')}>
            {PERIODS.map((p) => (
              <button
                key={p}
                type="button"
                role="tab"
                aria-selected={period === p}
                className={`ej-period ${period === p ? 'active' : ''}`}
                onClick={() => setPeriod(p)}
              >
                {t(`errorJournal.period.${p}`)}
              </button>
            ))}
          </div>
        </div>

        {loading ? (
          <Loading />
        ) : error ? (
          <div className="admin-empty">
            {t('common.loadError')}{' '}
            <Button variant="outline" onClick={() => load(true)}>
              {t('common.retry')}
            </Button>
          </div>
        ) : rows.length === 0 ? (
          <div className="admin-empty">{qDeb || period !== 'all' ? t('mh.emptyPeriod') : t('mh.empty')}</div>
        ) : (
          <>
          <div className="mh-list">
            {rows.map((m, i) => {
              const open = openIdx === i
              const hasScore = m.score_self != null && m.score_opp != null
              const selfWon = hasScore ? m.score_self! > m.score_opp! : m.won
              const oppWon = hasScore ? m.score_opp! > m.score_self! : !m.won
              const oppName = m.opponent_name || t('mh.opponentFb')
              const meName = myName || t('mh.you')
              // Sans: yalnız gnubg NATIVE MWC% — her oyuncu kendi tarafinda (istemci HAM luck kaldırıldı).
              const selfLuck = luckLabel(m.luck_mwc)
              const oppLuck = luckLabel(m.opponent_luck_mwc)
              // Rakibin GERCEK maç-sonu delta/rating'i (karşı satırdan). PR ×2 ödülü sıfır-toplamı
              // bozdugundan -(self delta) tahmini yanlisti (Ömer +12 iken rakip -6, -12 DEGIL).
              // Otoriter yoksa (eski maç/veri eksik) eski tahmine düş.
              const oppDelta = m.opponent_delta != null
                ? m.opponent_delta
                : (!isBot(oppName) && m.delta ? -m.delta : null)
              const oppRating = m.opponent_rating_after ?? m.opponent_rating
              // Analiz var mı (alt düğmelerle AYNI koşul): yoksa PR/şans rozetleri de gösterilmez
              // ("analiz yok" dediği maçta rakibin PR'ı çıkıyordu — kullanıcı direktifi: hiçbiri).
              const analyzed = m.has_log && !noAnalysis.has(m.id)
              return (
                <div
                  key={i}
                  className={`mh-item ${m.won ? 'win' : 'loss'} ${open ? 'open' : ''}`}
                  style={{ ['--i']: i } as CSSProperties}
                >
                  <div className="mh-row">
                    {/* Skorbord: rakip | skor | ben — en onemli bilgi hemen gorunur */}
                    <div className="mh-board">
                      {/* Rakip (sol) */}
                      <div className={`mh-team mh-opp ${oppWon ? 'won' : ''}`}>
                        <span className="mh-ava" aria-hidden="true">
                          {isBot(oppName) ? <Icon name="robot" size={20} /> : initial(oppName)}
                        </span>
                        <span className="mh-info">
                          <span className="mh-nm">{oppName}</span>
                          <span className="mh-tags">
                            {/* SADECE GNUBG (direktif): rakip PR'ı yalnız otoriter opponent_gnubg_pr;
                                log türevi opponent_pr fallback KALDIRILDI. 0.00 = KUSURSUZ OYUN (gerçek
                                değer; Snowie yalnız gnubg overall hatası tam 0 iken yazar) -> GÖSTER. */}
                            {(() => {
                              const oppPr = m.opponent_gnubg_pr ?? null
                              return analyzed && oppPr != null ? (
                                <span className={`mh-prc ${prCls(oppPr)}`}>PR {oppPr.toFixed(1)}</span>
                              ) : null
                            })()}
                            {analyzed && oppLuck && (
                              <span className={`mh-luck ${oppLuck.pos ? 'good' : 'bad'}`} title={t('mh.dLuck')}>
                                <Icon name="dice" size={13} /> {oppLuck.text}
                              </span>
                            )}
                            <span className="mh-elo">
                              {oppRating}
                              {oppDelta != null && (
                                <b className={oppDelta >= 0 ? 'good' : 'bad'}> {oppDelta >= 0 ? '+' : ''}{oppDelta}</b>
                              )}
                            </span>
                          </span>
                        </span>
                      </div>

                      {/* Skor (orta) */}
                      <div className="mh-vs">
                        {hasScore ? (
                          <span className="mh-score">
                            <b className={oppWon ? 'w' : ''}>{m.score_opp}</b>
                            <i>–</i>
                            <b className={selfWon ? 'w' : ''}>{m.score_self}</b>
                          </span>
                        ) : (
                          <span className="mh-score mh-score-vs">VS</span>
                        )}
                        <span className="mh-fmt">
                          {m.match_length && m.match_length > 0
                            ? t('mh.ptMatch', { n: m.match_length })
                            : t('mh.moneyGame')}
                        </span>
                        {m.classic && <span className="mh-classic-pill">{t('classic.badge')}</span>}
                      </div>

                      {/* Ben (sag) */}
                      <div className={`mh-team mh-me ${selfWon ? 'won' : ''}`}>
                        <span className="mh-info">
                          <span className="mh-nm">{meName}</span>
                          <span className="mh-tags">
                            {/* Kendi PR'ı da otoriter: gnubg_pr ?? pr (rakiple aynı kaynak;
                                pr==gnubg_pr ama ayrışırsa tek-kaynak korunur). */}
                            {(() => {
                              const myPr = m.gnubg_pr ?? m.pr ?? null
                              return analyzed && myPr != null ? (
                                <span className={`mh-prc ${prCls(myPr)}`}>PR {myPr.toFixed(1)}</span>
                              ) : null
                            })()}
                            {analyzed && selfLuck && (
                              <span className={`mh-luck ${selfLuck.pos ? 'good' : 'bad'}`} title={t('mh.dLuck')}>
                                <Icon name="dice" size={13} /> {selfLuck.text}
                              </span>
                            )}
                            <span className="mh-elo">
                              {m.rating_after}
                              <b className={m.delta >= 0 ? 'good' : 'bad'}> {m.delta >= 0 ? '+' : ''}{m.delta}</b>
                              {m.rating_bonus ? (
                                <span className="mh-x2" title={t('mh.prBonus')}>×2</span>
                              ) : null}
                            </span>
                          </span>
                        </span>
                        <span className="mh-ava mh-ava-me" aria-hidden="true">
                          {myAvatar ? <img src={myAvatar} alt="" /> : initial(meName)}
                        </span>
                      </div>
                    </div>

                    {/* Alt serit: mac id · sonuc · tarih · genislet (rating degisimi artik
                        her oyuncunun kendi tarafinda — sifir-toplamli). */}
                    <div className="mh-foot">
                      {m.room_code && (
                        <span className="mh-id" title={t('mh.matchId')}>#{m.room_code}</span>
                      )}
                      <span className={`mh-out ${m.won ? 'win' : 'loss'}`}>
                        {m.won ? t('mh.win') : t('mh.loss')}
                      </span>
                      <span className="mh-date">{fmtDate(m.created_at, lang)}</span>
                    </div>
                  </div>
                  <div className="mh-detail">
                      <div className="mh-stat">
                        <span className="mh-stat-k">{t('mh.dRating')}</span>
                        <span className="mh-stat-v">
                          {m.rating_before} → {m.rating_after}{' '}
                          <b className={m.delta >= 0 ? 'good' : 'bad'}>
                            ({m.delta >= 0 ? '+' : ''}{m.delta})
                          </b>
                          {m.rating_bonus ? (
                            <span className="mh-x2" title={t('mh.prBonus')}>
                              ×2 (+{m.delta - m.rating_bonus} {t('mh.prBonusBase')} +{m.rating_bonus} PR)
                            </span>
                          ) : null}
                        </span>
                      </div>
                      {m.coins_after != null && (
                        <div className="mh-stat">
                          <span className="mh-stat-k">{t('mr.coins')}</span>
                          <span className="mh-stat-v">{m.coins_after}</span>
                        </div>
                      )}
                      {analyzed ? (
                        <div className="mh-actions">
                          <Button
                            variant="outline"
                            className="mh-summary"
                            disabled={reportBusy}
                            onClick={() => openReport(m, 'summary')}
                          >
                            <Icon name="chart" size={15} /> {t('ms.btn')}
                          </Button>
                          <Button
                            variant="outline"
                            className="mh-analyze"
                            disabled={reportBusy}
                            onClick={() => openReport(m, 'report')}
                          >
                            <Icon name="search" size={15} /> {t('mh.analyze')}
                          </Button>
                        </div>
                      ) : (
                        // Analiz yok (kayıtlı hamle bulunamadı): düğmeler yerine kırmızı not.
                        <div className="mh-no-analysis">{t('mh.noAnalysis')}</div>
                      )}
                    </div>
                </div>
              )
            })}
          </div>
          {hasMore && (
            <div className="mh-more">
              <Button variant="outline" onClick={() => load(false)} disabled={loadingMore}>
                {loadingMore ? t('admin.loading') : t('mh.showMore')}
              </Button>
            </div>
          )}
          </>
        )}
      </div>
      {/* Ağır gnubg review çekilirken (~saniyeler) tam ekran loader — "hiçbir şey olmuyor" hissini keser. */}
      {reportBusy && (
        <div className="register-overlay modal mh-loading" role="status" aria-live="polite">
          <div className="mh-loading-box">
            <span className="mr-pr-loader" aria-hidden="true" />
            <span className="mh-loading-txt">
              {t('ma.analyzing')}
              {slowNote && <em className="mh-loading-note">{t('mh.firstAnalyze')}</em>}
            </span>
          </div>
        </div>
      )}
      {/* Hamle Analizi: overlay DEĞİL -> Maç Analizleri'nin İÇİNDE sayfa içeriği (embedded).
          Liste yukarıda hidden; bu kart içerik alanını doldurur (iç-içe .page tuzağı yok). */}
      {report && view === 'report' && (
        <div className="register-card mh-card mh-detail">
          <MatchReport
            mode="analysis"
            embedded
            log={report.log}
            humanColor={report.hc}
            matchLength={report.matchLength}
            whiteName={report.whiteName}
            blackName={report.blackName}
            matchResult={report.matchResult}
            matchDbId={report.id}
            classic={report.classic}
            luck={report.luck}
            authPr={report.authPr}
            engine={report.engine}
            motorError={report.motorError}
            onClose={closeReport}
          />
        </div>
      )}
      {report && view === 'summary' && (
        <MatchSummary
          log={report.log}
          names={[report.whiteName ?? '', report.blackName ?? '']}
          matchLength={report.matchLength ?? null}
          luck={report.luck}
          authPr={report.authPr}
          onClose={() => setReport(null)}
        />
      )}
    </div>
  )
}
