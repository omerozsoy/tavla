import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { Icon } from './Icon'
import { Button } from '@/components/ui/button'
import { useEscape } from './useEscape'
import { useT } from '../i18n'
import Board from './Board'
import DiceRow, { Die } from './Dice'
import { useBoardDir } from './boardDirection'
import { useSwapStones } from './pieceColors'
import { pipCount } from '../engine/evaluate'
import { applyStep } from '../engine/moves'
import { divisionOfPR } from '../badges'
import MatchSummary from './MatchSummary'
import { withGameIndex } from '../matExport'
import { prLoss, type LogEntry } from './MatchReport'
import { CubeAnalysis } from './CubeAnalysis'
import type { GameState, Step, Player } from '../engine/types'

// Mat Analiz FAZ 2: yüklenen .mat maçının HAMLE-HAMLE görüntüleyicisi (HedgeHog benzeri
// tam-ekran üç panel): sol = hamle listesi (oyuncu + hata filtreli), orta = tahta + oyuncu
// adları + pip + zar, sağ = kazanma olasılıkları + sıralı aday hamleler.
// Üstünde açılışta "Analiz Tamamlandı" özet popup'ı (kapatınca görüntüleyici kalır).

function band(loss: number): 'good' | 'ok' | 'bad' | 'blunder' {
  if (loss < 0.02) return 'good'
  if (loss < 0.04) return 'ok'
  if (loss < 0.08) return 'bad'
  return 'blunder'
}

// Hamle/küp BİRLEŞİK equity kaybı: küp kararında cube.loss (0..3 kırpık, matchSummary.cubeCost
// ile birebir), aksi halde checker prLoss. Liste nokta-rengi + hata filtresi + işaret bunu kullanır
// -> kaçırılan double / yanlış take-pass da checker hataları gibi KIRMIZI + işaretli + süzülebilir.
const entryLoss = (e: LogEntry): number =>
  e.cube ? Math.min(3, Math.max(0, e.cube.loss ?? e.loss ?? 0)) : prLoss(e)
const pct = (v: number) => '%' + (v * 100).toFixed(1)
// "Pul Oyunu (PR)" -> "Pul Oyunu": mini bileşen etiketleri için parantezli eki at (tüm dillerde).
const shortLbl = (s: string) => s.replace(/\s*\([^)]*\)\s*$/, '')

// ---- Özet (popup): hamle-inceleme log'undan per-oyuncu hata istatistikleri ----
export interface MatSummaryPlayer {
  name: string
  blunders: number
  errors: number
  inaccuracies: number
  equityLost: number
  erMemg: number // (kayıp/karar)×1000
  xr: number // (kayıp/karar)×500 = XG PR (GENEL: checker+cube havuzlanmış)
  checkerXr: number // yalnız pul oyunu PR (mini gösterim)
  cubeXr: number | null // yalnız küp PR (XG-birebir: ≥1 küp kararında göster, 0'da null -> '—')
  missedDoubles: number
  decisions: number
}
export interface MatSummary {
  players: MatSummaryPlayer[] // [0]=beyaz (names[0]), [1]=siyah (names[1])
  durationMs: number
}
export function computeSummary(log: LogEntry[], names: string[] | null, durationMs: number): MatSummary {
  const colors: Array<'white' | 'black'> = ['white', 'black']
  const players = colors.map((c, i) => {
    // PR = checker + KÜP birlikte havuzlanır (gnubg/XG "Performance Rating" tanımı) -> üst bar
    // ve özet, Maç Özeti/Sonuç ekranıyla AYNI genel PR'ı gösterir (checker-only sapma yok;
    // kullanıcı "mat analizde 6.1, sonuçta 8.34" tutarsızlığının kökü buydu). Maliyet: checker ->
    // maç-bağlamlı prLoss; küp -> cube.loss (yoksa e.loss). matchSummary.cubeCost/prLoss ile birebir.
    // "(no move)" ZORUNLU non-karar -> sayma; countsForPR=false (zorunlu/obvious) paydaya girmez.
    // Küp kaybı ÇÖP KALKANI ile 3.0'a tavanlanır (gnubg aşırı equity -> milyonluk PR; bkz matchSummary).
    const cost = (e: LogEntry): number => (e.cube ? Math.min(3, Math.max(0, e.cube.loss ?? e.loss ?? 0)) : prLoss(e))
    const es = log.filter(
      (e) =>
        e.player === c &&
        e.countsForPR !== false &&
        (e.cube ? true : e.pos && e.notation !== '(no move)'),
    )
    const decisions = es.length
    const equityLost = es.reduce((s, e) => s + cost(e), 0)
    const blunders = es.filter((e) => cost(e) >= 0.08).length
    const errors = es.filter((e) => cost(e) >= 0.04 && cost(e) < 0.08).length
    const inaccuracies = es.filter((e) => cost(e) >= 0.02 && cost(e) < 0.04).length
    const erMemg = decisions ? (equityLost / decisions) * 1000 : 0
    // Bileşen PR'lar (genel PR'ın altında minnacık ayrı gösterim): checker ve küp AYRI havuz.
    const checkerEs = es.filter((e) => !e.cube)
    const cubeEs = es.filter((e) => e.cube)
    const checkerXr = checkerEs.length ? (checkerEs.reduce((s, e) => s + cost(e), 0) / checkerEs.length) * 500 : 0
    // XG-birebir: en az 1 küp kararı varsa küp PR göster (XG eşik uygulamaz); 0 kararda null -> '—'.
    const cubeXr = cubeEs.length >= 1 ? (cubeEs.reduce((s, e) => s + cost(e), 0) / cubeEs.length) * 500 : null
    return {
      name: names?.[i] || (i === 0 ? 'White' : 'Black'),
      blunders,
      errors,
      inaccuracies,
      equityLost,
      erMemg,
      xr: erMemg / 2,
      checkerXr,
      cubeXr,
      missedDoubles: 0,
      decisions,
    }
  })
  return { players, durationMs }
}
// ER (mEMG) -> yaklaşık performans yüzdesi (düşük hata = yüksek %).
const perfPct = (erMemg: number) => Math.max(0, Math.min(100, 100 - erMemg * 1.2))

export default function MatReview({
  log: rawLog,
  names,
  matchLength,
  summary,
  luck,
  snowie,
  gameScores,
  onClose,
}: {
  log: LogEntry[]
  names: string[] | null
  matchLength: number | null
  summary?: MatSummary | null
  luck?: import('../api').MatReview['luck'] // gnubg şansı (p0=beyaz, p1=siyah); yoksa '—'
  // OTORİTER PR = gnubg Snowie (XG-birebir; p0=beyaz, p1=siyah). Verilirse üst bar + özet bunu gösterir
  // (log'dan türetilen şişik PR yerine). Yoksa (eski kayıt/analiz başarısız) computeSummary'ye düşer.
  snowie?: import('../api').MatReview['snowie']
  currentName?: string
  // Oyun başı maç skorları (.mat başlığından; index=oyun). Görüntüleyici o oyunun skorunu gösterir.
  gameScores?: { white: number; black: number }[]
  onClose: () => void
}) {
  const { t } = useT()
  useEscape(onClose)
  // OYUN AYRACI: log `game` taşımıyorsa seq'ten türet (zaten varsa dokunmaz) -> "— OYUN N —" ayracı.
  const log = useMemo(() => withGameIndex(rawLog), [rawLog])
  const [showSum, setShowSum] = useState(!!summary)
  const [summaryOpen, setSummaryOpen] = useState(false)
  const nameW = names?.[0] || t('mrv.white') // white = gnubg player0
  const nameB = names?.[1] || t('mrv.black')

  const [filter, setFilter] = useState<'all' | 'errors' | 'blunders'>('errors')
  const [who, setWho] = useState<'both' | 'white' | 'black'>('both')
  // Hata türü: 'all' = pul+küp, 'checker' = yalnız pul (tas) hamleleri, 'cube' = yalnız küp kararları.
  const [kind, setKind] = useState<'all' | 'checker' | 'cube'>('all')
  // Kullanıcının board yönü + taş rengi tercihleri (gerçek Board ile birebir aynı görünüm)
  const [boardDir] = useBoardDir()
  const [swapStones] = useSwapStones()

  // İlk HATA seçili gelsin (varsayılan filtre = Hatalar); hata yoksa ilk analiz edilebilir hamle.
  const firstIdx = useMemo(() => {
    const err = log.findIndex((e) => entryLoss(e) >= 0.02)
    return err >= 0 ? err : log.findIndex((e) => e.pos && !e.cube)
  }, [log])
  const [sel, setSel] = useState(firstIdx >= 0 ? firstIdx : 0)
  const [candIdx, setCandIdx] = useState(0)
  // Mobilde aday listesi varsayılan İLK 3 ile kısık; "Hepsini göster" açar (masaüstü hep tam).
  const [candsExpanded, setCandsExpanded] = useState(false)
  const PREMOVE = -2 // "Hamle Öncesi": tahta karar anındaki ham pozisyonu OKSUZ gösterir

  // Listelenecek satırlar: küp/no-move dahil TÜMÜ (HedgeHog gibi), filtre uygulanır.
  const rows = useMemo(() => {
    return log
      .map((e, i) => ({ e, i }))
      .filter(({ e }) => {
        if (who !== 'both' && e.player && e.player !== who) return false
        // Hata türü: pul (tas hamleleri) vs küp kararları ayrımı.
        if (kind === 'cube' && !e.cube) return false
        if (kind === 'checker' && e.cube) return false
        // Hata/Blunder filtreleri artık KÜP kararlarını da kapsar (kaçırılan double, yanlış
        // take/pass) -> kullanıcı "Hatalar"a süzünce küp hataları da görünür (eskiden !e.cube'du).
        if (filter === 'errors') return entryLoss(e) >= 0.02
        if (filter === 'blunders') return entryLoss(e) >= 0.08
        return true
      })
  }, [log, who, filter, kind])

  const cur = log[sel]
  const viewSteps: Step[] = (() => {
    if (!cur) return []
    if (candIdx === PREMOVE) return [] // Hamle Öncesi: ok yok
    if (candIdx >= 0 && cur.cands && cur.cands[candIdx]) return cur.cands[candIdx].steps
    return cur.playedSteps ?? cur.steps ?? []
  })()
  const playedIdx = cur?.cands?.findIndex((c) => c.notation === cur.notation) ?? -1
  // Küp kararı satırının (listede) küp değeri = o oyundaki önceki 'take'ler ×2, sonra ×2 (karar/teklif
  // edilen değer). İlk küp kararı -> 2. Zar yerine turuncu küp olarak gösterilir.
  const cubeVal = (idx: number): number => {
    const g = log[idx]?.game
    let v = 1
    for (let j = 0; j < idx; j++) {
      if (log[j].game === g && log[j].cube?.chosen === 'take') v *= 2
    }
    return v * 2
  }

  function select(i: number) {
    setSel(i)
    const e = log[i]
    const pi = e?.cands?.findIndex((c) => c.notation === e.notation) ?? -1
    setCandIdx(pi >= 0 ? pi : 0)
  }

  // Mobil sabit alt-nav: aktif filtredeki (rows) hamleler arasında ok ile tek-tek gezin
  // (hamle analizi/MatchReport ile aynı desen). Liste mobilde gizli -> gezinme bu oklarla.
  const rowPos = rows.findIndex((r) => r.i === sel)
  const goRel = (d: number) => {
    const np = (rowPos < 0 ? 0 : rowPos) + d
    if (np >= 0 && np < rows.length) select(rows[np].i)
  }
  // Filtre/oyuncu değişince seçili hamle yeni listenin DIŞINDA kalabilir -> alt-nav okları
  // kilitlenir (rowPos=-1 => ikisi de disabled) ve kullanıcı "seçtiğim değişmiyor" sanır. Seçimi
  // yeni listenin İLK öğesine taşı ki oklar HEP çalışsın ve nav seçili filtreyi yansıtsın.
  useEffect(() => {
    if (rows.length > 0 && !rows.some((r) => r.i === sel)) select(rows[0].i)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [rows])

  // Sağ panel olasılıkları: seçili adayın (yoksa oynanan) 6'lı [wn,wg,wb,ln,lg,lb].
  const probs = (candIdx >= 0 && cur?.cands?.[candIdx]?.probs) || cur?.probs || null
  const win = probs ? probs[0] + probs[1] + probs[2] : null

  // Küp kararı (double/take/drop) ve "(no move)" girdileri backend'de tahta konumu OLMADAN
  // üretilir -> tahta kaybolurdu. O anki tahtayı yine de göster: küp/no-move tahtayı DEĞİŞTİRMEZ,
  // yani aynı oyundaki BİR SONRAKİ hamlenin "önce" pozisyonu = bu kararın anındaki tahtadır.
  // Sonraki hamle yoksa (oyun-sonu drop) ÖNCEKİ hamlenin adımlarını uygulayıp SONRA konumunu türet.
  const boardPos = (() => {
    if (cur?.pos) return cur.pos
    if (!cur) return null
    for (let j = sel + 1; j < log.length; j++) {
      const n = log[j]
      if (n.game !== cur.game) break
      if (n.pos) return n.pos
    }
    for (let k = sel - 1; k >= 0; k--) {
      const p = log[k]
      if (p.game !== cur.game) break
      if (p.pos && p.playedSteps && p.player) {
        const st: GameState = {
          points: [...p.pos.points], bar: { ...p.pos.bar }, off: { ...p.pos.off },
          turn: p.player as GameState['turn'], dice: [], diceUsed: [],
        }
        for (const s of p.playedSteps) applyStep(st, s, p.player as Player)
        return { points: st.points, bar: st.bar, off: st.off } as GameState
      }
    }
    return null
  })()

  // Gerçek Board için: GameState + seçili hamlenin kaynak/hedef vurgusu + zar satırı.
  const boardState: GameState | null = boardPos
    ? { points: boardPos.points, bar: boardPos.bar, off: boardPos.off,
        turn: (cur?.player ?? boardPos.turn ?? 'white') as GameState['turn'], dice: cur?.dice ?? [], diceUsed: [] }
    : null

  // Tahtadaki küp: backend pos'a küp iliştirirse onu kullan; yoksa bu oyunun küp geçmişini
  // tekrar oynat (kabul edilen her "take" -> ×2, sahip=alıcı). Böylece küp kararında + double
  // sonrası hamlelerde tahtada doğru küp görünür.
  const cubeForBoard: { value: number; owner: Player | null } = (() => {
    const pc = (boardPos as unknown as { cube?: { value?: number; owner?: Player | null } } | null)?.cube
    if (pc && pc.value) return { value: pc.value, owner: pc.owner ?? null }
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
  const whiteBottom = cur?.player === 'white' // beyaz altta (tahta DÖNMEZ; yalnız numaralar perspektifli)

  // Küp ÇEKME (double) girdisinde: küpü çeken oyuncudan rakibine (küpün önerildiği kişi)
  // doğru kibar bir ok. Tahta hep beyaz altta / siyah üstte (flip yok); alıcı = çekenin
  // rakibi -> beyaz çekince alıcı siyah (üst) = ok YUKARI, siyah çekince alıcı beyaz (alt) = AŞAĞI.
  const cubeArrowDir: 'up' | 'down' | null =
    cur?.cube?.chosen === 'double' && cur?.player ? (cur.player === 'white' ? 'up' : 'down') : null

  // Tam-ekran: transform'lu ata (register-overlay.page) position:fixed'i kırpıyor ->
  // XG-tarzı MAÇ ÖZETİ (üst bar): oyuncular SATIR, metrikler SÜTUN -> geniş, alçak (3 kısa satır).
  const xgSum = summary ?? computeSummary(log, names, 0)
  const xgP = xgSum.players
  const xgErr = (p: MatSummaryPlayer) => `${p.blunders + p.errors + p.inaccuracies} (${p.blunders})`
  const xgLuck = (x?: { mwc: number | null; jokers: number | null } | null) =>
    x && x.mwc != null
      ? `${x.mwc >= 0 ? '+' : ''}${x.mwc.toFixed(2)}${x.jokers != null ? ` (${x.jokers})` : ''}`
      : '—'
  // OTORİTER PR = gnubg Snowie (s). Verilirse genel/pul/küp PR onu gösterir (log'dan türetilen şişik
  // computeSummary yerine; XG-birebir). Yoksa (analiz başarısız/eski kayıt) p.xr'e düşer.
  const xgRow = (
    p: MatSummaryPlayer,
    x?: { mwc: number | null; jokers: number | null } | null,
    name?: string,
    s?: import('../api').MatSnowieSide | null,
  ) => {
    const prG = s ? s.pr : p.xr
    const prChk = s ? s.checker_pr : p.checkerXr
    const prCub = s ? s.cube_pr : p.cubeXr
    return (
      <>
        <span className="mrv-xgb-name">{name}</span>
        <span>{xgErr(p)}</span>
        <span>−{p.equityLost.toFixed(3)}</span>
        <span>{xgLuck(x)}</span>
        {/* PR hücresi: Pul · Küp · Genel YAN YANA (etiketler başlıkta bir kez; değerler hizalı,
            Genel vurgulu). Küp 0 karar -> '—'. */}
        <span className="mrv-xgb-pr">
          <span className="mrv-pr-c">{prChk != null ? prChk.toFixed(1) : '—'}</span>
          <span className="mrv-pr-c">{prCub != null ? prCub.toFixed(1) : '—'}</span>
          <b className="mrv-pr-g">{prG.toFixed(2)}</b>
        </span>
        <span className="mrv-xgb-cls">{t(divisionOfPR(prG).key)}</span>
      </>
    )
  }

  // body'ye portal ile taşı (bkz fixed-portal-transform-tuzagi). Hesap barını da kaplar.
  return createPortal(
    <div className="mrv-overlay">
      {summaryOpen && (
        <MatchSummary
          log={log}
          names={names}
          matchLength={matchLength}
          luck={luck ? { white: luck.p0, black: luck.p1 } : undefined}
          /* OTORİTER PR: Snowie varsa Maç Özeti de onu gösterir (log yeniden-hesabı yerine). */
          authPr={
            snowie
              ? {
                  white: snowie.p0 ? { pr: snowie.p0.pr, checker: snowie.p0.checker_pr, cube: snowie.p0.cube_pr } : null,
                  black: snowie.p1 ? { pr: snowie.p1.pr, checker: snowie.p1.checker_pr, cube: snowie.p1.cube_pr } : null,
                }
              : undefined
          }
          onClose={() => setSummaryOpen(false)}
        />
      )}

      <div className="mrv-grid">
        {/* ---- SOL: hamle listesi ---- */}
        <aside className="mrv-list">
          <div className="mrv-list-head">
            <span className="mrv-list-lbl">{t('mrv.moves')}</span>
            {/* Filtre butonları hamle analizi (MatchReport .rep-filter) ile AYNI tarz/ölçü.
                İKİ oyuncu adı YAN YANA; altında "Hepsini Gör" (her iki oyuncu) tam genişlik. */}
            <div className="rep-filter mrv-filter">
              <Button variant={who === 'white' ? 'secondary' : 'ghost'} aria-pressed={who === 'white'} onClick={() => setWho('white')} title={nameW}>
                {nameW}
              </Button>
              <Button variant={who === 'black' ? 'secondary' : 'ghost'} aria-pressed={who === 'black'} onClick={() => setWho('black')} title={nameB}>
                {nameB}
              </Button>
            </div>
            <div className="rep-filter mrv-filter">
              <Button variant={who === 'both' ? 'secondary' : 'ghost'} aria-pressed={who === 'both'} onClick={() => setWho('both')}>
                {t('mrv.both')}
              </Button>
            </div>
          </div>
          <div className="rep-filter mrv-filter mrv-filter-sev">
            <Button variant={filter === 'all' ? 'secondary' : 'ghost'} aria-pressed={filter === 'all'} onClick={() => setFilter('all')}>
              {t('mrv.all')}
            </Button>
            <Button variant={filter === 'errors' ? 'secondary' : 'ghost'} aria-pressed={filter === 'errors'} onClick={() => setFilter('errors')}>
              {t('mrv.errors')}
            </Button>
            <Button variant={filter === 'blunders' ? 'secondary' : 'ghost'} aria-pressed={filter === 'blunders'} onClick={() => setFilter('blunders')}>
              {t('mrv.blunders')}
            </Button>
            {/* Okları Kaldır: hamle analizindeki (MatchReport) gibi İKON toggle, filtrenin 4. düğmesi.
                Aktif (PREMOVE) iken tahta oksuz (ham pozisyon); tekrar basınca oynanan hamleye döner. */}
            <Button
              className="mrv-arrows-off"
              variant={candIdx === PREMOVE ? 'secondary' : 'ghost'}
              aria-pressed={candIdx === PREMOVE}
              onClick={() => setCandIdx(candIdx === PREMOVE ? (playedIdx >= 0 ? playedIdx : 0) : PREMOVE)}
              title={t('rep.beforeMove')}
              aria-label={t('rep.beforeMove')}
            >
              <Icon name="navigation-off" size={16} />
            </Button>
          </div>
          {/* Hata türü: pul (tas) hamleleri ile küp kararlarını ayır (MatchReport ile aynı). */}
          <div className="rep-filter mrv-filter mrv-filter-kind">
            <Button variant={kind === 'all' ? 'secondary' : 'ghost'} aria-pressed={kind === 'all'} onClick={() => setKind('all')}>
              {t('rep.kindAll')}
            </Button>
            <Button variant={kind === 'checker' ? 'secondary' : 'ghost'} aria-pressed={kind === 'checker'} onClick={() => setKind('checker')}>
              {t('rep.kindChecker')}
            </Button>
            <Button variant={kind === 'cube' ? 'secondary' : 'ghost'} aria-pressed={kind === 'cube'} onClick={() => setKind('cube')}>
              {t('rep.kindCube')}
            </Button>
          </div>
          <div className="mrv-rows">
            {rows.map(({ e, i }, ri) => {
              const prevGame = ri > 0 ? rows[ri - 1].e.game : undefined
              const showGame = e.game != null && e.game !== prevGame
              const b = band(entryLoss(e)) // küp kararı da gerçek şiddetiyle renklenir (eskiden hep 'good'du)
              return (
                <div key={i}>
                  {showGame && <div className="mrv-game-sep">{t('mrv.game', { n: (e.game ?? 0) + 1 })}</div>}
                  <button
                    className={`mrv-row ${sel === i ? 'sel' : ''}`}
                    onClick={() => select(i)}
                    /* Küp kararı + "(no move)" (zar var, hamle yok) da tıklanabilir: tahta + zar/küp
                       gösterilir (pos yoksa komşu hamleden ölçülür). Yalnız tamamen boş satır pasif. */
                    disabled={!e.pos && !e.cube && !(e.dice && e.dice.length)}
                  >
                    <span className={`mrv-dot ${b}`} />
                    <span className="mrv-no">{i + 1}.</span>
                    {e.cube ? (
                      // Küp kararı: zar yok -> zar yerinde TURUNCU küp (karar/teklif değeri).
                      <span className="mrv-dice">
                        <span className="mrv-list-cube">{cubeVal(i)}</span>
                      </span>
                    ) : e.dice && e.dice.length >= 2 && e.player ? (
                      // Oyuncuya göre RENKLİ zar (beyaz oyuncu=açık, siyah oyuncu=koyu) ->
                      // benim hamlelerim ile rakibinki AYNI renk olmaz. Board'daki Die ile aynı.
                      <span className="mrv-dice">
                        <Die value={e.dice[0]} owner={e.player} used={false} />
                        <Die value={e.dice[1]} owner={e.player} used={false} />
                      </span>
                    ) : (
                      <span className="mrv-dice mrv-dice-empty" />
                    )}
                    <span className="mrv-move">{e.notation}</span>
                    {(() => {
                      const l = entryLoss(e)
                      if (l < 0.02) return null
                      const cls = l >= 0.08 ? 'blunder' : 'err'
                      // Küp hatasında türünü tooltip'te söyle (kaçırılan double / yanlış take-pass).
                      const cubeKey = e.cube
                        ? e.cube.chosen === 'no-double'
                          ? 'ms.missedDoubles'
                          : e.cube.chosen === 'double'
                            ? 'ms.wrongDoubles'
                            : e.cube.chosen === 'take'
                              ? 'ms.wrongTakes'
                              : 'ms.wrongPasses'
                        : null
                      return (
                        <span
                          /* 'cube' class EKLENMEZ: global .cube (position:absolute turuncu kare =
                             doubling cube) bu liste işaretini DEVRALIP tahta ortasına taşıyordu
                             ("?" küp kutusu bug'ı). Küp hata türü zaten title'da; ayrı class gereksiz. */
                          className={`mrv-mark ${cls}`}
                          title={cubeKey ? t(cubeKey) : undefined}
                        >
                          {/* '⁉' (U+2049) tarayıcıda EMOJİ olarak render olup bozuk/kayık
                              görünüyordu (yanındaki '?' ASCII net); aynı anlamı veren ASCII '!?'
                              -> '?' gibi net metin, emoji değil. */}
                          {l >= 0.08 ? '!?' : '?'}
                        </span>
                      )
                    })()}
                  </button>
                </div>
              )
            })}
            {rows.length === 0 && <div className="mrv-empty">{t('mrv.none')}</div>}
          </div>
        </aside>

        {/* ---- ORTA: GERÇEK site tahtası (tema + gerçek zarlar) ---- */}
        <main className="mrv-board">
          {/* Üst bar ORTA sütunda: XG özeti + Maç Özeti + kapat. Sol/sağ listeler en tepeden başlar. */}
          <div className="mrv-top">
            {xgP && xgP.length >= 2 ? (
              <div className="mrv-xgbar" title={t('mrv.title') + (matchLength ? ` · ${t('ma.pointMatch', { n: matchLength })}` : '')}>
                <span className="mrv-xgb-h" />
                <span className="mrv-xgb-h">{t('mrv.miniErr')}</span>
                <span className="mrv-xgb-h">{t('mrv.miniEq')}</span>
                <span className="mrv-xgb-h">{t('mrv.miniLuck')}</span>
                <span className="mrv-xgb-h mrv-xgb-hpr">
                  <span>{shortLbl(t('ms.checkerPlay'))}</span>
                  <span>{shortLbl(t('ms.cubePlay'))}</span>
                  <span>{t('mrv.xr')}</span>
                </span>
                <span className="mrv-xgb-h">{t('mrv.miniClass')}</span>
                {xgRow(xgP[0], luck?.p0, nameW, snowie?.p0)}
                {xgRow(xgP[1], luck?.p1, nameB, snowie?.p1)}
              </div>
            ) : (
              <span className="mrv-title">
                <Icon name="analyze" size={18} /> {t('mrv.title')}
                {matchLength ? ` · ${t('ma.pointMatch', { n: matchLength })}` : ''}
              </span>
            )}
            <div className="mrv-top-actions">
              <Button variant="outline" className="mrv-summary-btn" onClick={() => setSummaryOpen(true)}>
                <Icon name="chart" size={15} /> {t('ms.btn')}
              </Button>
              <Button variant="ghost" size="icon" onClick={onClose} aria-label={t('common.close')}>
                <Icon name="x" size={18} />
              </Button>
            </div>
          </div>
          <div className="mrv-player mrv-player-top">
            <span className={`mrv-pname ${cur?.player === 'black' ? 'turn' : ''}`}>
              {cur?.player === 'black' && <span className="mrv-turn">▶</span>}
              {nameB}
            </span>
            <span className="mrv-score">{matchLength ? `${gameScores?.[cur?.game ?? 0]?.black ?? 0}/${matchLength}` : ''}</span>
          </div>

          {boardState ? (
            <div className="mrv-board-stage">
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
                /* KÜP KARARI: zar yok -> merkez boştu. Oyun/izle gibi TEKLİF EDİLEN küpü (mevcut
                   değer ×2) karar veren oyuncunun tarafında göster -> küp kararında merkez boş kalmaz. */
                cubePendingValue={cur?.cube ? cubeForBoard.value * 2 : null}
                cubePendingSide={cur?.player === 'black' ? 'top' : 'bottom'}
                flip={false}
                numberFrom={cur?.player ?? 'white'}
                mirror={boardDir === 'left'}
                swapStones={swapStones}
                centerLeft={whiteBottom ? null : diceRow}
                centerRight={whiteBottom ? diceRow : null}
              />
              {/* Hamleyi kibar oklarla göster (kaynak -> hedef). Gerçek nokta konumları
                  ÖLÇÜLÜR (flip/mirror/tema fark etmez). */}
              <MoveArrows
                steps={viewSteps}
                mover={cur?.player ?? null}
                dep={`${sel}:${candIdx}:${boardDir}:${swapStones}:${cur?.player ?? ''}:${viewSteps.map((s) => `${s.from}>${s.to}`).join(',')}`}
              />
              {/* Küp çekildiyse: küpten alıcıya (rakibe) doğru kibar ok. */}
              {cubeArrowDir && <CubeArrow dir={cubeArrowDir} dep={`${sel}:${boardDir}:${cubeArrowDir}`} />}
            </div>
          ) : (
            <div className="mrv-noboard">{t('mrv.selectMove')}</div>
          )}

          <div className="mrv-player mrv-player-bot">
            <span className={`mrv-pname ${cur?.player === 'white' ? 'turn' : ''}`}>
              {cur?.player === 'white' && <span className="mrv-turn">▶</span>}
              {nameW}
            </span>
            <span className="mrv-score">{matchLength ? `${gameScores?.[cur?.game ?? 0]?.white ?? 0}/${matchLength}` : ''}</span>
          </div>
        </main>

        {/* ---- SAĞ: analiz (küp kararında küp analizi, aksi halde hamle analizi) ---- */}
        <aside className="mrv-analysis">
          {cur?.cube ? (
            <CubeAnalysis cube={cur.cube} />
          ) : (
          <>
          <div className="mrv-prob-head">
            <div className="mrv-prob-cell">
              <span className="mrv-prob-lbl">{t('mrv.win')}</span>
              <span className="mrv-prob-val">{win != null ? pct(win) : '—'}</span>
            </div>
            <div className="mrv-prob-cell">
              <span className="mrv-prob-lbl">{t('mrv.wg')}</span>
              <span className="mrv-prob-val">{probs ? pct(probs[1] + probs[2]) : '—'}</span>
            </div>
            <div className="mrv-prob-cell">
              <span className="mrv-prob-lbl">{t('mrv.wbg')}</span>
              <span className="mrv-prob-val">{probs ? pct(probs[2]) : '—'}</span>
            </div>
            <div className="mrv-prob-cell">
              <span className="mrv-prob-lbl">{t('mrv.lg')}</span>
              <span className="mrv-prob-val">{probs ? pct(probs[4] + probs[5]) : '—'}</span>
            </div>
            <div className="mrv-prob-cell">
              <span className="mrv-prob-lbl">{t('mrv.lbg')}</span>
              <span className="mrv-prob-val">{probs ? pct(probs[5]) : '—'}</span>
            </div>
          </div>

          <div className="mrv-cands-head">
            <span className="mrv-ch-no">#</span>
            <span className="mrv-ch-move">{t('mrv.move')}</span>
            <span className="mrv-ch-eq">{t('mrv.equity')}</span>
            <span className="mrv-ch-loss">{t('mrv.loss')}</span>
          </div>
          <div className={`mrv-cands ${candsExpanded ? '' : 'mrv-cands-collapsed'}`}>
            {/* "Okları Kaldır" artık filtre satırında ikon düğme (yukarı taşındı). */}
            {(cur?.cands ?? []).map((c, ci) => {
              const diff = c.equity - (cur!.cands![0]?.equity ?? c.equity)
              const isPlayed = ci === playedIdx
              return (
                <button
                  key={ci}
                  className={`mrv-cand ${candIdx === ci ? 'sel' : ''} ${isPlayed ? 'played' : ''}`}
                  onClick={() => setCandIdx(ci)}
                >
                  <span className="mrv-c-no">{ci + 1}</span>
                  <span className="mrv-c-move">
                    {/* Oynanan hamle rozeti notasyonun ÜSTÜNDE (çakışmasın); ikisi de "Oynanan Hamle". */}
                    {isPlayed && <span className="mrv-c-you">{t('mrv.playedMove')}</span>}
                    {c.notation}
                  </span>
                  {/* İki sütun: MUTLAK equity (her satır) + KAYIP (en iyiye göre; #1 = —) */}
                  <span className="mrv-c-eq">{`${c.equity >= 0 ? '+' : ''}${c.equity.toFixed(3)}`}</span>
                  <span className="mrv-c-loss">{ci === 0 ? '—' : `−${(-diff).toFixed(3)}`}</span>
                </button>
              )
            })}
            {/* OYNANAN HAMLE top-8'de değilse (blunder), listenin ALTINA ayrı satır olarak ekle ki
                sağ panelde de "ne oynandı + ne kadar kaybettirdi" görünsün. Tıklayınca board'da o
                hamlenin okları (candIdx=-1 -> playedSteps). */}
            {playedIdx < 0 && cur?.notation && !cur?.cube && (cur?.cands?.length ?? 0) > 0 && (
              <button
                className={`mrv-cand played mrv-cand-extra ${candIdx < 0 ? 'sel' : ''}`}
                onClick={() => setCandIdx(-1)}
              >
                <span className="mrv-c-no">–</span>
                <span className="mrv-c-move">
                  <span className="mrv-c-you">{t('mrv.playedMove')}</span>
                  {cur.notation}
                </span>
                <span className="mrv-c-eq">
                  {(() => { const eq = (cur.cands?.[0]?.equity ?? 0) - (cur.loss ?? 0); return `${eq >= 0 ? '+' : ''}${eq.toFixed(3)}` })()}
                </span>
                <span className="mrv-c-loss">−{(cur.loss ?? 0).toFixed(3)}</span>
              </button>
            )}
            {(!cur?.cands || cur.cands.length === 0) && cur?.pos && (
              <div className="mrv-empty">{t('mrv.noCands')}</div>
            )}
          </div>
          {/* MOBİL: aday listesi İLK 3 ile kısık gelir; bu düğme hepsini açar/kapatır. Yalnız
              mobilde + 3'ten fazla aday varsa görünür (CSS .mrv-cands-toggle). */}
          {(cur?.cands?.length ?? 0) > 3 && (
            <button
              className="mrv-cands-toggle"
              onClick={() => setCandsExpanded((v) => !v)}
              aria-expanded={candsExpanded}
            >
              {candsExpanded ? t('mrv.showLess') : t('mrv.showAll')}
            </button>
          )}
          </>
          )}
        </aside>
      </div>

      {/* Mobil SABİT alt-nav (hamle analizi/MatchReport ile aynı): ← [hamle · kayıp · k/N] → .
          Yalnız mobilde görünür (CSS .mrv-overlay .an-nav); masaüstünde liste ile gezinilir. */}
      {rows.length > 0 && (
        <div className="an-nav mrv-nav">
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
              <span className={`mrv-dot ${band(cur ? entryLoss(cur) : 0)}`} />
              <span className="an-nav-move">{cur?.notation || '—'}</span>
              <span className="an-eq neg">
                {cur && entryLoss(cur) >= 0.005 ? `−${entryLoss(cur).toFixed(3)}` : '—'}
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

      {/* ---- Açılış özet popup'ı ("Analiz Tamamlandı") ---- */}
      {summary && showSum && <SummaryPopup summary={summary} names={names} snowie={snowie} onClose={() => setShowSum(false)} />}
    </div>,
    document.body,
  )
}

// Hamle okları: seçili hamlenin her adımını (kaynak -> hedef) tahtanın üstüne çizer.
// "Hamle Analizi" (MiniBoard) ile AYNI ok stili: parlak altın çekirdek + koyu casing +
// zarif chevron uç + sıra numarası rozeti. Renkler MiniBoard ile birebir (tema-bağımsız;
// casing her boardda seçtirir). Nokta/bar/off GERÇEK ekran konumları ÖLÇÜLÜR (flip/mirror/
// tema/pul-rengi fark etmez); Board'a dokunmadan salt-okuma overlay. Boyutlar noktanın
// ölçülen genişliğinden (R = COL_W*0.43) MiniBoard oranlarıyla türetilir.
const ARROW = '#d8a878' // HedgeHog şeftali: ok gövdesi/uç dolgusu
const ARROW_EDGE = '#a9743f' // hafif koyu şeftali kenar (tanım için ince kontur)
const GHOST_FILL = 'rgba(216,168,120,0.26)' // hedef hanedeki hayalet pul dolgusu
const GHOST_RING = 'rgba(216,168,120,0.82)' // hayalet pul halkası
type ArrowSeg = { x1: number; y1: number; x2: number; y2: number; lane: number }

// HedgeHog tarzı EĞRİ + UCA DOĞRU İNCELEN dolu ok: kaynak (geniş taban) -> hedef (sivri uç).
// Nokta merkezleri ölçülür; buradan quadratic-bezier orta çizgi + perpendiküler genişlikle
// dolu bir "şerit" gövde + üçgen uç üretilir. lane: aynı kaynak-hedef çiftinde (çift zar)
// okları yelpaze gibi ayırmak için (üst üste binmesin).
function arrowPath(s: ArrowSeg, r: number): string {
  const { x1, y1, x2, y2, lane } = s
  const dx = x2 - x1
  const dy = y2 - y1
  const len = Math.hypot(dx, dy) || 1
  const ux = dx / len
  const uy = dy / len
  const px = -uy // perpendiküler birim
  const py = ux
  const bend = len * 0.12 + lane * r * 2.4 // orta çizgi yayı (+ yelpaze ofseti)
  const cx = (x1 + x2) / 2 + px * bend
  const cy = (y1 + y2) / 2 + py * bend
  const sx = x1 + ux * r * 0.1 // kaynağın hemen dışından başla
  const sy = y1 + uy * r * 0.1
  let ex = x2 - cx // uçtaki teğet (kontrol -> hedef)
  let ey = y2 - cy
  const el = Math.hypot(ex, ey) || 1
  ex /= el
  ey /= el
  const epx = -ey // uçta perpendiküler
  const epy = ex
  // İNCE + KİBAR ok (renk/opaklık aynı): gövde ve ok-başı yarı-genişlikleri kısıldı; uca doğru
  // daha zarif incelen bir siluet. (Eski: headW 0.95 / wB 0.48 / wN 0.16 -> kalın/iri dururdu.)
  const headLen = r * 1.3
  const headW = r * 0.55 // ok-başı yarı-genişliği (daha zarif, iri değil)
  const tipx = x2 - ex * r * 0.55 // uç, hayalet pulun kenarına değsin (ortasını kapatmasın)
  const tipy = y2 - ey * r * 0.55
  const nx = tipx - ex * headLen // boyun (üçgen ucun tabanı)
  const ny = tipy - ey * headLen
  const wB = r * 0.28 // taban yarı-genişliği (ince gövde)
  const wN = r * 0.075 // boyun yarı-genişliği (uca doğru inceden incelir)
  const aL = `${sx + px * wB},${sy + py * wB}`
  const aR = `${sx - px * wB},${sy - py * wB}`
  const cL = `${cx + px * wB * 0.55},${cy + py * wB * 0.55}`
  const cR = `${cx - px * wB * 0.55},${cy - py * wB * 0.55}`
  const nL = `${nx + epx * wN},${ny + epy * wN}`
  const nR = `${nx - epx * wN},${ny - epy * wN}`
  const hL = `${nx + epx * headW},${ny + epy * headW}`
  const hR = `${nx - epx * headW},${ny - epy * headW}`
  return `M${aL} Q${cL} ${nL} L${hL} L${tipx},${tipy} L${hR} L${nR} Q${cR} ${aR} Z`
}

export function MoveArrows({ steps, dep, mover }: { steps: Step[]; dep: string; mover?: Player | null }) {
  const hostRef = useRef<HTMLDivElement>(null)
  const [segs, setSegs] = useState<ArrowSeg[]>([])
  const [size, setSize] = useState<{ w: number; h: number }>({ w: 0, h: 0 })
  const [r, setRad] = useState(10) // taş yarıçapı ~ (MiniBoard R eşdeğeri)

  useLayoutEffect(() => {
    const host = hostRef.current
    const stage = host?.parentElement
    const board = stage?.querySelector('.board') as HTMLElement | null
    if (!host || !stage || !board) {
      setSegs([])
      return
    }
    const measure = () => {
      const sr = stage.getBoundingClientRect()
      // Taş yarıçapı (MiniBoard oranı: kolon genişliği * 0.43) — ok kalınlığı + hayalet pul.
      const p0 = board.querySelector('[data-point="0"]') as HTMLElement | null
      const colW = p0 ? p0.getBoundingClientRect().width : 24
      const rad = Math.max(5, colW * 0.43)
      // Hamleyi yapan oyuncunun rengi: bardaki KIRIK TASI ve yigin yonunu dogru secmek icin.
      // OTORITER kaynak = `mover` (cur.player) propu. SAF BAR-GIRISI hamlesinde (bar/16 gibi) hic
      // numerik `from` YOK -> asagidaki DOM taramasi bos doner, moverColor null kalir, barAnchor
      // bardaki ILK (ust=siyah) tasi secer -> beyazin girisi "siyah kirilmis gibi" gorunurdu.
      // Prop verilmezse (eski cagiranlar) nokta-kaynakli adimin ust tasindan rengi oku (yedek).
      let moverColor: 'white' | 'black' | null = mover ?? null
      if (!moverColor) {
        for (const s of steps) {
          if (typeof s.from === 'number') {
            const pe = board.querySelector(`[data-point="${s.from}"]`)
            const ck = pe?.querySelector('.checker.white, .checker.black') as HTMLElement | null
            if (ck) {
              moverColor = ck.classList.contains('white') ? 'white' : 'black'
              break
            }
          }
        }
      }
      const rectXY = (rc: DOMRect) => ({ x: rc.left + rc.width / 2 - sr.left, y: rc.top + rc.height / 2 - sr.top })
      // Bir hanenin (nokta) GERCEK ok konumu: pullar DIS kenardan ice dogru dizilir.
      //  - Dolu hane -> yigin TEPESINDEKI (son cocuk) pulun merkezi. Kaynakta bu, oynatilan
      //    tasin ta kendisi; hedefte ise tasin konacagi ust nokta ("doluysa en uste isaret et").
      //  - Bos hane (yalniz hedef) -> DIS kenar/taban ("bossa en alta"): ust hanede ust-kenar+r,
      //    alt hanede alt-kenar-r (ilk pulun oturacagi yer). Boylece ok havadan cikmaz.
      // stackIdx: aynı hamlede aynı haneden KAÇINCI taş çıkıyor/giriyor (0 tabanlı). Çift/üçlü
      // hamlede (6/4 6/3, 8/5(3)...) okların aynı taşı göstermemesi için kullanılır.
      const anchorPoint = (el: Element, isDest: boolean, stackIdx: number): { x: number; y: number } => {
        const checkers = el.querySelectorAll('.checker')
        const isTop = (el as HTMLElement).classList.contains('top')
        if (checkers.length) {
          if (!isDest) {
            // KAYNAK: taşlar tepeden alınır. k. hamle, tepeden k. taştan çıkar (hepsi AYNI üst
            // taştan değil) — böylece 6/4 6/3 gibi çift hamlede iki ok iki AYRI taştan başlar.
            const idx = Math.max(0, checkers.length - 1 - stackIdx)
            return rectXY((checkers[idx] as HTMLElement).getBoundingClientRect())
          }
          // HEDEF: oynatılan taş mevcut yığının ÜZERİNE oturur. Okun/hayaletin son taşın ortasını
          // kapatması yerine taşın GERÇEKTEN konacağı sırayı göstermesi için yığın-adımı kadar içe
          // kaydır. stackIdx ile ard arda gelen taşlar üst üste dizilir.
          const inner = checkers[checkers.length - 1] as HTMLElement // yığın tepesi
          const c = rectXY(inner.getBoundingClientRect())
          let step: number
          if (checkers.length >= 2) {
            // gerçek dizilim adımı + yönü (üst hanede +y, alt hanede -y; binen yığında daralır)
            const prev = rectXY((checkers[checkers.length - 2] as HTMLElement).getBoundingClientRect())
            step = c.y - prev.y
          } else {
            step = (isTop ? 1 : -1) * inner.getBoundingClientRect().height
          }
          const isOwn = !!moverColor && inner.classList.contains(moverColor)
          if (checkers.length === 1 && !isOwn) {
            // RAKİP blotu = VURUŞ: ilk gelen taş o taşın yerine geçer (blot bara gider) -> ilk
            // taşta kaydırma YOK; sonrakiler üstüne dizilir.
            c.y += step * stackIdx
          } else {
            // Kendi yığını: en üste otur; ard arda gelen taşlar bir adım daha yukarı.
            c.y += step * (stackIdx + 1)
          }
          return c
        }
        // BOŞ hane (yalnız hedef olabilir): dış kenar/taban; ard arda gelen taşlar içe dizilir.
        const rc = el.getBoundingClientRect()
        const x = rc.left + rc.width / 2 - sr.left
        const baseY = isTop ? rc.top - sr.top + rad : rc.bottom - sr.top - rad
        const y = baseY + (isTop ? 1 : -1) * rad * 2 * stackIdx
        return { x, y }
      }
      // Bardaki KIRIK TAS: bar-slotu ORTASI degil, hamleyi yapan rengin gercek bar tasinin merkezi.
      const barAnchor = (): { x: number; y: number } | null => {
        let ck: HTMLElement | null = moverColor
          ? (board.querySelector(`.bar-checkers .checker.${moverColor}`) as HTMLElement | null)
          : null
        if (!ck) ck = board.querySelector('.bar-checkers .checker') as HTMLElement | null
        if (ck) return rectXY(ck.getBoundingClientRect())
        const bar = board.querySelector('[data-slot="bar"]')
        return bar ? rectXY(bar.getBoundingClientRect()) : null
      }
      const offAnchor = (fromY: number | null): { x: number; y: number } | null => {
        const trays = Array.from(board.querySelectorAll('.bearoff'))
        let tray: Element | null = trays[0] ?? null
        if (trays.length > 1 && fromY != null) {
          // Bearing off -> kaynaga en yakin tepsi (ev tahtasi tarafi).
          let bd = Infinity
          for (const tr of trays) {
            const rc = tr.getBoundingClientRect()
            const cy = rc.top + rc.height / 2 - sr.top
            const d = Math.abs(cy - fromY)
            if (d < bd) {
              bd = d
              tray = tr
            }
          }
        }
        return tray ? rectXY(tray.getBoundingClientRect()) : null
      }
      const anchorFor = (
        p: number | 'bar' | 'off',
        fromY: number | null,
        isDest: boolean,
        stackIdx: number,
      ): { x: number; y: number } | null => {
        if (p === 'bar') return barAnchor()
        if (p === 'off') return offAnchor(fromY)
        const el = board.querySelector(`[data-point="${p}"]`)
        return el ? anchorPoint(el, isDest, stackIdx) : null
      }
      // "Hamle Analizi" gibi: adımları SIRAYLA numaralandır (birleştirme yok; çift hamlede
      // aynı yere iki numaralı ok — MiniBoard ile aynı davranış). Aynı haneden çıkan/aynı haneye
      // giren taşları saymak için sayaçlar: her ok AYRI kaynak taştan başlar, AYRI hedef sıraya
      // oturur (6/4 6/3, 8/5(3), 7/1*(2)... okları üst üste binmesin).
      const srcSeen = new Map<number, number>()
      const dstSeen = new Map<number, number>()
      const out: ArrowSeg[] = []
      steps.forEach((s) => {
        const sIdx = typeof s.from === 'number' ? srcSeen.get(s.from) ?? 0 : 0
        if (typeof s.from === 'number') srcSeen.set(s.from, sIdx + 1)
        const a = anchorFor(s.from, null, false, sIdx)
        if (!a) return
        const dIdx = typeof s.to === 'number' ? dstSeen.get(s.to) ?? 0 : 0
        if (typeof s.to === 'number') dstSeen.set(s.to, dIdx + 1)
        const b = anchorFor(s.to, a.y, true, dIdx)
        if (!b) return
        out.push({ x1: a.x, y1: a.y, x2: b.x, y2: b.y, lane: 0 })
      })
      // Aynı kaynak-hedef çiftini paylaşan oklar (çift zar: 8/4*(2) gibi) BİREBİR üst üste
      // biner -> tek ok görünür. Grup üyelerini yelpaze gibi ayır (lane ofseti eğriyi kaydırır).
      const groups = new Map<string, number[]>()
      out.forEach((s, idx) => {
        const k = `${Math.round(s.x1)},${Math.round(s.y1)}>${Math.round(s.x2)},${Math.round(s.y2)}`
        const arr = groups.get(k)
        if (arr) arr.push(idx)
        else groups.set(k, [idx])
      })
      for (const idxs of groups.values()) {
        if (idxs.length < 2) continue
        idxs.forEach((idx, j) => {
          out[idx].lane = j - (idxs.length - 1) / 2
        })
      }
      setRad(rad)
      setSize({ w: sr.width, h: sr.height })
      setSegs(out)
    }
    measure()
    const raf = requestAnimationFrame(measure) // yerleşim otursun (font/tema) diye bir kez daha
    // KÖK FIX (ok kayması): kapsayıcı modal (.report-card) açılışta transform:scale(0.96->1) 220ms
    // ile canlanır. transform LAYOUT kutusunu değiştirmez -> ResizeObserver TETİKLENMEZ; ilk ölçüm
    // animasyon sürerken (scale<1) ölçeklenmiş koordinatları gömer -> animasyon bitince oklar konuma
    // bağlı ~yarım pul kayar (üstte geri/altta ileri). Animasyon oturunca YENİDEN ölç (son kare scale=1).
    const t1 = window.setTimeout(measure, 260)
    const t2 = window.setTimeout(measure, 520) // güvenlik: font/doku geç otursa da hizalansın
    const ro = new ResizeObserver(measure)
    ro.observe(board)
    return () => {
      cancelAnimationFrame(raf)
      window.clearTimeout(t1)
      window.clearTimeout(t2)
      ro.disconnect()
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [dep])

  return (
    <div ref={hostRef} className="mrv-arrows-host" aria-hidden="true">
      {segs.length > 0 && size.w > 0 && (
        <svg className="mrv-arrows" width={size.w} height={size.h} viewBox={`0 0 ${size.w} ${size.h}`}>
          {/* 1) HAYALET PUL: taşın gideceği hedef haneyi yarı-saydam disk ile göster (HedgeHog). */}
          {segs.map((s, i) => (
            <circle
              key={'g' + i}
              cx={s.x2}
              cy={s.y2}
              r={r * 0.96}
              fill={GHOST_FILL}
              stroke={GHOST_RING}
              strokeWidth={Math.max(1, r * 0.12)}
            />
          ))}
          {/* 2) EĞRİ + UCA DOĞRU İNCELEN ŞEFTALİ OK: kaynak -> hayalet pul. */}
          {segs.map((s, i) => (
            <path
              key={i}
              d={arrowPath(s, r)}
              fill={ARROW}
              fillOpacity={0.9}
              stroke={ARROW_EDGE}
              strokeWidth={Math.max(0.5, r * 0.035)}
              strokeLinejoin="round"
            />
          ))}
        </svg>
      )}
    </div>
  )
}

// Küp oku: küp ÇEKİLDİĞİNDE (double) tahtadaki küpten alıcıya (rakibe) doğru kibar bir ok.
// Küpün GERÇEK ekran konumu (.cube) ölçülür; ok, küpün alıcıya bakan kenarından çıkıp o yöne
// (yukarı=siyah/üst oyuncu, aşağı=beyaz/alt oyuncu) uzanır. "64" sayısı görünür kalsın diye
// küpün ortasından değil kenarından başlar. Stil MoveArrows ile aynı (altın çekirdek + koyu casing).
function CubeArrow({ dir, dep }: { dir: 'up' | 'down'; dep: string }) {
  const hostRef = useRef<HTMLDivElement>(null)
  const [seg, setSeg] = useState<{ x: number; y1: number; y2: number } | null>(null)
  const [size, setSize] = useState<{ w: number; h: number }>({ w: 0, h: 0 })
  const [r, setRad] = useState(12)

  useLayoutEffect(() => {
    const host = hostRef.current
    const stage = host?.parentElement
    const board = stage?.querySelector('.board') as HTMLElement | null
    const cube = board?.querySelector('.cube') as HTMLElement | null
    if (!host || !stage || !board || !cube) {
      setSeg(null)
      return
    }
    const measure = () => {
      const sr = stage.getBoundingClientRect()
      const cr = cube.getBoundingClientRect()
      const cx = cr.left + cr.width / 2 - sr.left
      const topY = cr.top - sr.top
      const botY = cr.bottom - sr.top
      const h = cr.height
      const rad = Math.max(7, h * 0.44)
      const gap = h * 0.22
      const len = h * 1.7
      const y1 = dir === 'up' ? topY - gap : botY + gap // küpün alıcıya bakan kenarı
      const y2 = dir === 'up' ? y1 - len : y1 + len
      setRad(rad)
      setSize({ w: sr.width, h: sr.height })
      setSeg({ x: cx, y1, y2 })
    }
    measure()
    const raf = requestAnimationFrame(measure)
    const ro = new ResizeObserver(measure)
    ro.observe(board)
    return () => {
      cancelAnimationFrame(raf)
      ro.disconnect()
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [dep])

  const ah = r * 0.9 // daha ince/kibar ok-başı (MoveArrows ile uyumlu)
  return (
    <div ref={hostRef} className="mrv-arrows-host" aria-hidden="true">
      {seg && size.w > 0 && (
        <svg className="mrv-arrows" width={size.w} height={size.h} viewBox={`0 0 ${size.w} ${size.h}`}>
          <defs>
            <marker
              id="mrv-cah"
              viewBox="0 0 11 11"
              markerUnits="userSpaceOnUse"
              markerWidth={ah}
              markerHeight={ah}
              refX="8.4"
              refY="5.5"
              orient="auto"
            >
              <path d="M1.6,1.4 L9,5.5 L1.6,9.6 L3.9,5.5 Z" fill={ARROW} stroke={ARROW_EDGE} strokeWidth="0.9" strokeLinejoin="round" />
            </marker>
          </defs>
          {/* koyu casing (ince) */}
          <line x1={seg.x} y1={seg.y1} x2={seg.x} y2={seg.y2} stroke={ARROW_EDGE} strokeWidth={r * 0.30} strokeLinecap="round" opacity={0.7} />
          {/* parlak çekirdek + zarif uç (ince) */}
          <line x1={seg.x} y1={seg.y1} x2={seg.x} y2={seg.y2} stroke={ARROW} strokeWidth={r * 0.13} strokeLinecap="round" markerEnd="url(#mrv-cah)" />
        </svg>
      )}
    </div>
  )
}

// "Analiz Tamamlandı" popup: birincil oyuncu rating% + Blunder/Hata/Kesinsizlik + oyuncu
// karşılaştırma tablosu + Derinlik/Motor/Süre + "Hataları İncele" (kapat).
function SummaryPopup({ summary, names, snowie, onClose }: { summary: MatSummary; names: string[] | null; snowie?: import('../api').MatReview['snowie']; onClose: () => void }) {
  const { t } = useT()
  const p0 = summary.players[0]
  const p1 = summary.players[1]
  // OTORİTER PR = gnubg Snowie (varsa); yoksa log'dan türetilen xr'e düş.
  const prW = snowie?.p0?.pr ?? p0.xr
  const prB = snowie?.p1?.pr ?? p1.xr
  const pctVal = perfPct(p0.erMemg)
  const div = divisionOfPR(prW)
  const n = (v: number, d = 2) => (Number.isFinite(v) ? v.toFixed(d) : '—')
  return (
    <div className="mrv-sum-backdrop" onClick={onClose}>
      <div className="mrv-sum" onClick={(e) => e.stopPropagation()}>
        <button className="mrv-sum-x" onClick={onClose} aria-label={t('common.close')}>
          <Icon name="x" size={16} />
        </button>
        <h2 className="mrv-sum-title">{t('mrv.sumTitle')}</h2>
        <div className="mrv-sum-name">{p0.name}</div>
        <div className="mrv-sum-pct">{pctVal.toFixed(1)}%</div>
        <div className="mrv-sum-rating" style={{ color: div.color }}>
          {t(div.key)}
        </div>
        <div className="mrv-sum-boxes">
          <div className="mrv-sum-box">
            <b className="blunder">{p0.blunders}</b>
            <span>{t('ma.blunders')}</span>
          </div>
          <div className="mrv-sum-box">
            <b className="error">{p0.errors}</b>
            <span>{t('ma.errors')}</span>
          </div>
          <div className="mrv-sum-box">
            <b className="inacc">{p0.inaccuracies}</b>
            <span>{t('ma.inaccuracies')}</span>
          </div>
        </div>
        <table className="mrv-sum-table">
          <thead>
            <tr>
              <th />
              <th>{names?.[0] || p0.name}</th>
              <th>{names?.[1] || p1.name}</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td>{t('ma.missedDoubles')}</td>
              <td>{p0.missedDoubles}</td>
              <td>{p1.missedDoubles}</td>
            </tr>
            <tr>
              <td>{t('ma.equityLost')}</td>
              <td>{n(p0.equityLost, 3)}</td>
              <td>{n(p1.equityLost, 3)}</td>
            </tr>
            <tr>
              <td>{t('mrv.xr')}</td>
              <td>{n(prW, 2)}</td>
              <td>{n(prB, 2)}</td>
            </tr>
          </tbody>
        </table>
        <div className="mrv-sum-meta">
          <div>
            <span>{t('mrv.depth')}</span>
            <span>{t('mrv.ply', { n: 2 })}</span>
          </div>
          <div>
            <span>{t('mrv.engine')}</span>
            <span>TavlaTV</span>
          </div>
          <div>
            <span>{t('mrv.duration')}</span>
            <span>{(summary.durationMs / 1000).toFixed(1)}s</span>
          </div>
        </div>
        <Button className="mrv-sum-btn" onClick={onClose}>
          {t('mrv.reviewMistakes')}
        </Button>
      </div>
    </div>
  )
}
