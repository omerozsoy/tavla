import { describe, it, expect } from 'vitest'
import { alignTurnsToLog } from './align'
import type { LogEntry } from '../MatchReport'
import type { VideoTurn } from '../../api'

// Minimal pos (align içerik üretmez, yalnız eşler)
const L = (game: number, player: 'white' | 'black', extra: Partial<LogEntry> = {}): LogEntry =>
  ({ notation: 'x', best: '', loss: 0, game, player, ...extra }) as LogEntry

describe('alignTurnsToLog', () => {
  it('oyun+oyuncu+tür ile hamle ve küp turlarını log\'a eşler', () => {
    const turns: VideoTurn[] = [
      { p: 'W', m: '8/5 6/5' },
      { p: 'B', m: '24/18' },
      { p: 'W', k: 'cube', m: 'Double' },
    ]
    const log = [L(0, 'white'), L(0, 'black'), L(0, 'white', { cube: { win: 0, equity: 0, recommended: '', chosen: '', correct: true } as LogEntry['cube'] })]
    const out = alignTurnsToLog(turns, log)
    expect(out).toHaveLength(3)
    expect(out[0]).toBe(log[0])
    expect(out[1]).toBe(log[1])
    expect(out[2]).toBe(log[2]) // küp turu -> küp log entry
  })

  it('log eksik olan grup turu null kalır, diğer grupları kaydırmaz', () => {
    const turns: VideoTurn[] = [
      { p: 'W', m: '8/5' },
      { p: 'W', m: 'Cannot Move' }, // 2. beyaz hamle — log\'da yok
      { p: 'B', m: '24/18' },
    ]
    const log = [L(0, 'white'), L(0, 'black')] // yalnız 1 beyaz + 1 siyah move
    const out = alignTurnsToLog(turns, log)
    expect(out[0]).toBe(log[0])
    expect(out[1]).toBeNull() // 2. beyaz -> log yok
    expect(out[2]).toBe(log[1]) // siyah ETKİLENMEZ
  })

  it('iki oyun: sıra oyun başına sıfırlanır (end sınırı)', () => {
    const turns: VideoTurn[] = [
      { p: 'W', m: '8/5' },
      { p: 'W', k: 'end', m: '1p' },
      { p: 'W', m: '13/7' }, // 2. oyunun ilk beyaz hamlesi
    ]
    const log = [L(0, 'white'), L(1, 'white')]
    const out = alignTurnsToLog(turns, log)
    expect(out[0]).toBe(log[0]) // oyun 0
    expect(out[1]).toBeNull() // end -> null
    expect(out[2]).toBe(log[1]) // oyun 1
  })
})
