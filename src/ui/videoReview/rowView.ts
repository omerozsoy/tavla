import type { LogEntry } from '../MatchReport'
import type { VideoTurn } from '../../api'

// Hamle satırı saf görünüm yardımcıları (VideoReview sol paneli bunları kullanır).

export type Band = 'good' | 'ok' | 'bad' | 'blunder'

// MatReview band deseni: eşleşen log entry yoksa (null) 'good'. Maç-ayarlı PR kaybı varsa onu,
// yoksa ham loss'u kullanır.
export function riskBand(entry: LogEntry | null): Band {
  if (!entry) return 'good'
  // KÜP kararında kayıp cube.loss'ta (top-level loss = pul equity'si, küpte ~0); MatReport deseni.
  const loss = entry.cube ? (entry.cube.loss ?? 0) : (entry.prAdjustedEquityLoss ?? entry.loss ?? 0)
  if (loss < 0.02) return 'good'
  if (loss < 0.04) return 'ok'
  if (loss < 0.08) return 'bad'
  return 'blunder'
}

// Zar "31" -> "3-1"; notasyon olduğu gibi. Boş zar/notasyon -> "".
export function rowLabel(turn: VideoTurn): { dice: string; move: string } {
  const d = (turn.d ?? '').trim()
  const dice = d.length >= 2 ? `${d[0]}-${d[1]}` : d
  return { dice, move: (turn.m ?? '').trim() }
}
