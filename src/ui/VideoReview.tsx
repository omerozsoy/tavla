import { useEffect, useMemo, useRef, useState } from 'react'
import type { PointerEvent as RPointerEvent, MouseEvent as RMouseEvent } from 'react'
import type { LogEntry } from './MatchReport'
import { videoCorrect, videoMediaUrl, type VideoTurn } from '../api'
import Board from './Board'
import { MoveArrows } from './MatReview' // sitenin hamle-oku bileşeni (şeftali ok + hayalet pul + yığın/bar/mover)
import { PIP_POS } from './Dice'
import type { GameState, Player, Step } from '../engine/types'
import { applyStep, singleDieSteps } from '../engine/moves'
import { cloneState } from '../engine/board'
import { pipCount } from '../engine/evaluate'
import { alignTurnsToLog } from './videoReview/align'
import { groupByGame, editTurn, insertTurn, deleteTurn, swapPlayers, moveTurn } from './videoReview/turnsModel'
import { riskBand, rowLabel } from './videoReview/rowView'
import { boardPosForTurn } from './videoReview/boardPos'
import { seekTimeForTurn } from './videoReview/seek'
import { clampSel } from './videoReview/revalidate'
import './VideoReview.css'

const NO_FROMS = new Set<number | 'bar'>()
const NO_TARGETS = new Set<number | 'off'>()

// Board 0-tabanlı index (0..23) kullanır; notasyon oyuncu-perspektifi (notation.ts locName):
// beyaz = index+1, siyah = 24-index; 'bar'/'off' aynen. boardPos hamle ÖNCESİ pozisyon olduğundan
// sürüklenen from→to o turun hamlesini birebir kurar.
const toNote = (loc: number | 'bar' | 'off', player: 'white' | 'black'): string =>
  loc === 'bar' ? 'bar' : loc === 'off' ? 'off' : String(player === 'white' ? loc + 1 : 24 - loc)

// Hamle satırındaki zarı metin yerine PİP-YÜZLÜ ikon olarak çiz (TrackGammon tarzı). Zar dizisi
// "61" -> iki kare, biri 6 biri 1 pip. Çift (66) iki 6-yüzü. Sayısal olmayan/boş (küp satırı
// "Double"/"Takes" veya eksik) -> hiç ikon. Pip konumları Dice.tsx'ten (PIP_POS) yeniden kullanılır.
function DiceFaces({ d }: { d: string }) {
  const vals = d.replace(/\D/g, '').split('').map(Number).filter((n) => n >= 1 && n <= 6)
  if (vals.length === 0) return null
  return (
    <span className="vr-dice" aria-label={`zar ${vals.join('-')}`}>
      {vals.map((v, i) => (
        <span key={i} className="vr-die">
          {(PIP_POS[v] ?? []).map(([x, y], j) => (
            <span key={j} className="vr-pip" style={{ left: `${x}%`, top: `${y}%` }} />
          ))}
        </span>
      ))}
    </span>
  )
}

// Notasyondan (or. "13/7 8/7", "bar/20 6/1*(2)", "13/7*/2") hamle ADIMLARINI (Step[]) turet.
// Oyuncu-perspektifli: beyaz n-1, siyah 24-n (toNote'un tersi). * (vurus) yoksayilir (applyStep
// kendisi blot vurusunu isler). PositionAnalyzer.stepsFromNotation ile ayni mantik.
function stepsFromNotation(player: Player, label: string): Step[] {
  const toLoc = (tok: string): number | 'bar' | 'off' | null => {
    if (tok === 'bar') return 'bar'
    if (tok === 'off') return 'off'
    const n = parseInt(tok, 10)
    if (!Number.isFinite(n) || n < 1 || n > 24) return null
    return player === 'white' ? n - 1 : 24 - n
  }
  const out: Step[] = []
  for (const part of label.trim().split(/\s+/)) {
    if (!part || part === 'pas' || part === 'pass' || part === '—') continue
    const cm = part.match(/\((\d+)\)\s*$/)
    const count = cm ? parseInt(cm[1], 10) : 1
    const locs = part.replace(/\((\d+)\)\s*$/, '').replace(/\*/g, '').split('/')
    for (let c = 0; c < count; c++) {
      for (let i = 0; i < locs.length - 1; i++) {
        const from = toLoc(locs[i])
        const to = toLoc(locs[i + 1])
        if (from === null || to === null || from === 'off' || to === 'bar') continue
        out.push({ from: from as number | 'bar', to: to as number | 'off', die: 0 })
      }
    }
  }
  return out
}

// boardPos (hamle ONCESI) klonlayip turns[sel].m'i uygular -> DUZENLENEBILIR board pozisyonu.
// Her surukle-birak m'e bir alt-hamle ekler, bu da burada taslari gorsel tasir.
function applyNotation(base: GameState, m: string): GameState {
  const st = cloneState(base)
  for (const step of stepsFromNotation(base.turn, m)) applyStep(st, step, base.turn)
  return st
}

// SALT-GÖRSEL renk çevirme: beyaz<->siyah taşları ters göster (video ile eşleşsin). Hamle
// indeksleri/oklar/kaydet DEĞİŞMEZ — yalnız Board'un çizdiği renk + pip etiketleri yer değiştirir.
// (Transkripsiyon rengi videonun tersine çıkabiliyor; kullanıcı tek tıkla hizalar.)
function negateState(s: GameState): GameState {
  const n = cloneState(s)
  n.points = n.points.map((p) => -p)
  const bw = n.bar.white; n.bar.white = n.bar.black; n.bar.black = bw
  const ow = n.off.white; n.off.white = n.off.black; n.off.black = ow
  n.turn = n.turn === 'white' ? 'black' : 'white'
  return n
}

// Zar string'i ("64", "44") -> değer dizisi. Çift ise 4 hamle (normal oyundaki gibi).
function parseDiceVals(d: string): number[] {
  const v = (d || '').replace(/\D/g, '').split('').map(Number).filter((n) => n >= 1 && n <= 6)
  if (v.length === 2 && v[0] === v[1]) return [v[0], v[0], v[0], v[0]]
  return v.slice(0, 2)
}

type Props = {
  jobId: number
  turns: VideoTurn[]
  log: LogEntry[]
  names: string[] | null
  matchLength: number | null
  onClose: () => void
  // LOKAL mod (LocalVideoReview, ?local=vr): backend yerine label_server (8750). Verildiklerinde
  // web akisini (videoMediaUrl/videoCorrect) ATLAR. Yoksa davranis birebir eski web akisidir.
  mediaUrlOverride?: string
  onSaveTurns?: (turns: VideoTurn[]) => Promise<void>
  // LOKAL mod: reader maçı 180° ters okuduysa (renk+nokta aynalı) tüm maçı veri düzeyinde aynala.
  // Verilince "Yönü çevir" düğmesi bunu çağırır (board+ok+kaydet birlikte düzelir); görsel-negate DEĞİL.
  onMirror?: () => void
  mirrored?: boolean
  // LOKAL mod: video dosya adı (başlıkta göster) + isim düzenleme geri-çağrısı (verilince isimler input olur).
  videoName?: string
  onNames?: (names: [string, string]) => void
}

// TrackGammon 1:1 3-panelli düzelt editörü. Sol = düzenlenebilir hamle listesi (turns kaynak,
// log risk-annotasyon). Orta = senkron video (Task 6). Sağ = tahta (Task 5).
export default function VideoReview({ jobId, turns: initial, log: initialLog, names, matchLength, onClose, mediaUrlOverride, onSaveTurns, onMirror, mirrored, videoName, onNames }: Props) {
  const [turns, setTurns] = useState<VideoTurn[]>(initial)
  const [log, setLog] = useState<LogEntry[]>(initialLog)
  const [sel, setSel] = useState(0)
  const [editing, setEditing] = useState<number | null>(null)
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const [flip, setFlip] = useState(false) // tahtayı 180° çevir (videoyla aynı yöne getir); sadece görsel
  const [swapColors, setSwapColors] = useState(false) // beyaz<->siyah görsel çevir (video ile eşle); indeks/kaydet değişmez
  // TAP-to-move (PositionAnalyzer deseni): kaynak nokta/bar'a dokun -> tapFrom seçilir (vurgu),
  // ikinci dokunuş hedefe appendSubMove(from,to). Sürükleme olunca justDraggedRef=true -> sonraki
  // sentetik click bastırılır (çifte işlem yok). Hamle değişince seçim sıfırlanır (aşağıdaki effect).
  const [tapFrom, setTapFrom] = useState<number | 'bar' | null>(null)
  // Zar-güdümlü hamle: zara tıkla (pickDie) -> pula tıkla -> o kadar hane oynat (normal oyun gibi).
  // pickDie null = otomatik sıradaki kullanılmamış zar. Hamle değişince/oynanınca null'a döner.
  const [pickDie, setPickDie] = useState<number | null>(null)
  const [saved, setSaved] = useState(false) // lokal kaydet sonrası kısa "✓ Kaydedildi" onayı
  const [dragRow, setDragRow] = useState<number | null>(null) // sürükle-sırala: taşınan satır indeksi

  // Re-run validation: düzenlenen turları gönder -> .mat yeniden + yeniden analiz -> log tazele.
  async function revalidate() {
    if (busy) return
    setBusy(true); setErr(null)
    try {
      if (onSaveTurns) {
        // LOKAL mod: gnubg yok -> yalniz turlari kaydet (.mat yaz). Log tazeleme yok.
        await onSaveTurns(turns)
        setSaved(true); setTimeout(() => setSaved(false), 1800)
      } else {
        const r = await videoCorrect(jobId, turns)
        setLog(r.analysis?.log ?? [])
      }
      setSel((s) => clampSel(s, turns.length))
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Yeniden analiz başarısız (gnubg geçici olabilir)')
    } finally {
      setBusy(false)
    }
  }
  const [mediaUrl, setMediaUrl] = useState<string | null>(null)
  const [mediaErr, setMediaErr] = useState(false)
  const videoRef = useRef<HTMLVideoElement>(null)

  // İmzalı video URL'i bir kez al (Bearer yok -> <video src>). Budanmış/yok -> hata mesajı.
  useEffect(() => {
    if (mediaUrlOverride) { setMediaUrl(mediaUrlOverride); return } // LOKAL mod: dogrudan 8750/video
    let alive = true
    videoMediaUrl(jobId).then((r) => alive && setMediaUrl(r.url)).catch(() => alive && setMediaErr(true))
    return () => { alive = false }
  }, [jobId, mediaUrlOverride])

  // Seçili hamle değişince videoyu o ana sapla (t null -> seek yok).
  useEffect(() => {
    const t = seekTimeForTurn(turns, sel)
    if (t != null && videoRef.current) videoRef.current.currentTime = t
  }, [sel, turns])

  // Başka hamleye geçince bekleyen tap-seçimini + zar seçimini bırak.
  useEffect(() => { setTapFrom(null); setPickDie(null); editedSelRef.current = null }, [sel])

  const aligned = useMemo(() => alignTurnsToLog(turns, log), [turns, log])
  const groups = useMemo(() => groupByGame(turns), [turns])
  const boardPos = useMemo(() => boardPosForTurn(turns, log, sel), [turns, log, sel])
  const nameW = names?.[0] || 'Beyaz'
  const nameB = names?.[1] || 'Siyah'

  const patch = (i: number, p: Partial<VideoTurn>) => setTurns((ts) => editTurn(ts, i, p))

  // boardPos hamle ÖNCESİ pozisyondur. editPos = boardPos + turns[sel].m uygulanmış =
  // kullanıcının o ana dek girdiği alt-hamleleri gösteren DÜZENLENEBİLİR board. Her sürükle m'e
  // bir "A/B" ekler -> editPos yeniden hesaplanır -> taş görsel olarak B'ye gider.
  const dragReady = boardPos != null && turns[sel]?.k !== 'cube' && turns[sel]?.k !== 'end'
  const editPos = useMemo(
    () => (boardPos ? applyNotation(boardPos, turns[sel]?.m ?? '') : null),
    [boardPos, turns, sel],
  )
  // Zar-güdümlü hamle için: turun zarları + kaç adım zaten girildi (usedCount) -> kalan zarlar.
  const diceVals = useMemo(() => parseDiceVals(turns[sel]?.d ?? ''), [turns, sel])
  const usedCount = editPos ? stepsFromNotation(editPos.turn, turns[sel]?.m ?? '').length : 0
  const activeIdx = pickDie != null
    ? diceVals.findIndex((v, i) => i >= usedCount && v === pickDie)
    : Math.min(usedCount, diceVals.length - 1)

  // Seçili hamlenin adımları (site MoveArrows ile board'da ok çizilir). Düzeltince (turns/sel/m/flip) yenilenir.
  const moveSteps = useMemo(
    () => (dragReady && editPos ? stepsFromNotation(editPos.turn, turns[sel]?.m ?? '') : []),
    [dragReady, editPos, turns, sel],
  )
  // Görsel renk-çevirme uygulanmış board (Board + pip + ok-mover bunu kullanır; indeks/kaydet editPos'tan).
  const displayPos = useMemo(() => (editPos && swapColors ? negateState(editPos) : editPos), [editPos, swapColors])
  const arrowMover: Player | null = editPos ? (swapColors ? (editPos.turn === 'white' ? 'black' : 'white') : editPos.turn) : null

  // Sürükle-bırak (PositionAnalyzer deseni): board sarmalayıcısında pointerdown capture. Basılan
  // taşın kaynağını (nokta/bar) ve rengini oku, ghost ile sürükle, bırakınca hedefi locFromPoint
  // ile çöz; from→to'yu oyuncu-perspektifli notasyona çevirip m'e "A/B" olarak ekle.
  const dragRef = useRef<{ from: number | 'bar'; ghost: HTMLDivElement | null; moved: boolean; x0: number; y0: number } | null>(null)
  const justDraggedRef = useRef(false)
  // Seçili hamlede İLK düzeltme adımı var olan hamleyi siler (kullanıcı sıfırdan girer); sonrakiler ekler.
  const editedSelRef = useRef<number | null>(null)

  const locFromPoint = (x: number, y: number): number | 'off' | null => {
    const el = document.elementFromPoint(x, y)
    if (!el) return null
    const pt = el.closest('[data-point]') as HTMLElement | null
    if (pt) return Number(pt.dataset.point)
    const slot = el.closest('[data-slot]') as HTMLElement | null
    if (slot?.dataset.slot === 'off') return 'off'
    return null
  }

  function appendSubMove(from: number | 'bar', to: number | 'off') {
    if (!editPos) return
    const me = editPos.turn
    const tok = `${toNote(from, me)}/${toNote(to, me)}`
    const fresh = editedSelRef.current !== sel // bu seçimde ilk adım -> eski hamleyi sil, sıfırdan kur
    editedSelRef.current = sel
    const cur = (turns[sel]?.m ?? '').trim()
    const base = fresh || cur === '' || cur === '—' ? '' : cur
    patch(sel, { m: base ? `${base} ${tok}` : tok })
  }

  function onBoardPointerDown(e: RPointerEvent<HTMLDivElement>) {
    if (!dragReady) return
    if (e.button !== 0 && e.pointerType === 'mouse') return
    const target = e.target as HTMLElement
    const checkerEl = target.closest('.checker') as HTMLElement | null
    if (!checkerEl) return // sürükleme yalnız pul üzerinden başlar
    const ptEl = target.closest('[data-point]') as HTMLElement | null
    const slotEl = target.closest('[data-slot]') as HTMLElement | null
    let from: number | 'bar' | null = null
    if (ptEl) from = Number(ptEl.dataset.point)
    else if (slotEl?.dataset.slot === 'bar') from = 'bar'
    if (from === null) return
    const color = checkerEl.classList.contains('white') ? 'white' : 'black'
    const rect = checkerEl.getBoundingClientRect()
    dragRef.current = { from, ghost: null, moved: false, x0: e.clientX, y0: e.clientY }

    const onMove = (ev: PointerEvent) => {
      const d = dragRef.current
      if (!d) return
      if (!d.moved && Math.hypot(ev.clientX - d.x0, ev.clientY - d.y0) < 6) return
      if (!d.moved) {
        d.moved = true
        const g = document.createElement('div')
        g.className = `checker ${color} pa-drag-ghost`
        g.style.width = `${rect.width}px`
        g.style.height = `${rect.height}px`
        document.body.appendChild(g)
        d.ghost = g
      }
      if (d.ghost) {
        d.ghost.style.left = `${ev.clientX}px`
        d.ghost.style.top = `${ev.clientY}px`
      }
    }
    const onUp = (ev: PointerEvent) => {
      window.removeEventListener('pointermove', onMove)
      window.removeEventListener('pointerup', onUp)
      window.removeEventListener('pointercancel', onUp)
      const d = dragRef.current
      dragRef.current = null
      if (d?.ghost) d.ghost.remove()
      if (d?.moved) {
        justDraggedRef.current = true // sürükleme sonrası sentetik click'i (tap) bastır
        setTapFrom(null)
        let to = locFromPoint(ev.clientX, ev.clientY)
        // TAHTA DIŞINA bırak = KALDIR -> "from/off" (pul board'dan kalkar; PositionAnalyzer "sil" karşılığı).
        if (to === null) {
          const r = (document.querySelector('.vr-board .board') as HTMLElement | null)?.getBoundingClientRect()
          if (r && (ev.clientX < r.left || ev.clientX > r.right || ev.clientY < r.top || ev.clientY > r.bottom)) to = 'off'
        }
        if (to !== null && !(typeof to === 'number' && to === d.from)) appendSubMove(d.from, to)
      }
    }
    window.addEventListener('pointermove', onMove)
    window.addEventListener('pointerup', onUp)
    window.addEventListener('pointercancel', onUp)
  }

  // TAP-to-move (PositionAnalyzer.onBoardClickCapture deseni). Sürükleme olduysa justDraggedRef
  // ile sentetik click'i yut. İlk tap = kaynak nokta/bar seç (vurgu); ikinci tap = hedef (nokta ya
  // da tahta dışı/off = kaldır) -> appendSubMove. Seçili kaynağa tekrar dokunmak = seçimi bırak.
  function onBoardClickCapture(e: RMouseEvent<HTMLDivElement>) {
    if (justDraggedRef.current) {
      e.stopPropagation()
      justDraggedRef.current = false
      return
    }
    if (!dragReady) return
    const el = e.target as HTMLElement
    const ptEl = el.closest('[data-point]') as HTMLElement | null
    const slotEl = el.closest('[data-slot]') as HTMLElement | null
    let loc: number | 'bar' | 'off' | null = null
    if (ptEl) loc = Number(ptEl.dataset.point)
    else if (slotEl?.dataset.slot === 'bar') loc = 'bar'
    else if (slotEl?.dataset.slot === 'off') loc = 'off'

    // ZAR-GÜDÜMLÜ (normal oyun gibi): turun zarı varsa kaynak pula tek tık = o zar kadar hane oynat.
    // pickDie seçiliyse yalnız onu, değilse kalan zarları sırayla dener; ilk legal adımı uygular.
    if (diceVals.length > 0 && editPos) {
      if (loc === null || loc === 'off') return
      const me = editPos.turn
      if (loc === 'bar') { if (editPos.bar[me] <= 0) return }
      else if (!el.closest('.checker')) return
      const tryVals = pickDie != null ? [pickDie] : diceVals.slice(usedCount)
      let st: ReturnType<typeof singleDieSteps>[number] | null = null
      for (const dv of tryVals) {
        const found = singleDieSteps(editPos, me, dv).find((s) => s.from === loc)
        if (found) { st = found; break }
      }
      if (!st) return // bu zar(lar)la bu puldan legal hamle yok
      appendSubMove(st.from, st.to)
      setPickDie(null)
      return
    }

    if (tapFrom === null) {
      // Kaynak seç: yalnız üstünde kendi pulu olan noktadan (off kaynak olamaz; boş hane yok sayılır).
      if (loc === null || loc === 'off') return
      const hasChecker = !!el.closest('.checker')
      if (loc === 'bar') {
        const me = editPos?.turn
        if (!me || editPos.bar[me] <= 0) return
      } else if (!hasChecker) return
      setTapFrom(loc)
      return
    }
    // İkinci tap: aynı yere -> seçimi bırak. Tahta dışına tap -> off (kaldır).
    let to: number | 'off' | null = loc === 'bar' ? null : loc
    if (to === null && loc !== 'bar') {
      const r = (document.querySelector('.vr-board .board') as HTMLElement | null)?.getBoundingClientRect()
      if (r && (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom)) to = 'off'
    }
    if (to === null) { setTapFrom(null); return }
    if (typeof to === 'number' && to === tapFrom) { setTapFrom(null); return }
    appendSubMove(tapFrom, to)
    setTapFrom(null)
  }

  const addAfter = (i: number) => { setTurns((ts) => insertTurn(ts, i + 1, { p: 'W', d: '', m: '' })); setEditing(i + 1) }
  const remove = (i: number) => { setTurns((ts) => deleteTurn(ts, i)); if (sel >= turns.length - 1) setSel(Math.max(0, turns.length - 2)) }

  return (
    <div className="vr">
      <div className="vr-head">
        <h1>Video Düzelt {matchLength ? `· ${matchLength} puan` : ''}
          {videoName && <span className="vr-video-name" title={videoName}>{videoName}</span>}
        </h1>
        <span className="vr-head-actions">
          {err && <span className="vr-err">{err}</span>}
          <button type="button" className="vr-revalidate" disabled={busy} onClick={revalidate}>
            {onSaveTurns
              ? (busy ? 'Kaydediliyor…' : saved ? '✓ Kaydedildi' : '💾 Kaydet')
              : (busy ? 'Analiz ediliyor…' : '↻ Re-run validation')}
          </button>
          <button type="button" className="vr-close" onClick={onClose}>Kapat</button>
        </span>
      </div>

      <div className="vr-panels">
        {/* SOL: düzenlenebilir hamle listesi */}
        <div className="vr-list">
          <div className="vr-names">
            {onNames ? (
              <span className="vr-name"><i className="vr-dot vr-dot--w" />
                <input className="vr-name-in" value={nameW} onChange={(e) => onNames([e.target.value, nameB])} />
              </span>
            ) : (
              <span className="vr-name"><i className="vr-dot vr-dot--w" />{nameW}</span>
            )}
            <button type="button" className="vr-swap" onClick={() => setTurns(swapPlayers)} title="iki oyuncunun hamlelerini (renklerini) takas et">⇄ Taraf değiştir</button>
            {onNames ? (
              <span className="vr-name">
                <input className="vr-name-in" value={nameB} onChange={(e) => onNames([nameW, e.target.value])} />
                <i className="vr-dot vr-dot--b" />
              </span>
            ) : (
              <span className="vr-name">{nameB}<i className="vr-dot vr-dot--b" /></span>
            )}
          </div>

          {groups.map((g) => (
            <div key={g.game} className="vr-game">
              <div className="vr-game-sep">Oyun {g.game + 1}</div>
              {g.turns.map(({ turn, index }) => {
                const band = riskBand(aligned[index])
                const { move } = rowLabel(turn)
                const isCube = turn.k === 'cube'
                return (
                  <div
                    key={index}
                    className={`vr-row vr-row--${band}${sel === index ? ' vr-row--sel' : ''}${dragRow === index ? ' vr-row--drag' : ''}`}
                    onClick={() => setSel(index)}
                    draggable={editing !== index}
                    onDragStart={(e) => { setDragRow(index); e.dataTransfer.effectAllowed = 'move' }}
                    onDragOver={(e) => { e.preventDefault(); e.dataTransfer.dropEffect = 'move' }}
                    onDrop={(e) => {
                      e.preventDefault()
                      if (dragRow != null && dragRow !== index) { setTurns((ts) => moveTurn(ts, dragRow, index)); setSel(index) }
                      setDragRow(null)
                    }}
                    onDragEnd={() => setDragRow(null)}
                  >
                    <span className="vr-grip" title="sürükleyip sırala">⠿</span>
                    <button
                      type="button"
                      className={`vr-dot vr-dotbtn vr-dot--${turn.p === 'B' ? 'b' : 'w'}`}
                      title="rengi çevir (beyaz↔siyah) — reader yanlış okuduysa"
                      onClick={(e) => { e.stopPropagation(); patch(index, { p: turn.p === 'W' ? 'B' : 'W' }) }}
                    />
                    {editing === index ? (
                      <span className="vr-edit">
                        <input className="vr-in vr-in--d" value={turn.d ?? ''} placeholder="zar"
                          onChange={(e) => patch(index, { d: e.target.value })} />
                        <input className="vr-in vr-in--m" value={turn.m ?? ''} placeholder="notasyon"
                          onChange={(e) => patch(index, { m: e.target.value })} />
                        <button type="button" onClick={(e) => { e.stopPropagation(); setEditing(null) }}>✓</button>
                      </span>
                    ) : (
                      <span className="vr-move">
                        {!isCube && <DiceFaces d={turn.d ?? ''} />}
                        <span className="vr-m">{isCube ? (move || 'Küp') : (move || '—')}</span>
                      </span>
                    )}
                    <span className="vr-actions">
                      <button type="button" title="Düzenle" onClick={(e) => { e.stopPropagation(); setEditing(editing === index ? null : index) }}>✎</button>
                      <button type="button" title="Sonrasına ekle" onClick={(e) => { e.stopPropagation(); addAfter(index) }}>＋</button>
                      <button type="button" title="Sil" onClick={(e) => { e.stopPropagation(); remove(index) }}>🗑</button>
                    </span>
                  </div>
                )
              })}
            </div>
          ))}
        </div>

        {/* ORTA: senkron video */}
        <div className="vr-video">
          {mediaUrl ? (
            <div className="vr-video-wrap">
              <div className="vr-video-top">Hamle {sel + 1}/{turns.length}</div>
              <video ref={videoRef} src={mediaUrl} controls className="vr-video-el" />
              <div className="vr-video-ctrls">
                <button type="button" disabled={sel <= 0} onClick={() => setSel((s) => Math.max(0, s - 1))}>◄ Önceki</button>
                <button type="button" disabled={sel >= turns.length - 1} onClick={() => setSel((s) => Math.min(turns.length - 1, s + 1))}>Sonraki ►</button>
              </div>
            </div>
          ) : (
            <div className="vr-video-ph">{mediaErr ? 'Video yok / süresi doldu' : 'Video yükleniyor…'}</div>
          )}
        </div>

        {/* SAĞ: seçili hamlenin düzenlenebilir tahtası (sürükle-bırak ile hamle gir) */}
        <div className="vr-board">
          {editPos ? (
            <div
              className="vr-board-wrap"
              onPointerDown={dragReady ? onBoardPointerDown : undefined}
              onClickCapture={dragReady ? onBoardClickCapture : undefined}
              onDragStartCapture={(e) => e.preventDefault()}
            >
              <Board
                state={displayPos ?? editPos}
                selectableFroms={NO_FROMS}
                targets={NO_TARGETS}
                selectedFrom={tapFrom}
                onSelectFrom={() => {}}
                onSelectTarget={() => {}}
                onDragFrom={() => {}}
                pipTop={pipCount(displayPos ?? editPos, 'black')}
                pipBottom={pipCount(displayPos ?? editPos, 'white')}
                cube={{ value: 1, owner: null }}
                flip={flip}
              />
              {/* Seçili hamlenin okları — sitenin MoveArrows bileşeni (şeftali ok + hayalet pul + yığın/bar/mover).
                  dep: sel/hamle/flip değişince (düzeltme DAHİL) yeniden ölç. mover: okların doğru taştan çıkması. */}
              <MoveArrows steps={moveSteps} mover={arrowMover} dep={`${sel}:${turns[sel]?.m ?? ''}:${flip}:${swapColors}`} />

              {dragReady && diceVals.length > 0 && (
                <div className="vr-dice-pick" aria-label="zar seç">
                  {diceVals.map((v, i) => {
                    const used = i < usedCount
                    return (
                      <button
                        key={i}
                        type="button"
                        disabled={used}
                        className={`vr-dp-die${used ? ' vr-dp-die--used' : ''}${i === activeIdx ? ' vr-dp-die--active' : ''}`}
                        onClick={() => setPickDie(v)}
                        title={`${v} oyna`}
                      >
                        {(PIP_POS[v] ?? []).map(([x, y], j) => (
                          <span key={j} className="vr-pip" style={{ left: `${x}%`, top: `${y}%` }} />
                        ))}
                      </button>
                    )
                  })}
                </div>
              )}
              {dragReady && (
                <div className="vr-board-hint">
                  {diceVals.length > 0 ? 'Zara tıkla → pula tıkla (ya da sürükle)' : 'Taşa dokun ya da sürükle'} · {(turns[sel]?.m ?? '').trim() || '—'}
                </div>
              )}
              <div className="vr-board-actions">
                <button type="button" className="vr-endpos" onClick={() => setFlip((f) => !f)}>⟳ Tahtayı çevir</button>
                {onMirror ? (
                  <button type="button" className="vr-endpos" onClick={onMirror} title="maçı 180° aynala (reader ters okuduysa): renk+nokta+ok+kaydet birlikte düzelir">{mirrored ? '⇄ Yön: çevrildi' : '⇄ Yönü çevir'}</button>
                ) : (
                  <button type="button" className="vr-endpos" onClick={() => setSwapColors((s) => !s)} title="beyaz<->siyah görsel çevir (video ile eşle; indeks/kaydet değişmez)">{swapColors ? '⇄ Renk: ters' : '⇄ Renkleri çevir'}</button>
                )}
                {dragReady && (
                  <button type="button" className="vr-endpos" onClick={() => patch(sel, { m: '' })}>↺ Hamleyi temizle</button>
                )}
                <button type="button" className="vr-endpos" onClick={() => setSel(turns.length - 1)}>End Position</button>
              </div>
            </div>
          ) : (
            <div className="vr-board-ph">Bu hamle için pozisyon yok</div>
          )}
        </div>
      </div>
    </div>
  )
}
