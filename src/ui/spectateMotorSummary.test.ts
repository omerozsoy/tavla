import { describe, it, expect } from 'vitest'
import type { RoomSummary } from '../api'

// İzleyici poll döngüsünün motor-terminal tespiti: saf sözleşme testi (DOM yok).
// Spec: engine='motor' && motorError set → TERMINAL (poll durur, hata gösterilir, gnubg'ye düşülmez).
// ready=true olduğu için poll döngüsünün `!s.ready → return` dalı ATLANIR; motorError kontrolü önce gelir.

/** Tick içindeki terminal tespitini birebir yansıtan saf yardımcı (Spectate.tsx tick'i ile aynı mantık). */
function isMotorTerminal(s: RoomSummary): boolean {
  return s.engine === 'motor' && !!s.motorError
}

describe('izleyici poll — motor terminal tespiti', () => {
  it('engine=motor + motorError set → terminal (poll durur)', () => {
    const s: RoomSummary = { ready: true, engine: 'motor', motorError: 'motor-review-missing' }
    expect(isMotorTerminal(s)).toBe(true)
  })

  it('engine=motor + motorError=corrupt → terminal', () => {
    const s: RoomSummary = { ready: true, engine: 'motor', motorError: 'motor-review-corrupt' }
    expect(isMotorTerminal(s)).toBe(true)
  })

  it('engine=motor + motorError YOK → normal (rozet var, poll devam etmeli)', () => {
    const s: RoomSummary = { ready: true, engine: 'motor' }
    expect(isMotorTerminal(s)).toBe(false)
  })

  it('engine=gnubg → terminal DEĞİL (eski davranış korunur)', () => {
    const s: RoomSummary = { ready: false, engine: 'gnubg' }
    expect(isMotorTerminal(s)).toBe(false)
  })

  it('engine=undefined + ready=false → terminal DEĞİL (gnubg geçici, poll devam)', () => {
    const s: RoomSummary = { ready: false }
    expect(isMotorTerminal(s)).toBe(false)
  })
})
