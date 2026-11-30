import type { LogEntry } from '../MatchReport'
import type { VideoTurn } from '../../api'
import type { GameState } from '../../engine/types'
import { alignTurnsToLog } from './align'

// Seçili turun eşleşen analiz log entry'sinin tahta pozisyonu (yoksa null -> Board gizli).
export function boardPosForTurn(turns: VideoTurn[], log: LogEntry[], sel: number): GameState | null {
  return alignTurnsToLog(turns, log)[sel]?.pos ?? null
}
