// Re-run validation sonrası hamle sayısı değişince seçili indeksi geçerli aralığa kırp.
export function clampSel(sel: number, len: number): number {
  if (len <= 0) return 0
  return Math.max(0, Math.min(len - 1, sel))
}
