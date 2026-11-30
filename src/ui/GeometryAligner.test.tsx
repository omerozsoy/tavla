import { describe, it, expect } from 'vitest'
import { HANDLES, DEFAULT_HANDLES, computeGeometry, applyDrag } from './GeometryAligner'

// geom_tool.py portunun ÇEKİRDEĞİ saf fonksiyonlar (cols/applyDrag/computeGeometry).
// React sarmalayıcı bunların ince glue'su; repoda DOM test ortamı (jsdom/testing-library)
// yok, bu yüzden sözleşmeyi saf mantık üzerinden doğruluyoruz.
describe('GeometryAligner geometri çekirdeği', () => {
  it('7 sürüklenebilir tutamaç tanımlar (SOL/BAR◄/BAR►/SAĞ/ÜST/ORTA/ALT)', () => {
    expect(HANDLES).toHaveLength(7)
    expect(HANDLES.map((x) => x.key).sort()).toEqual(
      ['barLX', 'barRX', 'botY', 'leftX', 'rightX', 'topY', 'ymidY'],
    )
  })

  it('tutamaç sürüklemesi hedef handle\'ı değiştirir ve geometriye akar', () => {
    const h = applyDrag(DEFAULT_HANDLES, 'leftX', 'x', 250, 999, 1200, 720)
    expect(h.leftX).toBe(250)

    const g = computeGeometry(h, 0, 0, 0.9, 1200, 720)
    const g0 = computeGeometry(DEFAULT_HANDLES, 0, 0, 0.9, 1200, 720)
    expect(g.handles.leftX).toBe(250)
    // SOL sağa kaydı -> ilk üst sütun da sağa kayar
    expect(g.cols_top[0]).toBeGreaterThan(g0.cols_top[0])
    expect(g.cols_top).toHaveLength(12)
  })

  it('perspektif cols_top\'u kaydırır ama cols_bot\'a dokunmaz', () => {
    const base = computeGeometry(DEFAULT_HANDLES, 0, 0, 0.9, 1200, 720)
    const shifted = computeGeometry(DEFAULT_HANDLES, 12, 0, 0.9, 1200, 720)
    expect(shifted.cols_top[0]).not.toBe(base.cols_top[0])
    expect(shifted.cols_bot[0]).toBe(base.cols_bot[0])
  })

  it('applyDrag kareyi taşmaya karşı kelepçeler', () => {
    const h = applyDrag(DEFAULT_HANDLES, 'topY', 'y', 0, -50, 1200, 720)
    expect(h.topY).toBe(14)
    const h2 = applyDrag(DEFAULT_HANDLES, 'rightX', 'x', 99999, 0, 1200, 720)
    expect(h2.rightX).toBe(1200 - 14)
  })
})
