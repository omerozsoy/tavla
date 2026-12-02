import { Fragment, useEffect, useMemo, useState } from 'react'
import { Icon } from './Icon'
import { Button } from '@/components/ui/button'
import { useEscape } from './useEscape'
import { useT } from '../i18n'
import Board from './Board'
import DiceRow, { Die } from './Dice'
import { MoveArrows } from './MatReview'
import { CubeAnalysis, CubeEstimate } from './CubeAnalysis'
import { cubeDisplayMoney, type CubeDisplay } from '../engine/cubeEquity'
import { matchCubeDisplay } from '../engine/matchCube'
import { useBoardDir } from './boardDirection'
import { useSwapStones } from './pieceColors'
import { pipCount } from '../engine/evaluate'
import { divisionOfPR } from '../badges'
import { buildMatXg, withGameIndex, gameStartScores, type GameResultInput } from '../matExport'
import { fetchGameLogMat, fetchMatchMat } from '../api'
import type { GameState, Player, Step } from '../engine/types'

export interface LogEntry {
  notation: string
  best: string
  loss: number // HAM (money) equity kaybı — tekil hamle equity detayı için
  // Maç-bağlamına göre ayarlanmış (match-aware EMG) PR kaybı; otoriter PR bunu kullanır.
  // Oyun kararlaşmışsa (ör. rakip zaten kazanmış) ham loss yüksek olsa da bu ~0 olur.
  prAdjustedEquityLoss?: number
  countsForPR?: boolean // false = zorunlu/obvious; PR paydasına girmez
  pos?: GameState
  steps?: Step[] // en iyi hamle adimlari
  player?: Player
  dice?: number[]
  playedSteps?: Step[]
  cands?: { notation: string; equity: number; steps: Step[]; probs?: number[] | null }[]
  probs?: number[]
  seq?: number
  game?: number // Mat Analiz FAZ 2: hangi oyun (game index) — hamle listesinde GAME ayirici icin
  cube?: {
    win: number
    equity: number
    recommended: string
    chosen: string
    correct: boolean
    isResponse?: boolean
    equities?: { noDouble?: number; doublePass?: number; doubleTake?: number }
    highlight?: string | null
    recommendedText?: string | null
    loss?: number
  }
}

interface Props {
  mode: 'stats' | 'analysis'
  log: LogEntry[]
  humanColor?: Player // istatistik yalnizca insanin hamlelerini saysin (bot haric)
  matchLength?: number // .mat basligi icin mac hedefi ( or. "3 point match")
  whiteName?: string // .mat oyuncu adlari
  blackName?: string
  // OTORITER oyun sonuclari (kazanan + gercek puan), oyun sirasiyla. XG disa aktariminda logdaki
  // zorunlu bitiren-hamle eksigi yuzunden tahta-tekrari sonuc bulamazsa buradan doldurulur.
  gameResults?: GameResultInput[]
  // OTORITER MAC SONUCU (kazanan + final skor). Son oyunun sonucu logdan cikmazsa (online rakibin
  // kazanan hamlesi eksik / eski truncated log) son care: tamamlanan mac DAIMA sonuc satiri alsin.
  matchResult?: { winner: Player; score: { white: number; black: number } }
  matchUid?: string // maçın kanonik kimliği (game_logs uid); sunucudan tek-kaynak .mat için
  matchDbId?: number // Maç Analizleri: DB maç id'si -> /me/matches/{id}/mat kanonik .mat (game_logs uid yoksa)
  classic?: boolean // Klasik Tavla: .mat dosyası yok -> "Dışa aktar" butonu gizlenir
  luck?: { white: import('../analysis/matchSummary').LuckInfo | null; black: import('../analysis/matchSummary').LuckInfo | null } // Maç Özeti şansı (mwc/cost/jokers)
  // TEK-KAYNAK PR: sunucu-otoriter (gnubg) PR — verilirse Maç Özeti Performans/Pul/Küp bu değerlerle
  // gösterilir (log'dan yeniden hesaplanmaz) -> sonuç kartı/analiz/istatistik AYNI tek doğru PR.
  authPr?: { white: import('../analysis/matchSummary').AuthPr | null; black: import('../analysis/matchSummary').AuthPr | null }
  // GÖMÜLÜ: üst bir .register-overlay.page (ör. Maç Analizleri) İÇİNDE sayfa içeriği olarak render et.
  // İç-içe .page overlay (position:fixed tuzağı) olmasın -> overlay yerine akan .report-embed sarmalı.
  embedded?: boolean
  // Motor rozeti: 'motor' + ok=true → "TavlaTVMotor" rozeti; 'motor' + ok=false → hata mesajı.
  // Yoksa/gnubg → mevcut görünüm (değişiklik yok).
  engine?: 'motor' | 'gnubg'
  motorError?: boolean
  onClose: () => void
}

// PR/hata sınıflaması için kullanılacak kayıp: maç-bağlamlı (prAdjusted) varsa onu kullan
// (otoriter gnubg_pr ile aynı), yoksa eski ham loss'a düş. Negatif olmaz. ÇÖP KALKANI: tek karar
// kaybı >3 EMG = bozuk eval -> 3'e tavanla (backend CHK_LOSS_MAX ile aynı; PR milyonlara şişmesin).
export const prLoss = (e: LogEntry) => Math.min(3, Math.max(0, e.prAdjustedEquityLoss ?? e.loss ?? 0))

// Saf yardımcı: hangi engine durumunda rozet/hata gösterilecek (test edilebilir).
// engine=motor+ok=true  → rozet; engine=motor+ok=false → hata; gnubg/undefined → ikisi de yok.
export function engineBadgeState(engine?: 'motor' | 'gnubg', ok?: boolean): { showBadge: boolean; showError: boolean } {
  if (engine !== 'motor') return { showBadge: false, showError: false }
  return { showBadge: ok !== false, showError: ok === false }
}

// Equity kaybina gore sinif (renk + etiket anahtari)
function band(loss: number): { cls: string; key: string } {
  if (loss < 0.02) return { cls: 'good', key: 'rep.perfect' }
  if (loss < 0.04) return { cls: 'ok', key: 'rep.minor' }
  if (loss < 0.08) return { cls: 'bad', key: 'rep.error' }
  return { cls: 'blunder', key: 'rep.blunder' }
}

// Oynanan konumun mover-perspektifli kazanma yuzdesi (probs[0..2] = kazanma)
function winPct(probs?: number[]): number | null {
  if (!probs || probs.length < 3) return null
  return Math.round((probs[0] + probs[1] + probs[2]) * 100)
}
// Kaybedenin MARS (gammon) + beşmars kayıp yüzdesi (probs[4]=mars, probs[5]=beşmars). Kazanma %0
// olsa bile mars kaçınma puanlanır -> bu satır "neden ceza aldım?" sorusunu açıklar.
function loseGammonPct(probs?: number[]): number | null {
  if (!probs || probs.length < 6) return null
  return Math.round((probs[4] + probs[5]) * 100)
}

export default function MatchReport({
  mode,
  log: rawLog,
  authPr,
  humanColor,
  matchLength = 1,
  whiteName = 'White',
  blackName = 'Black',
  gameResults,
  matchUid,
  matchDbId,
  classic,
  embedded,
  engine,
  motorError,
  onClose,
}: Props) {
  const { t } = useT()
  useEscape(onClose)
  // Analiz modunda ekranın en altında SABİT hamle-nav çubuğu (.an-nav, ≤720px) var. Body'ye
  // `has-an-nav` ekle -> "En Üste Git" düğmesi CSS'te bu çubuğun ÜSTÜNE çıksın (üstüne binmesin).
  useEffect(() => {
    if (mode !== 'analysis') return
    document.body.classList.add('has-an-nav')
    return () => document.body.classList.remove('has-an-nav')
  }, [mode])
  // OYUN AYRACI: canlı maç-sonu logu (gnubg review / matchLog) `game` taşımaz -> seq'ten türet
  // (zaten varsa dokunmaz). Böylece sıralı listede "— OYUN N —" ayracı + rozet her yerde görünür.
  const log = useMemo(() => withGameIndex(rawLog), [rawLog])
  // Analiz kapsami: 'mine' = benim hamlelerim, 'opp' = rakibin hamleleri, 'all' = iki taraf.
  // 'all' + "Sirala gore" -> hamleler seq'e gore ic ice (karsilikli) listelenir; oyunun
  // gidisatini iki taraftan sirayla takip edersin.
  // humanColor yoksa (bot-vs-bot/izleyici) ayrim anlamsiz -> hepsi gosterilir (toggle gizli).
  const [scope, setScope] = useState<'mine' | 'opp' | 'all'>('mine')
  // Hata türü: 'all' = pul+küp, 'checker' = yalnız pul (tas) hamleleri, 'cube' = yalnız küp kararları.
  const [kind, setKind] = useState<'all' | 'checker' | 'cube'>('all')
  const inKind = (e: LogEntry) => kind === 'all' || (kind === 'cube' ? !!e.cube : !e.cube)
  // Etkin insan rengi: kaydedilmis maclarda hc bazen ters gelebiliyor (eski kayit / online
  // senkron). "Benim" tarafinda hic analiz edilebilir hamle yokken rakip tarafinda varsa
  // etiketleme kesinlikle terstir -> otomatik cevir. Dogru veride tetiklenmez.
  const effHuman: Player | undefined = (() => {
    if (!humanColor) return humanColor
    const other: Player = humanColor === 'white' ? 'black' : 'white'
    const mineN = log.filter((e) => !e.cube && e.player === humanColor).length
    const oppN = log.filter((e) => !e.cube && e.player === other).length
    return mineN === 0 && oppN > 0 ? other : humanColor
  })()
  const inScope = (e: LogEntry) =>
    !effHuman || scope === 'all' || (scope === 'mine' ? e.player === effHuman : e.player !== effHuman)
  // Küp satırı KİMİN: 2. tekil şahıs ("Katladın") rakibin küpünde "ben mi katladım?" belirsizliği
  // yaratıyordu -> rakip aksiyonunda 3. şahıs ("Rakip katladı"). effHuman yoksa (bot/izleyici) ayrım yok.
  const cubeIsOpp = (e: LogEntry) => !!e.player && !!effHuman && e.player !== effHuman
  const cubeChoseLabel = (e: LogEntry) => t(`cube.chose.${cubeIsOpp(e) ? 'opp.' : ''}${e.cube!.chosen}`)
  // Karar kaybı: KÜP girdisinde kayıp cube.loss'ta (top-level e.loss değil); pul hamlesinde prLoss.
  // Hem pul hem küp kararları aynı listede/sıralamada dürüst karşılaştırılsın diye tek yardımcı.
  const lossOf = (e: LogEntry) =>
    e.cube ? Math.min(3, Math.max(0, e.cube.loss ?? 0)) : prLoss(e)
  // Hatali kararlar (equity kaybi >= 0.02) — analiz varsayilani bunlar (pul + KÜP dahil)
  const mistakes = log
    .map((e, i) => ({ e, i }))
    .filter(({ e }) => lossOf(e) >= 0.02 && inScope(e) && inKind(e))
  const firstAnalyzable = log.findIndex((e) => e.pos && !e.cube)
  const firstMistake = mistakes.find(({ e }) => e.pos)?.i ?? (firstAnalyzable >= 0 ? firstAnalyzable : 0)
  // Detaya girince listenin 1. SATIRINDAN başla. Varsayılan sıralama "En Kötüler" (worstFirst)
  // olduğundan 1. satır = en ağır hata; sel'i buna eşitle ki tahta + vurgulanan satır + liste tepesi
  // UYUŞSUN (önceden sel=kronolojik-ilk hata -> worst-first listede 1. satır olmayıp detaya girince
  // seçili satır görünmüyordu — kullanıcı "beni 1. hatadan başlat" dedi).
  const firstRow = mistakes.length
    ? mistakes.reduce((best, m) => (lossOf(m.e) > lossOf(best.e) ? m : best)).i
    : firstMistake
  const [worstFirst, setWorstFirst] = useState(mistakes.length > 0) // varsayilan: sadece hatalar
  const [sel, setSel] = useState(firstRow)
  // Sağ panel (aday/detay) sekmesi: 'cands' = En İyi N Hamle, 'cube' = Küp Durumu (seçili hamle).
  const [candTab, setCandTab] = useState<'cands' | 'cube'>('cands')
  // Aday listesinde OYNANAN adayin indexi; -1 = oynanan hamle top listede yok (blunder)
  // -1 durumunda tahtada gercek oynanan adimlar (playedSteps) gosterilir.
  const playedCandIdx = (e?: LogEntry) => e?.cands?.findIndex((c) => c.notation === e.notation) ?? -1
  // Tahtada gosterilen aday: acilis + secimde OYNANAN hamle (senin oynadigin). Adaylardan
  // (1-5) tiklayarak diger olasiliklarin oklarini gorursun.
  const [candIdx, setCandIdx] = useState(() => playedCandIdx(log[firstRow]))
  // candIdx === PREMOVE: "Hamle Öncesi" — tahta karar anındaki ham pozisyonu OKSUZ gösterir
  // (hiçbir aday/oynanan ok çizilmez). Liste en üstünde seçilebilir satır.
  const PREMOVE = -2
  // Aday hamle limiti viewport'a göre: web (>720px) En İyi 10, mobil En İyi 3 (kullanıcı isteği).
  // "Tümünü göster" ile her ikisinde de tamamı açılır.
  const [isNarrow, setIsNarrow] = useState(
    () => typeof window !== 'undefined' && !!window.matchMedia?.('(max-width: 720px)').matches,
  )
  useEffect(() => {
    if (typeof window === 'undefined' || !window.matchMedia) return
    const mq = window.matchMedia('(max-width: 720px)')
    const on = () => setIsNarrow(mq.matches)
    mq.addEventListener('change', on)
    return () => mq.removeEventListener('change', on)
  }, [])
  const CAND_LIMIT = isNarrow ? 5 : 10 // mobil: en iyi 5 hamle (kullanıcı); masaüstü 10
  const [showAllCands, setShowAllCands] = useState(false)
  const [boardDir] = useBoardDir()
  const [swapStones] = useSwapStones()

  // Kup kararlari ayri gosterilir; tas oyunu istatistigi/listesi kup satirlarini haric tutar
  const cubeLog = effHuman
    ? log.filter((e) => e.cube && e.player === effHuman)
    : log.filter((e) => e.cube)
  // Istatistik yalnizca insanin hamleleri; analiz listesi iki tarafi da gosterir
  const statLog = (effHuman ? log.filter((e) => e.player === effHuman) : log).filter(
    (e) => !e.cube,
  )
  const counts = { good: 0, ok: 0, bad: 0, blunder: 0 }
  let worst: LogEntry | null = null
  for (const e of statLog) {
    counts[band(prLoss(e)).cls as keyof typeof counts]++
    if (!worst || prLoss(e) > prLoss(worst)) worst = e
  }

  // Sira: ONCE oyun (game) index'i -> oyunlar 1,2,3… sirayla bloklanir (yoksa seq oyunlar
  // arasi karisip OYUN 2 en uste cikabiliyordu); oyun ICINDE seq'e gore (async bot kayitlari
  // dogru yere otursun); seq yoksa dizideki sira.
  const ordered = log
    .map((e, i) => ({ e, i }))
    .filter(({ e }) => inScope(e) && inKind(e))
    .sort((a, b) => (a.e.game ?? 0) - (b.e.game ?? 0) || (a.e.seq ?? a.i) - (b.e.seq ?? b.i))
  // En Kötüler: ÖNCE oyuna göre blokla (1. oyunun en kötüleri, 2. oyununki…), oyun İÇİNDE kayba göre
  // (en ağır üstte). Böylece hata hangi oyunda görülür (kullanıcı isteği) — düz global sıralama değil.
  const rows = worstFirst
    ? mistakes.slice().sort((a, b) => (a.e.game ?? 0) - (b.e.game ?? 0) || (a.e.seq ?? a.i) - (b.e.seq ?? b.i))
    : ordered
  // Maç kaç oyun sürdü? (game index'leri) -> 1'den fazlaysa oyun ayracı/rozeti göster.
  const gameCount = new Set(log.filter((e) => e.game != null).map((e) => e.game)).size
  // "En Kötüler" sırasında satır, oyunundaki kaçıncı karar (hamle) olduğunu da göstersin — kullanıcı
  // sıralı listede yerini bulamıyordu. Oyun-içi 1-tabanlı sıra (tüm log üzerinden, scope'tan bağımsız).
  const moveNoByIdx = useMemo(() => {
    const m = new Map<number, number>()
    const per: Record<number, number> = {}
    log
      .map((e, i) => ({ e, i }))
      .sort((a, b) => (a.e.game ?? 0) - (b.e.game ?? 0) || (a.e.seq ?? a.i) - (b.e.seq ?? b.i))
      .forEach(({ e, i }) => {
        const g = e.game ?? 0
        per[g] = (per[g] ?? 0) + 1
        m.set(i, per[g])
      })
    return m
  }, [log])
  // O anki hamlenin oyunu BAŞLAMADAN önceki maç skoru (tahta üstünde "oyun kaç kaç"). gameResults
  // (canlı maç) verilmişse otoriter, yoksa log'dan türetilir (geçmiş analizler). Tek oyunlu/1-puanlık
  // maçta anlamsız (hep 0-0) -> yalnız çok oyunlu ya da 1'den uzun maçta göster.
  // GÜVENLİK: tahta-üstü skor türetmesi (kozmetik) bazı çok-oyunlu loglarda throw edebiliyordu ->
  // TÜM analiz ekranını çökertiyordu ("Bir şeyler ters gitti"). try/catch ile izole: hata olursa
  // skor overlay'i gizlenir ama analiz AÇILIR. (ponytail: kozmetik alt-özellik ana görünümü düşürmemeli.)
  const gameScores = useMemo(() => {
    try {
      return gameStartScores(log, matchLength, gameResults)
    } catch (e) {
      console.error('gameStartScores failed', e)
      return [] as { white: number; black: number }[]
    }
  }, [log, matchLength, gameResults])
  const showScore = matchLength > 1 || gameCount > 1

  // KÜP DURUMU tab'ı: seçili hamlenin (gerçek küp kararı OLMAYAN) küp tahmini. Çok-puanlı maçta
  // SKOR-FARKINDA (matchCubeDisplay — away'ler oyun-başı skordan), aksi halde para modeli.
  const cubeEstimateFor = (e?: LogEntry): CubeDisplay | null => {
    if (!e?.probs || e.probs.length < 6) return null
    if (matchLength > 1) {
      const sc = gameScores[e.game ?? 0] ?? { white: 0, black: 0 }
      const mover = e.player ?? 'white'
      const myScore = mover === 'white' ? sc.white : sc.black
      const oppScore = mover === 'white' ? sc.black : sc.white
      const myAway = Math.max(1, matchLength - myScore)
      const oppAway = Math.max(1, matchLength - oppScore)
      return matchCubeDisplay(e.probs, 1, myAway, oppAway)
    }
    return cubeDisplayMoney(e.probs)
  }

  // Kup tavsiyesi etiketi (take/drop veya double-* icin dogru anahtar)
  const recLabel = (rec: string) =>
    rec === 'take' ? t('cube.advTake') : rec === 'drop' ? t('cube.advDrop') : t(`cube.adv.${rec}`)

  const cur = log[sel]
  // Tahtada hangi hamle: secili aday varsa o, yoksa oynanan
  const viewSteps = useMemo<Step[]>(() => {
    if (!cur) return []
    if (candIdx === PREMOVE) return [] // Hamle Öncesi: ok yok
    if (candIdx >= 0 && cur.cands && cur.cands[candIdx]) return cur.cands[candIdx].steps
    return cur.playedSteps ?? cur.steps ?? []
  }, [cur, candIdx])
  // Oynanan hamlenin aday listesindeki yeri (-1: top listede yok -> ayri "Senin hamlen" satiri)
  const playedIdx = cur?.cands?.findIndex((c) => c.notation === cur.notation) ?? -1
  // Gosterilen hamle BENIM mi? RAKIP hamlesinde (veya izleyici/bot-vs-bot) "Sizin hamleniz" YANLIS
  // olur -> notr "Oynanan Hamle" yazilir (kullanici: "rakip analizinde Sizin hamleniz degil, Oynanan").
  const playedByMe = !!effHuman && cur?.player === effHuman
  const playedLabel = playedByMe ? t('rep.yourMove') : t('mrv.playedMove')

  // Tam-tahta gösterimi (MatReview ile aynı sistem: Board + kaynak→hedef okları + hayalet pullar).
  // Tahta yönü/pul rengi kullanıcı ayarından; oklar gerçek DOM konumlarını ölçer (tema-bağımsız).
  const boardState: GameState | null = cur?.pos
    ? {
        points: cur.pos.points,
        bar: cur.pos.bar,
        off: cur.pos.off,
        turn: (cur.player ?? cur.pos.turn ?? 'white') as GameState['turn'],
        dice: cur.dice ?? [],
        diceUsed: [],
      }
    : null
  // Tahtadaki küp: bu oyunun küp geçmişini (kabul edilen her "take" -> ×2, sahip=alıcı) tekrar oynat.
  const cubeForBoard: { value: number; owner: Player | null } = (() => {
    let value = 1
    let owner: Player | null = null
    for (let j = 0; j < sel; j++) {
      const e = log[j]
      if (e.game !== cur?.game) continue
      if (e.cube?.chosen === 'take' && e.player) {
        value *= 2
        owner = e.player as Player
      }
    }
    return { value, owner }
  })()
  const froms = new Set<number | 'bar'>()
  const tos = new Set<number | 'off'>()
  for (const s of viewSteps) {
    froms.add(s.from)
    tos.add(s.to)
  }
  const diceFaces = (cur?.dice ?? []).slice(0, 4).map((v) => ({ value: v, used: false }))
  const diceRow =
    boardState && cur?.player && diceFaces.length ? <DiceRow faces={diceFaces} owner={cur.player} /> : null
  // İNSAN PERSPEKTİFİ (kullanıcı isteği): analiz tahtası insanı (effHuman) HEP ALTTA gösterir —
  // oyun-içi flipBoard ile aynı his. Böylece kullanıcı o maçta SİYAH oynamış olsa bile (p2) kendini
  // hep altta/kendi tarafında görür. flipBoard maç boyunca SABİT (effHuman değişmez) -> tahta her
  // hamlede DÖNMEZ; yalnız nokta numaraları hamle sahibinin 1-24'üne geçer (numberFrom) -> notasyon,
  // etiket ve ok aynı noktayı gösterir. (effHuman yoksa -> beyaz altta, eski davranış.)
  const flipBoard = effHuman === 'black'
  // Zar hamle sahibinin ev tarafında dursun; flip'te sağ/sol görsel olarak yer değiştirir (XOR).
  const diceOnRight = (cur?.player === 'white') !== flipBoard

  function selectMove(i: number) {
    setSel(i)
    setCandIdx(playedCandIdx(log[i])) // acilista senin oynadigin hamle gosterilir
  }

  // İleri/geri gezinme: aktif sıralamadaki (rows) hatalar arası tek-tek. worstFirst'te rows
  // en-kötü→en-iyi; "Sonraki" bir sonraki kötü hataya geçer. sel log index'i, rows {e,i}[].
  // Mobilde uzun liste gizlenip bu oklar tek-pozisyon gezdirir (kullanıcı isteği).
  const rowPos = rows.findIndex((r) => r.i === sel)
  const goRel = (d: number) => {
    const np = (rowPos < 0 ? 0 : rowPos) + d
    if (np >= 0 && np < rows.length) selectMove(rows[np].i)
  }

  // Bir metni .mat dosyası olarak indir.
  function saveFile(text: string, name: string) {
    const blob = new Blob([text], { type: 'text/plain;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = name
    a.click()
    URL.revokeObjectURL(url)
  }

  // Maçı XG-uyumlu .mat olarak dışa aktar.
  //
  // OTORİTER KAYNAK: sunucu (.mat = birleşik game_logs -> MatFromLog -> MatSerializer) -> AYNI maç
  // (uid) DAİMA AYNI deterministik dosya. Kayıt best-effort flush edildiğinden henüz düşmemiş
  // olabilir -> kısa retry. Sunucu hâlâ veremezse (flush yarışı/erişim) SESSİZ yerel yedek
  // (buildMatXg) devreye girer -> buton ASLA boşa düşmez, "hazırlanıyor" uyarısı GÖSTERİLMEZ.
  async function exportMat() {
    if (matchUid) {
      for (let attempt = 0; attempt < 3; attempt++) {
        try {
          const { mat, filename } = await fetchGameLogMat(matchUid)
          saveFile(mat, filename)
          return
        } catch {
          if (attempt < 2) await new Promise((r) => setTimeout(r, 500 * (attempt + 1)))
        }
      }
    }
    // Maç Analizleri: game_logs uid yok ama DB maç id'si var -> KANONİK .mat sunucudan
    // (match_results.log -> matText, gnubg review ile aynı kaynak). Butonun sessizce boşa
    // düştüğü yol buydu; buradan indirilir.
    if (matchDbId != null) {
      for (let attempt = 0; attempt < 3; attempt++) {
        try {
          const { mat, filename } = await fetchMatchMat(matchDbId)
          saveFile(mat, filename)
          return
        } catch {
          if (attempt < 2) await new Promise((r) => setTimeout(r, 500 * (attempt + 1)))
        }
      }
    }
    // Sessiz yerel yedek: sunucu kaydı henüz hazır değil/erişilemedi (uyarı gösterme).
    const now = new Date()
    const p2 = (n: number) => String(n).padStart(2, '0')
    const eventDate = `${now.getFullYear()}.${p2(now.getMonth() + 1)}.${p2(now.getDate())}`
    const eventTime = `${p2(now.getHours())}.${p2(now.getMinutes())}`
    // buildMatXg, sonuçsuz bir ARA oyun bulursa (previousGame.result=null) BOZUK .mat üretmek
    // yerine HATA fırlatır (bkz. matExport.resolveGameResult). Yerel yedek bu durumda dosya
    // yazamaz -> logla ve sessizce çık (kanonik kaynak sunucudur; yedek imkânsız değeri yazmaz).
    let text: string
    try {
      text = buildMatXg(log, {
        matchLength,
        whiteName,
        blackName,
        matchId: matchUid ?? '0', // stabil kimlik (Date.now DEĞİL) -> yedek bile aynı uid=aynı header
        eventDate,
        eventTime,
        results: gameResults,
      })
    } catch (err) {
      console.error('MAT yerel yedek üretilemedi (sonuçsuz oyun) — dışa aktarma durduruldu:', err)
      return
    }
    const clean = (s: string | undefined, fb: string) =>
      (s ?? '').replace(/\s+/g, '').replace(/[^\p{L}\p{N}_-]/gu, '') || fb
    const fileDate = `${p2(now.getDate())}-${p2(now.getMonth() + 1)}-${now.getFullYear()}`
    const fname =
      [clean(whiteName, 'Player1'), clean(blackName, 'Player2'), fileDate, clean(matchUid ?? '', 'mac')]
        .filter(Boolean)
        .join('_') + '.mat'
    saveFile(text, fname)
  }

  return (
    <div
      className={embedded ? 'report-embed' : `register-overlay modal report-overlay${mode === 'analysis' ? ' page report-page' : ''}`}
      onClick={embedded ? undefined : onClose}
    >
      <div className="report-card" onClick={(e) => e.stopPropagation()}>
        <div className="report-head">
          <h2>
            {mode === 'stats' ? <Icon name="chart" size={20} /> : <Icon name="search" size={20} />}{' '}
            {mode === 'stats' ? t('rep.statsTitle') : t('rep.analysisTitle')}
            {engineBadgeState(engine, motorError ? false : true).showBadge && (
              <span className="rep-engine-badge">TavlaTVMotor</span>
            )}
          </h2>
          <div className="report-head-actions">
            <Button variant="ghost" size="icon" className="modal-close" onClick={onClose} aria-label={t('common.close')}>
              <Icon name="x" size={18} />
            </Button>
          </div>
        </div>
        <div className="report-body">
          {motorError ? (
            <p className="rep-motor-error">Motor analizi yok — bu maç için TavlaTVMotor analizi henüz hazır değil veya bir hata oluştu.</p>
          ) : log.length === 0 ? (
            <p className="register-sub">{t('rep.empty')}</p>
          ) : mode === 'stats' ? (
            <div className="report-stats">
              {(() => {
                // Ana PR başlığı TEK-KAYNAK: sunucu-otoriter (gnubg) overall PR varsa ONU göster
                // SADECE GNUBG (direktif): yalnız otoriter authPr; log türevi `pr` fallback KALDIRILDI
                // (gnubg yoksa PR başlığı hiç gösterilmez).
                const hc = effHuman ?? humanColor
                const headPr = hc && authPr ? (authPr[hc]?.pr ?? null) : null
                return headPr != null && (
                  <div className="rep-pr">
                    <span className="rep-pr-num">
                      PR <b>{headPr.toFixed(2)}</b>
                    </span>
                    <span
                      className="rep-pr-title"
                      style={{ color: divisionOfPR(headPr).color, borderColor: divisionOfPR(headPr).color }}
                    >
                      <Icon name={divisionOfPR(headPr).icon} size={14} /> {t(divisionOfPR(headPr).key)}
                    </span>
                  </div>
                )
              })()}
              {/* Pul (checker) PR + Küp (cube) PR AYRI AYRI — toplam PR'ın altında (sunucu-otoriter). */}
              {(() => {
                const c = effHuman ?? humanColor
                const ap = c && authPr ? authPr[c] : null
                const ck = ap?.checker ?? null
                const cb = ap?.cube ?? null
                if (ck == null && cb == null) return null
                return (
                  <div className="rep-pr-split">
                    {ck != null && (
                      <div className="rep-line">
                        <span>{t('mr.checkerPr')}</span>
                        <b>{ck.toFixed(2)}</b>
                      </div>
                    )}
                    {cb != null && (
                      <div className="rep-line">
                        <span>{t('mr.cubePr')}</span>
                        <b>{cb.toFixed(2)}</b>
                      </div>
                    )}
                  </div>
                )
              })()}
              <div className="rep-line">
                <span>{t('rep.decisions')}</span>
                <b>{statLog.length}</b>
              </div>
              <div className="rep-line good">
                <span>{t('rep.perfect')}</span>
                <b>{counts.good}</b>
              </div>
              <div className="rep-line ok">
                <span>{t('rep.minor')}</span>
                <b>{counts.ok}</b>
              </div>
              <div className="rep-line bad">
                <span>{t('rep.error')}</span>
                <b>{counts.bad}</b>
              </div>
              <div className="rep-line blunder">
                <span>{t('rep.blunder')}</span>
                <b>{counts.blunder}</b>
              </div>
              {worst && prLoss(worst) > 0.001 && (
                <div className="rep-worst">
                  {t('rep.worst')}: <code>{worst.notation}</code> → <code>{worst.best}</code> (
                  {prLoss(worst).toFixed(3)})
                </div>
              )}
              {cubeLog.length > 0 && (
                <div className="rep-cube">
                  <div className="rep-cube-head">
                    <Icon name="target" size={14} /> {t('cube.decisions')}
                  </div>
                  {cubeLog.map((e, i) => (
                    <div
                      key={i}
                      className={`rep-cube-row ${e.cube!.correct ? 'ok' : 'wrong'}`}
                    >
                      <span className="rcc-chose">{cubeChoseLabel(e)}</span>
                      <span className="rcc-win">{t('cube.win')} {e.cube!.win.toFixed(0)}%</span>
                      <span className="rcc-verdict">
                        {e.cube!.correct ? (
                          <>
                            <Icon name="check" size={12} /> {t('cube.correct')}
                          </>
                        ) : (
                          recLabel(e.cube!.recommended)
                        )}
                      </span>
                    </div>
                  ))}
                </div>
              )}
            </div>
          ) : (
            <div className="analysis-layout">
              {/* Sol: hamle listesi */}
              <div className="analysis-list">
                {/* Sadeleştirilmiş filtre barı: tek görünür toggle (Sıra) + Perspektif/Tür açılır menü.
                    Native <select> = mobil + erişilebilirlik bedava, popover kütüphanesi yok. */}
                <div className="rep-filter rep-filter--bar">
                  {/* Sıra: "En Kötüler" (varsayılan seçili) SOLDA, "Sıraya Göre" SAĞDA (kullanıcı isteği). */}
                  <div className="rep-seg">
                    <Button
                      variant={worstFirst ? 'secondary' : 'ghost'}
                      aria-pressed={worstFirst}
                      onClick={() => setWorstFirst(true)}
                    >
                      {t('rep.byWorst', { n: mistakes.length })}
                    </Button>
                    <Button
                      variant={worstFirst ? 'ghost' : 'secondary'}
                      aria-pressed={!worstFirst}
                      onClick={() => setWorstFirst(false)}
                    >
                      {t('rep.byOrder')}
                    </Button>
                  </div>
                  {humanColor && (
                    <label className="rep-select">
                      <span className="rep-select__cap">{t('rep.scopeCap')}</span>
                      <select value={scope} onChange={(e) => setScope(e.target.value as typeof scope)}>
                        <option value="mine">{t('rep.scopeMine')}</option>
                        <option value="opp">{t('rep.scopeOpp')}</option>
                        <option value="all">{t('rep.scopeAll')}</option>
                      </select>
                    </label>
                  )}
                  {/* Hata türü: pul (tas) hamleleri ile küp kararlarını ayır (kullanıcı isteği). */}
                  <label className="rep-select">
                    <span className="rep-select__cap">{t('rep.kindCap')}</span>
                    <select value={kind} onChange={(e) => setKind(e.target.value as typeof kind)}>
                      <option value="all">{t('rep.kindAll')}</option>
                      <option value="checker">{t('rep.kindChecker')}</option>
                      <option value="cube">{t('rep.kindCube')}</option>
                    </select>
                  </label>
                </div>
                <div className="analysis-rows">
                  {rows.map(({ e, i }, idx) => {
                    const b = band(lossOf(e))
                    // Oyun değişince "— OYUN N —" ayracı. En Kötüler de oyuna göre bloklu olduğundan
                    // (1. oyunun en kötüleri, 2. oyununki…) her iki görünümde de ayraç gösterilir.
                    const prevGame = idx > 0 ? rows[idx - 1].e.game : undefined
                    const showSep = gameCount > 1 && e.game != null && e.game !== prevGame
                    return (
                      <Fragment key={i}>
                        {showSep && (
                          <div className="analysis-game-sep">{t('mrv.game', { n: (e.game ?? 0) + 1 })}</div>
                        )}
                        <button
                          /* 'cuberow' modifier: global '.cube' (tahta zar-küpü) position:absolute ->
                             'cube' adini kullanirsak satir tahta ustune kayar. Ayri ad ile cakisma yok. */
                          className={`analysis-row ${e.cube ? 'cuberow' : ''} ${sel === i ? 'sel' : ''}`}
                          onClick={() => selectMove(i)}
                        >
                          <span className={`aq-dot ${b.cls}`} />
                          {/* Başlık = oyundaki GERÇEK hamle no ("18. Hamle"); liste de hamle sırasına
                              dizili (kullanıcı isteği). Eski "1·2·3 + daire rozeti" yerine doğrudan hamle
                              no. moveNoByIdx yoksa (beklenmez) liste sırasına düşer. */}
                          <span className="ar-no">
                            {moveNoByIdx.has(i) ? t('rep.moveNo', { n: moveNoByIdx.get(i)! }) : `${idx + 1}.`}
                          </span>
                          {/* KÜP kararı satırı: zar/notasyon yerine küp ikonu + seçilen aksiyon (Katla/Kabul/Pas). */}
                          {e.cube ? (
                            <>
                              <span className="ar-cube">
                                <Icon name="target" size={13} />
                              </span>
                              <span className="ar-move">{cubeChoseLabel(e)}</span>
                            </>
                          ) : (
                            <>
                              {e.dice && e.dice.length >= 2 && e.player && (
                                <span className="ar-dice">
                                  <Die value={e.dice[0]} owner={e.player} used={false} />
                                  <Die value={e.dice[1]} owner={e.player} used={false} />
                                </span>
                              )}
                              <span className="ar-move">{e.notation}</span>
                            </>
                          )}
                          {lossOf(e) >= 0.005 && <span className="ar-loss">-{lossOf(e).toFixed(3)}</span>}
                        </button>
                      </Fragment>
                    )
                  })}
                </div>
              </div>

              {/* Sag: secili kararin tahtasi + (pul) siralı adaylar VEYA (küp) XG-stili küp analizi */}
              <div className="analysis-detail">
                {/* TAHTA ÜSTÜNDE MAÇ SKORU: o hamlenin oyunu başlamadan önceki "oyun kaç kaç". */}
                {showScore && boardState && (() => {
                  const s = gameScores[cur?.game ?? 0]
                  if (!s) return null
                  return (
                    <div className="an-score">
                      <span className="an-score-side"><span className="an-score-nm">{whiteName}</span><b>{s.white}</b></span>
                      <span className="an-score-sep">–</span>
                      <span className="an-score-side"><b>{s.black}</b><span className="an-score-nm">{blackName}</span></span>
                      {matchLength > 1 && <span className="an-score-len">/ {matchLength}</span>}
                    </div>
                  )
                })()}
                {cur?.cube ? (
                  <div className="an-split">
                    <div className="an-split-board">
                    {/* KÜP kararı: karar anındaki tahta (varsa) + küpün değeri/sahibi, ardından
                        XG-benzeri aksiyon tablosu (Katlama yok / Katla,Pas / Katla,Kabul + verdict). */}
                    {boardState && (
                      <div className="mrv-board-stage an-board-stage">
                        <Board
                          state={boardState}
                          selectableFroms={froms}
                          targets={tos}
                          selectedFrom={null}
                          onSelectFrom={() => {}}
                          onSelectTarget={() => {}}
                          onDragFrom={() => {}}
                          pipTop={pipCount(boardState, 'black')}
                          pipBottom={pipCount(boardState, 'white')}
                          cube={cubeForBoard}
                          flip={flipBoard}
                          numberFrom={cur?.player ?? 'white'}
                          mirror={boardDir === 'left'}
                          swapStones={swapStones}
                          centerLeft={null}
                          centerRight={null}
                        />
                      </div>
                    )}
                    </div>
                    <div className="an-split-cands">
                    <CubeAnalysis cube={cur.cube} opp={cubeIsOpp(cur)} />
                    </div>
                  </div>
                ) : cur?.pos && cur.player ? (
                  <div className="an-split">
                    <div className="an-split-board">
                    <div className="mrv-board-stage an-board-stage">
                      <Board
                        state={boardState!}
                        selectableFroms={froms}
                        targets={tos}
                        selectedFrom={null}
                        onSelectFrom={() => {}}
                        onSelectTarget={() => {}}
                        onDragFrom={() => {}}
                        pipTop={pipCount(boardState!, 'black')}
                        pipBottom={pipCount(boardState!, 'white')}
                        cube={cubeForBoard}
                        flip={flipBoard}
                        numberFrom={cur?.player ?? 'white'}
                        mirror={boardDir === 'left'}
                        swapStones={swapStones}
                        centerLeft={diceOnRight ? null : diceRow}
                        centerRight={diceOnRight ? diceRow : null}
                      />
                      <MoveArrows
                        steps={viewSteps}
                        mover={cur?.player ?? null}
                        dep={`${sel}:${candIdx}:${boardDir}:${swapStones}:${cur?.player ?? ''}:${viewSteps.map((s) => `${s.from}>${s.to}`).join(',')}`}
                      />
                    </div>
                    {/* Tahtada su an hangi hamle gosteriliyor: senin hamlen mi, bir aday mi */}
                    <div className={`an-view-label ${candIdx === PREMOVE ? '' : candIdx < 0 || candIdx === playedIdx ? 'you' : ''}`}>
                      {candIdx === PREMOVE
                        ? t('rep.beforeMove')
                        : candIdx < 0 || candIdx === playedIdx
                          ? playedLabel
                          : `#${candIdx + 1} · ${cur.cands?.[candIdx]?.notation ?? ''}`}
                    </div>
                    {winPct(cur.probs) != null && (
                      <div className="an-winbar" title={t('rep.winChance')}>
                        <div className="an-winfill" style={{ width: `${winPct(cur.probs)}%` }} />
                        <span className="an-winlabel">
                          {t('rep.winChance')}: {winPct(cur.probs)}%
                        </span>
                      </div>
                    )}
                    {/* MARS kaybı: kazanma %0 iken bile anlamlı (mars/beşmars kaçınma puanlanır).
                        Yalnız risk varken (>0) göster; "neden %0'da ceza aldım" sorusunu açıklar. */}
                    {(() => {
                      const lg = loseGammonPct(cur.probs)
                      return lg != null && lg > 0 ? (
                        <div className="an-marsbar" title={t('rep.marsLoss')}>
                          <div className="an-marsfill" style={{ width: `${lg}%` }} />
                          <span className="an-winlabel">
                            {t('rep.marsLoss')}: {lg}%
                          </span>
                        </div>
                      ) : null
                    })()}
                    </div>
                    <div className="an-split-cands">
                    {/* Sağ panel sekmeleri: En İyi N Hamle | Küp Durumu (o an seçili hamle). */}
                    <div className="an-dtabs">
                      <button
                        className={`an-dtab ${candTab === 'cands' ? 'on' : ''}`}
                        onClick={() => setCandTab('cands')}
                      >
                        {t('rep.bestN', { n: Math.min(CAND_LIMIT, (cur.cands ?? []).length) })}
                      </button>
                      {/* Mobil: "okları gösterme" (ham pozisyon) MİNİK ikon düğmesi — iki sekme arasında.
                          Masaüstünde aday listesindeki tam buton kullanılır -> base'de gizli (≤720px CSS). */}
                      <button
                        type="button"
                        className={`an-premove-mini ${candIdx === PREMOVE ? 'on' : ''}`}
                        onClick={() => setCandIdx(candIdx === PREMOVE ? (playedIdx >= 0 ? playedIdx : -1) : PREMOVE)}
                        title={t('rep.beforeMove')}
                        aria-label={t('rep.beforeMove')}
                      >
                        <Icon name="navigation-off" size={15} />
                      </button>
                      <button
                        className={`an-dtab ${candTab === 'cube' ? 'on' : ''}`}
                        onClick={() => setCandTab('cube')}
                      >
                        {t('rep.tabCube')}
                      </button>
                    </div>
                    {candTab === 'cands' ? (
                    <div className="an-cands">
                      {/* EN ÜSTTE: "Hamle Öncesi" — tahtayı oksuz (ham pozisyon) göster. */}
                      <button
                        className={`an-cand an-cand-pre ${candIdx === PREMOVE ? 'view' : ''}`}
                        onClick={() => setCandIdx(PREMOVE)}
                        title={t('rep.beforeMove')}
                        aria-label={t('rep.beforeMove')}
                      >
                        <Icon name="navigation-off" size={16} />
                      </button>
                      {(showAllCands ? (cur.cands ?? []) : (cur.cands ?? []).slice(0, CAND_LIMIT)).map((c, ci) => {
                        const diff = c.equity - (cur.cands![0]?.equity ?? c.equity)
                        const isPlayed = ci === playedIdx // oynadığın hamle ilk 5'te ise YERİNDE işaretle
                        return (
                          <button
                            key={ci}
                            className={`an-cand ${candIdx === ci ? 'view' : ''} ${isPlayed ? 'played you' : ''}`}
                            onClick={() => setCandIdx(ci)}
                          >
                            {/* Severity noktası: best'ten uzaklık (yeşil→sarı→turuncu→kırmızı). */}
                            <span className={`aq-dot ${band(Math.max(0, -diff)).cls}`} />
                            <span className="an-rank">{ci + 1}</span>
                            <span className="an-cmove">{c.notation}</span>
                            <span className={`an-eq ${diff < -0.001 ? 'neg' : 'pos'}`}>
                              {diff.toFixed(3)}
                              {ci === 0 && (
                                <span style={{ opacity: 0.6, fontWeight: 400 }}>
                                  {' '}
                                  ({c.equity >= 0 ? '+' : ''}
                                  {c.equity.toFixed(3)})
                                </span>
                              )}
                            </span>
                            <span className="an-tags">
                              {ci === 0 && (
                                <span className="an-star" title={t('rep.best')}>
                                  <Icon name="star" size={13} />
                                </span>
                              )}
                              {isPlayed && (
                                <span className="an-you-tag">
                                  <Icon name="user" size={12} /> {playedLabel}
                                </span>
                              )}
                            </span>
                          </button>
                        )
                      })}
                      {/* Oynadığın hamle ilk 5'te DEĞİLSE (ya da listede yok): GERÇEK sıra numarasıyla
                          en alta ekle (kullanıcı isteği). showAll açıkken zaten yerinde görünür. */}
                      {cur.notation && (playedIdx < 0 || (playedIdx >= CAND_LIMIT && !showAllCands)) && (
                        <button
                          className={`an-cand played you ${candIdx === (playedIdx >= 0 ? playedIdx : -1) ? 'view' : ''}`}
                          onClick={() => setCandIdx(playedIdx >= 0 ? playedIdx : -1)}
                        >
                          <span className={`aq-dot ${band(prLoss(cur)).cls}`} />
                          <span className="an-rank">{playedIdx >= 0 ? playedIdx + 1 : '·'}</span>
                          <span className="an-cmove">{cur.notation}</span>
                          <span className="an-eq neg">
                            {prLoss(cur) >= 0.005 ? `-${prLoss(cur).toFixed(3)}` : '—'}
                          </span>
                          <span className="an-tags">
                            <span className="an-you-tag">
                              <Icon name="user" size={12} /> {playedLabel}
                            </span>
                          </span>
                        </button>
                      )}
                      {/* 30'dan fazla aday varsa: en altta tumunu goster / daha az goster */}
                      {(cur.cands?.length ?? 0) > CAND_LIMIT && (
                        <button
                          type="button"
                          className="an-cands-more"
                          onClick={() => setShowAllCands((v) => !v)}
                        >
                          {showAllCands
                            ? t('rep.showLess')
                            : t('rep.showAll', { n: cur.cands!.length })}
                        </button>
                      )}
                    </div>
                    ) : (
                      <div className="an-cube-tab">
                        {/* O an seçili hamlenin küp durumu: gerçek küp kararı turunda saklı
                            (hassas) veri, diğer hamlelerde probs'tan türetilmiş TAHMİNİ. */}
                        {cur?.cube ? (
                          <CubeAnalysis cube={cur.cube} opp={cubeIsOpp(cur)} />
                        ) : (() => {
                          const d = cubeEstimateFor(cur)
                          return d ? (
                            <CubeEstimate d={d} notation={cur?.notation} />
                          ) : (
                            <div className="an-cube-none">{t('rep.cubeNoData')}</div>
                          )
                        })()}
                      </div>
                    )}
                    </div>
                  </div>
                ) : (
                  <p className="register-sub small">{t('rep.selectMove')}</p>
                )}
                {/* İleri/geri gezinme (altta): aktif sıralamadaki hatalar arası tek-tek + konum
                    (k / N). Mobilde uzun liste gizli -> bu oklar tek-pozisyon gezdirir. */}
                {rows.length > 0 && (
                  <div className="an-nav">
                    <button
                      type="button"
                      className="an-nav-btn"
                      onClick={() => goRel(-1)}
                      disabled={rowPos <= 0}
                      aria-label={t('rep.prevMove')}
                    >
                      <Icon name="caret-left" size={20} />
                    </button>
                    <span className="an-nav-mid">
                      <span className="an-nav-you">
                        <span className={`aq-dot ${band(prLoss(cur)).cls}`} />
                        <span className="an-nav-move">{cur?.notation || '—'}</span>
                        <span className="an-you-tag">
                          <Icon name="user" size={11} /> {playedLabel}
                        </span>
                        <span className="an-eq neg">
                          {prLoss(cur) >= 0.005 ? `-${prLoss(cur).toFixed(3)}` : '—'}
                        </span>
                      </span>
                      <span className="an-nav-pos">{(rowPos < 0 ? 0 : rowPos) + 1} / {rows.length}</span>
                    </span>
                    <button
                      type="button"
                      className="an-nav-btn"
                      onClick={() => goRel(1)}
                      disabled={rowPos < 0 || rowPos >= rows.length - 1}
                      aria-label={t('rep.nextMove')}
                    >
                      <Icon name="caret-right" size={20} />
                    </button>
                  </div>
                )}
              </div>
            </div>
          )}
          {/* Klasik Tavla'da .mat dosyası yok -> "Dışa aktar" gizli (küp yok + otomatik analiz kapalı). */}
          {log.length > 0 && !classic && (
            <div className="mt-3.5 flex justify-center">
              <Button variant="outline" onClick={() => void exportMat()}>
                <Icon name="install" size={14} /> {t('rep.export')}
              </Button>
            </div>
          )}
        </div>
      </div>
    </div>
  )
}
