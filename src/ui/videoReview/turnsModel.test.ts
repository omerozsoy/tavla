import { describe, it, expect } from 'vitest'
import { editTurn, insertTurn, deleteTurn, swapPlayers, groupByGame } from './turnsModel'
import type { VideoTurn } from '../../api'

const T = (p: string, m = '', extra: Partial<VideoTurn> = {}): VideoTurn => ({ p, m, ...extra })

describe('turnsModel', () => {
  it('editTurn yalnız hedef turu yamalar', () => {
    const turns = [T('W', '8/5'), T('B', '24/18')]
    const out = editTurn(turns, 0, { m: '6/5', d: '31' })
    expect(out[0]).toEqual({ p: 'W', m: '6/5', d: '31' })
    expect(out[1]).toBe(turns[1]) // diğeri dokunulmaz
    expect(turns[0].m).toBe('8/5') // orijinal mutasyona uğramaz
  })

  it('insertTurn araya ekler (uzunluk+1)', () => {
    const turns = [T('W', 'a'), T('B', 'b')]
    const out = insertTurn(turns, 1, T('W', 'x'))
    expect(out).toHaveLength(3)
    expect(out[1].m).toBe('x')
    expect(out[2].m).toBe('b')
  })

  it('deleteTurn çıkarır (uzunluk-1)', () => {
    const turns = [T('W', 'a'), T('B', 'b'), T('W', 'c')]
    const out = deleteTurn(turns, 1)
    expect(out).toHaveLength(2)
    expect(out.map((t) => t.m)).toEqual(['a', 'c'])
  })

  it('swapPlayers tüm oyuncu renklerini çevirir', () => {
    const turns = [T('W', 'a'), T('B', 'b')]
    const out = swapPlayers(turns)
    expect(out.map((t) => t.p)).toEqual(['B', 'W'])
    expect(out[0].m).toBe('a') // notasyon korunur
  })

  it('groupByGame end sınırından böler + orijinal indeks korunur', () => {
    const turns = [T('W', 'a'), T('W', '1p', { k: 'end' }), T('B', 'c')]
    const groups = groupByGame(turns)
    expect(groups).toHaveLength(2)
    expect(groups[0].turns.map((x) => x.index)).toEqual([0, 1])
    expect(groups[1].turns.map((x) => x.index)).toEqual([2])
    expect(groups[1].turns[0].turn.m).toBe('c')
  })
})
