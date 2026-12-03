import type { LogEntry } from '../MatchReport'
import type { VideoTurn } from '../../api'

// Düzenlenebilir turları (kaynak) analiz log entry'lerine (risk/pos annotasyonu) eşler.
// Eşleme: (oyun, oyuncu, tür[hamle|küp]) ile grupla; grup-içi SIRAYLA zip; log eksikse null.
// Oyun sınırı: `k==='end'` turundan sonra oyun indeksi artar. Küp turu (k==='cube') küp log'una.
// Sınır: bir grubun ORTASINDA log atlanırsa kayma olur (nadir; risk-renk için kabul edilir).

type GroupKey = string
const keyOf = (game: number, player: 'white' | 'black', isCube: boolean): GroupKey =>
  `${game}|${player}|${isCube ? 'c' : 'm'}`

export function alignTurnsToLog(turns: VideoTurn[], log: LogEntry[]): (LogEntry | null)[] {
  const groups = new Map<GroupKey, LogEntry[]>()
  for (const e of log) {
    if (!e) continue // defansif: log'da null/undefined entry (örn LocalVideoReview newgame) -> atla, patlama. Web log'unda null yok (davranış değişmez).
    const k = keyOf(e.game ?? 0, e.player === 'black' ? 'black' : 'white', !!e.cube)
    const g = groups.get(k)
    if (g) g.push(e)
    else groups.set(k, [e])
  }

  const cursor = new Map<GroupKey, number>()
  let game = 0
  const out: (LogEntry | null)[] = []
  for (const t of turns) {
    if (t.k === 'end') {
      out.push(null)
      game++
      continue
    }
    const k = keyOf(game, t.p === 'B' ? 'black' : 'white', t.k === 'cube')
    const g = groups.get(k)
    const i = cursor.get(k) ?? 0
    out.push(g && i < g.length ? g[i] : null)
    cursor.set(k, i + 1)
  }
  return out
}
