import { describe, it, expect } from 'vitest'
import { canSubmit, statusLabel, showAligner } from './VideoAnaliz'

// Sayfa React glue; sözleşmenin karar mantığı (gönder aktif mi, durum etiketi, aligner
// görünür mü) saf fonksiyonlarda. Repoda DOM test ortamı yok -> saf mantığı doğrularız.
describe('VideoAnaliz karar mantığı', () => {
  const file = new Blob(['x'], { type: 'video/mp4' }) as File

  it('dosyasız gönder pasif', () => {
    expect(canSubmit(null, 7)).toBe(false)
  })

  it('match_length seçilmeden gönder engelli, seçilince aktif', () => {
    expect(canSubmit(file, null)).toBe(false)
    expect(canSubmit(file, 7)).toBe(true)
  })

  it('upload sonrası (status=uploaded) aligner görünür, sonra gizli', () => {
    expect(showAligner('uploaded')).toBe(true)
    expect(showAligner('queued')).toBe(false)
    expect(showAligner('processing')).toBe(false)
    expect(showAligner('ready')).toBe(false)
  })

  it('durum etiketi: işleniyor yüzdeyi gösterir', () => {
    expect(statusLabel('processing', 42)).toBe('İşleniyor %42')
    expect(statusLabel('queued', 0)).toBe('Sırada')
    expect(statusLabel('review', 100)).toBe('İnceleme')
    expect(statusLabel('ready', 100)).toBe('Hazır')
    expect(statusLabel('failed', 0)).toBe('Hata')
  })
})
