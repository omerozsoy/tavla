import { describe, it, expect } from 'vitest'
import { engineBadgeState } from './MatchReport'

// Motor engine badge: saf sözleşme testi (DOM yok).
// 3 durum: motor+ok→rozet; gnubg/undefined→rozet yok; motor+hata→görünür hata, crash yok.
describe('engineBadgeState', () => {
  it('engine=motor + ok=true → rozet göster, hata yok', () => {
    const s = engineBadgeState('motor', true)
    expect(s.showBadge).toBe(true)
    expect(s.showError).toBe(false)
  })

  it('engine=gnubg → rozet yok, hata yok (mevcut görünüm)', () => {
    const s = engineBadgeState('gnubg', true)
    expect(s.showBadge).toBe(false)
    expect(s.showError).toBe(false)
  })

  it('engine=undefined → rozet yok, hata yok (mevcut görünüm)', () => {
    const s = engineBadgeState(undefined, undefined)
    expect(s.showBadge).toBe(false)
    expect(s.showError).toBe(false)
  })

  it('engine=motor + ok=false → hata göster, rozet yok, crash yok', () => {
    const s = engineBadgeState('motor', false)
    expect(s.showBadge).toBe(false)
    expect(s.showError).toBe(true)
  })
})
