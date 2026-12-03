// DEV-ONLY: LOKAL videoları (yüklemeden) güzel web editöründe (VideoReview) düzelt.
// Erişim: `npm run dev` (kök) + `python label_server.py` (C:\Users\Master\Desktop\yenimodel)
//   -> http://localhost:5173/?local=vr
// Veri label_server'dan (http://localhost:8750) gelir: /moves (hamle listesi), /match-info (isim+uzunluk),
// /video (Range'li oynatıcı kaynağı), /save_turns (düzeltilmiş .mat yaz). gnubg YOK -> risk-renk nötr.
import { useEffect, useState } from 'react'
import VideoReview from './VideoReview'
import type { VideoTurn } from '../api'
import type { LogEntry } from './MatchReport'
import type { Player, Step } from '../engine/types'
import { initialState, cloneState } from '../engine/board'
import { applyStep } from '../engine/moves'
import { BOARD_THEMES } from '../boardThemes'

const BASE = 'http://localhost:8750'

// label_server /moves renk konvansiyonu 'O'/'X' (board renderer cc: O=white, X=black).
// VideoReview p 'W'/'B' (p==='B'?black:white). Dolayısıyla O->W, X->B.
const colorToP = (c: string | undefined): string => (c === 'X' ? 'B' : 'W')

// label_server /moves hamle dict'i (all_moves çıktısı). color draft'ta YOK olabilir -> tur-pariteyle doldur.
type RawMove = { i: number | string; t?: number; mv?: string; zar?: number[]; color?: string; newgame?: boolean; cube?: number }

// Zar dizisi [6,1] -> "61" (VideoReview'un DiceFaces/parseDiceVals yediği string).
const zarToD = (zar?: number[]): string => (zar || []).filter((n) => n >= 1 && n <= 6).join('')

// label_server /moves `mv` = MUTLAK notasyon (board index+1, her renk için aynı; _apply int(f) kullanır).
// VideoReview + /save_turns ise oyuncu-GÖRELİ (.mat) bekler. O aynen; X her nokta -> 25-n (label_server
// relTok/rel2abs ile birebir, self-inverse). bar/off/*/(N) korunur. Bu olmadan SİYAH (X) hamleler
// hem editörde ters görünür hem save'de rel2abs yanlış çevirir.
function absToRel(color: string, mv: string): string {
  if (color !== 'X' || !mv.trim()) return mv
  return mv.trim().split(/\s+/).map((part) => {
    const cm = part.match(/(\(\d+\))\s*$/)
    const suffix = cm ? cm[1] : ''
    const body = cm ? part.slice(0, cm.index) : part
    const conv = body.split('/').map((tok) => {
      const star = tok.endsWith('*') ? '*' : ''
      const base = star ? tok.slice(0, -1) : tok
      if (base === 'bar' || base === 'off') return tok
      const n = parseInt(base, 10)
      return (Number.isFinite(n) ? String(25 - n) : base) + star
    }).join('/')
    return conv + suffix
  }).join(' ')
}

// VideoReview.stepsFromNotation ile AYNI mantık (oradaki helper export değil): oyuncu-perspektifli
// notasyon ("13/7 8/7") -> Step[]. beyaz n-1, siyah 24-n. * yoksayılır. log.pos replay'i için.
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

// /moves -> turns + log. log entry'leri turns'a PARALEL (alignTurnsToLog 1:1). pos = o hamle ÖNCESİ
// board: her oyun initialState()'ten başlar, her turun hamlesi SONRAKİ tur için board'u ilerletir.
// mirror: reader maçı 180° ters okuduysa (alt oyuncu yanlış renk + nokta etiketleri aynalı) tüm maçı
// çevir. Renk O<->X VE mutlak noktalar 25-n (absToRel('X',..) tam bu 180° nokta dönüşümüdür) birlikte
// döner -> board rengi, ok konumu, ok sahibi ve kaydedilen .mat hepsi tutarlı düzelir.
function build(raw: RawMove[], mirror: boolean): { turns: VideoTurn[]; log: LogEntry[] } {
  const turns: VideoTurn[] = []
  const log: LogEntry[] = []
  let board = initialState()
  let game = 0
  let parity = 0 // renk draft'ta yoksa tur-pariteyle (O,X,O,X...) — build_mat ile aynı
  for (const m of raw) {
    if (m.newgame) {
      // ⚠ log'a NULL KOYMA: alignTurnsToLog log dizisindeki her entry'de e.game/e.player okur -> null patlar.
      // Oyun sınırı turns[].k='end' ile işlenir (çıktıda null üretir); log YALNIZ gerçek hamle entry'leri içerir.
      turns.push({ p: 'W', m: '', d: '', t: m.t, k: 'end' })
      board = initialState()
      game++
      parity = 0
      continue
    }
    const color0 = m.color || (parity % 2 === 0 ? 'O' : 'X')
    parity++
    const color = mirror ? (color0 === 'X' ? 'O' : 'X') : color0
    const p = colorToP(color)
    const player: Player = p === 'B' ? 'black' : 'white'
    const srcMv = mirror ? absToRel('X', m.mv || '') : m.mv || '' // mirror: mutlak noktaları 180° aynala
    const mv = absToRel(color, srcMv) // MUTLAK -> oyuncu-göreli (VideoReview + /save_turns göreli bekler)
    const d = zarToD(m.zar)
    const isCube = m.cube != null && !mv.trim()
    turns.push({ p, d, m: mv, t: m.t, ...(isCube ? { k: 'cube' } : {}) })
    if (isCube) continue // küp turu: board ilerletmez + log (pos) gerekmez (grup kaymasını önle)

    const pos = cloneState(board)
    pos.turn = player
    log.push({ notation: mv, best: mv, loss: 0, pos, player, game, dice: d.split('').map(Number) })

    // board'u SONRAKİ tur için ilerlet (boş hamle board'u değiştirmez)
    if (mv.trim()) {
      for (const step of stepsFromNotation(player, mv)) applyStep(board, step, player)
    }
  }
  return { turns, log }
}

export default function LocalVideoReview() {
  const [raw, setRaw] = useState<RawMove[] | null>(null)
  const [info, setInfo] = useState<{ matchLength: number; video: string } | null>(null)
  const [names, setNames] = useState<[string, string]>(['Beyaz', 'Siyah']) // düzenlenebilir oyuncu isimleri
  // Varsayılan AÇIK: gözlemlenen maçlar reader tarafından 180° ters okunuyor (alt oyuncu yanlış renk).
  // Ters olmayan maçta "Yönü çevir" düğmesiyle kapat.
  const [mirror, setMirror] = useState(true) // reader 180° ters okuduysa tüm maçı aynala (düğme)
  const [err, setErr] = useState<string | null>(null)

  // Üretimde App.tsx board temasını <html>'e uygular; bu minimal ağaçta yok -> 'standart' temayı uygula.
  useEffect(() => {
    const r = document.documentElement
    const bt = BOARD_THEMES[0]
    r.setAttribute('data-board', bt.id)
    r.style.setProperty('--panel', bt.panel)
    r.style.setProperty('--tri-a', bt.a)
    r.style.setProperty('--tri-b', bt.b)
    r.style.setProperty('--navy', bt.checker)
    if (bt.frame) r.style.setProperty('--bar', bt.frame)
    if (bt.light) r.style.setProperty('--cream', bt.light)
  }, [])

  useEffect(() => {
    let alive = true
    ;(async () => {
      try {
        const [rawR, infoR] = await Promise.all([fetch(`${BASE}/moves`), fetch(`${BASE}/match-info`)])
        if (!rawR.ok || !infoR.ok) throw new Error('istek başarısız')
        const rawJson: RawMove[] = await rawR.json()
        const infoJson: { names?: string[]; matchLength?: number; video?: string } = await infoR.json()
        if (!alive) return
        setRaw(rawJson)
        setInfo({ matchLength: infoJson.matchLength ?? 5, video: infoJson.video ?? '' })
        setNames([infoJson.names?.[0] ?? 'Beyaz', infoJson.names?.[1] ?? 'Siyah'])
      } catch {
        if (alive) setErr('label_server (8750) çalışmıyor mu? `python label_server.py` ile başlatın.')
      }
    })()
    return () => { alive = false }
  }, [])

  async function saveTurns(turns: VideoTurn[]): Promise<void> {
    const r = await fetch(`${BASE}/save_turns`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ turns, names }), // düzenlenmiş isimler .mat'e yazılsın
    })
    if (!r.ok) throw new Error('/save_turns başarısız')
  }

  if (err) return <div style={{ padding: 40, font: '16px system-ui', color: '#b00' }}>{err}</div>
  if (!raw || !info) return <div style={{ padding: 40, font: '16px system-ui' }}>label_server (8750) yükleniyor…</div>

  const { turns, log } = build(raw, mirror)

  return (
    <div style={{ height: '100vh', background: '#eceef2', overflow: 'hidden' }}>
      {/* mirror değişince VideoReview remount (turns yalnız mount'ta initial'dan alınır) */}
      <VideoReview
        key={mirror ? 'mirror' : 'normal'}
        jobId={0}
        turns={turns}
        log={log}
        names={names}
        matchLength={info.matchLength}
        videoName={info.video}
        onNames={setNames}
        mediaUrlOverride={`${BASE}/video`}
        onSaveTurns={saveTurns}
        onMirror={() => setMirror((v) => !v)}
        mirrored={mirror}
        onClose={() => {}}
      />
    </div>
  )
}
