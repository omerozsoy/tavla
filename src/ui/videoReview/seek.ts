import type { VideoTurn } from '../../api'

// Seçili turun video saniye zaman damgası (yoksa/aralık dışı null -> seek devre-dışı).
export function seekTimeForTurn(turns: VideoTurn[], sel: number): number | null {
  return turns[sel]?.t ?? null
}
