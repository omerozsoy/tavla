// DEV-ONLY harness: VideoReview'ı örnek turns/log ile mount eder (backend yok).
// Erişim: npm run dev -> http://localhost:5173/?dev=vr
// Board + 3-panel layout + yön'ü hızlı iterasyon için; video panel backend olmadan placeholder gösterir.
import { useEffect } from 'react'
import VideoReview from './VideoReview'
import type { VideoTurn } from '../api'
import type { LogEntry } from './MatchReport'
import { initialState } from '../engine/board'
import { BOARD_THEMES } from '../boardThemes'

const TURNS: VideoTurn[] = [
  { p: 'W', d: '61', m: '13/7 8/7', t: 0 },
  { p: 'B', d: '41', m: '24/23 13/9', t: 5 },
  { p: 'W', d: '42', m: '13/7', t: 10 },
  { p: 'B', d: '31', m: '8/5 6/5', t: 15 },
  { p: 'W', d: '52', m: '24/22 13/8', t: 20 },
  { p: 'B', d: '32', m: '6/3 23/21', t: 25 },
]

// alignTurnsToLog turns'ı log'a (oyun,oyuncu) ile zip'ler; her entry'ye GameState pos (acilis) veririz.
const LOG: LogEntry[] = TURNS.map((t) => {
  const player = t.p === 'B' ? 'black' : 'white'
  const pos = initialState()
  pos.turn = player // zar-güdümlü hamle editPos.turn'e bağlı -> oyuncuyu doğru ver (harness test doğruluğu)
  return { notation: t.m ?? '', best: t.m ?? '', loss: 0, pos, player, game: 0, dice: (t.d ?? '').split('').map(Number) }
})

export default function DevVideoReview() {
  // Üretimde App.tsx board temasını <html>'e uygular -> VideoReview miras alır. Harness'ta
  // (minimal ağaç) o yok -> board varsayılan KOYU çıkar. Burada 'standart' temayı uygula.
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
  return (
    <div style={{ height: '100vh', background: '#eceef2', overflow: 'hidden' }}>
      <VideoReview
        jobId={0}
        turns={TURNS}
        log={LOG}
        names={['Theis', 'Morten']}
        matchLength={5}
        onClose={() => {}}
      />
    </div>
  )
}
