import { describe, it, expect } from 'vitest'
import { clampSel } from './revalidate'

describe('clampSel', () => {
  it('seçimi [0, len-1] aralığına kırpar', () => {
    expect(clampSel(5, 3)).toBe(2) // aşan -> son
    expect(clampSel(-1, 3)).toBe(0) // negatif -> ilk
    expect(clampSel(1, 3)).toBe(1) // içeride -> aynı
  })

  it('boş listede 0', () => {
    expect(clampSel(2, 0)).toBe(0)
  })
})
