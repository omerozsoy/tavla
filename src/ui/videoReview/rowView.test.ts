import { describe, it, expect } from 'vitest'
import { riskBand, rowLabel } from './rowView'
import type { LogEntry } from '../MatchReport'
import type { VideoTurn } from '../../api'

const E = (loss: number): LogEntry => ({ notation: 'x', best: '', loss } as LogEntry)

describe('rowView', () => {
  it('riskBand: loss eşiklerine göre bant (null -> good)', () => {
    expect(riskBand(null)).toBe('good')
    expect(riskBand(E(0.01))).toBe('good')
    expect(riskBand(E(0.03))).toBe('ok')
    expect(riskBand(E(0.05))).toBe('bad')
    expect(riskBand(E(0.1))).toBe('blunder')
  })

  it('rowLabel: zar "31" -> "3-1" + notasyon', () => {
    const t: VideoTurn = { p: 'W', d: '31', m: '8/5 6/5' }
    expect(rowLabel(t)).toEqual({ dice: '3-1', move: '8/5 6/5' })
    expect(rowLabel({ p: 'W' })).toEqual({ dice: '', move: '' })
  })
})
