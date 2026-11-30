import { describe, it, expect } from 'vitest'
import { seekTimeForTurn } from './seek'
import type { VideoTurn } from '../../api'

describe('seekTimeForTurn', () => {
  it('seçili turun zaman damgasını (t) döndürür', () => {
    const turns: VideoTurn[] = [{ p: 'W', t: 12.4 }, { p: 'B', t: 25.1 }]
    expect(seekTimeForTurn(turns, 0)).toBe(12.4)
    expect(seekTimeForTurn(turns, 1)).toBe(25.1)
  })

  it('t yoksa veya aralık dışıysa null', () => {
    expect(seekTimeForTurn([{ p: 'W' }], 0)).toBeNull() // t yok
    expect(seekTimeForTurn([{ p: 'W', t: 5 }], 3)).toBeNull() // aralık dışı
  })
})
