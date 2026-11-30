import { describe, it, expect } from 'vitest'
import { boardPosForTurn } from './boardPos'
import type { LogEntry } from '../MatchReport'
import type { VideoTurn } from '../../api'
import type { GameState } from '../../engine/types'

const POS = (tag: string): GameState =>
  ({ points: new Array(24).fill(0), bar: { white: 0, black: 0 }, off: { white: 0, black: 0 }, turn: 'white', dice: [], diceUsed: [], _tag: tag } as unknown as GameState)

const E = (game: number, player: 'white' | 'black', pos?: GameState): LogEntry =>
  ({ notation: 'x', best: '', loss: 0, game, player, pos } as LogEntry)

describe('boardPosForTurn', () => {
  it('seçili turun eşleşen log pos\'unu döndürür', () => {
    const turns: VideoTurn[] = [{ p: 'W', m: '8/5' }, { p: 'B', m: '24/18' }]
    const p0 = POS('a')
    const p1 = POS('b')
    const log = [E(0, 'white', p0), E(0, 'black', p1)]
    expect(boardPosForTurn(turns, log, 0)).toBe(p0)
    expect(boardPosForTurn(turns, log, 1)).toBe(p1)
  })

  it('eşleşme/pos yoksa null', () => {
    const turns: VideoTurn[] = [{ p: 'W', m: '8/5' }]
    expect(boardPosForTurn(turns, [], 0)).toBeNull() // log yok
    expect(boardPosForTurn(turns, [E(0, 'white')], 0)).toBeNull() // pos yok
  })
})
