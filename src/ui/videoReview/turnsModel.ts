import type { VideoTurn } from '../../api'

// Düzenlenebilir tur listesi için saf (yeni dizi döndüren) işlemler. Editör bunları local
// turns kopyasına uygular; "Re-run validation"da POST eder.

export function editTurn(turns: VideoTurn[], i: number, patch: Partial<VideoTurn>): VideoTurn[] {
  return turns.map((t, idx) => (idx === i ? { ...t, ...patch } : t))
}

export function insertTurn(turns: VideoTurn[], i: number, turn: VideoTurn): VideoTurn[] {
  const out = turns.slice()
  out.splice(i, 0, turn)
  return out
}

export function deleteTurn(turns: VideoTurn[], i: number): VideoTurn[] {
  return turns.filter((_, idx) => idx !== i)
}

export function swapPlayers(turns: VideoTurn[]): VideoTurn[] {
  return turns.map((t) => ({ ...t, p: t.p === 'W' ? 'B' : 'W' }))
}

// Bir turu `from` indeksinden `to` indeksine taşı (sürükle-sırala). Taşınan tur daima `to`'ya oturur.
export function moveTurn(turns: VideoTurn[], from: number, to: number): VideoTurn[] {
  if (from === to || from < 0 || to < 0 || from >= turns.length || to >= turns.length) return turns
  const out = turns.slice()
  const [item] = out.splice(from, 1)
  out.splice(to, 0, item)
  return out
}

export type GameGroup = { game: number; turns: { turn: VideoTurn; index: number }[] }

// Turleri oyunlara böler (bir `k==='end'` turu o oyunu KAPATIR, sonraki tur yeni oyun).
export function groupByGame(turns: VideoTurn[]): GameGroup[] {
  const groups: GameGroup[] = []
  let cur: GameGroup = { game: 0, turns: [] }
  turns.forEach((turn, index) => {
    cur.turns.push({ turn, index })
    if (turn.k === 'end') {
      groups.push(cur)
      cur = { game: cur.game + 1, turns: [] }
    }
  })
  if (cur.turns.length) groups.push(cur)
  return groups
}
