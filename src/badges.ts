import type { IconName } from './ui/Icon'

// ---- Basarim rozetleri (backend ile ayni id'ler) ----
export interface BadgeDef {
  id: string
  icon: IconName
  key: string // i18n anahtari
}

export const BADGES: BadgeDef[] = [
  { id: 'first_win', icon: 'medal', key: 'badge.firstWin' },
  { id: 'games_10', icon: 'medal', key: 'badge.games10' },
  { id: 'games_50', icon: 'medal', key: 'badge.games50' },
  { id: 'games_100', icon: 'medal', key: 'badge.games100' },
  { id: 'games_500', icon: 'medal', key: 'badge.games500' },
  { id: 'wins_10', icon: 'trophy', key: 'badge.wins10' },
  { id: 'wins_50', icon: 'trophy', key: 'badge.wins50' },
  { id: 'wins_100', icon: 'trophy', key: 'badge.wins100' },
  { id: 'rating_1600', icon: 'crown', key: 'badge.usta' },
  { id: 'rating_1800', icon: 'crown', key: 'badge.master' },
  { id: 'rating_2000', icon: 'crown', key: 'badge.gm' },
  { id: 'rating_2200', icon: 'crown', key: 'badge.legend' },
]

export const BADGE_MAP: Record<string, BadgeDef> = Object.fromEntries(
  BADGES.map((b) => [b.id, b]),
)

// ---- Lig / seviye (rating veya PR'ye gore) ----
// Standart tavla seviye tablosu: her seviyenin rating alt esigi (min) ve o seviyeye
// karsilik gelen ust PR esigi (prMax; PR dusuk = iyi). Rookie prMax = sonsuz (>40).
export interface Division {
  min: number // rating alt esigi
  prMax: number // bu seviye icin en yuksek (en kotu) PR degeri
  epMin: number // bu seviye icin gereken en az EP (tecrube; Σ mac hedef puani). Rookie=0.
  key: string
  icon: IconName
  color: string
}

// 20 kademe. Dusukten yuksege (rating). divisionOf en yuksek uyani secer.
// prMax: o kademeye karsilik gelen en yuksek (yaklasik) PR esigi (PR dusuk = iyi).
// epMin: o kademe icin gereken en az tecrube (EP). Kademe yukseldikce artar (plato olabilir).
export const DIVISIONS: Division[] = [
  { min: 0, prMax: Infinity, epMin: 0, key: 'div.rookie', icon: 'medal', color: '#8a8377' },
  { min: 1200, prMax: 40, epMin: 0, key: 'div.novice', icon: 'medal', color: '#9aa3ab' },
  { min: 1400, prMax: 30, epMin: 0, key: 'div.beginner', icon: 'medal', color: '#a1663a' },
  { min: 1450, prMax: 22, epMin: 20, key: 'div.developing', icon: 'trophy', color: '#cd7f32' },
  { min: 1500, prMax: 16.0, epMin: 50, key: 'div.i3', icon: 'trophy', color: '#e6b422' },
  { min: 1600, prMax: 14.0, epMin: 100, key: 'div.i2', icon: 'trophy', color: '#e6b422' },
  { min: 1700, prMax: 12.0, epMin: 150, key: 'div.i1', icon: 'trophy', color: '#e6b422' },
  { min: 1800, prMax: 10.0, epMin: 200, key: 'div.a3', icon: 'trophy', color: '#3fb6a8' },
  { min: 1900, prMax: 8.5, epMin: 250, key: 'div.a2', icon: 'trophy', color: '#3fb6a8' },
  { min: 1950, prMax: 7.5, epMin: 300, key: 'div.a1', icon: 'trophy', color: '#3fb6a8' },
  { min: 2000, prMax: 6.5, epMin: 300, key: 'div.m3', icon: 'crown', color: '#7b6fd4' },
  { min: 2050, prMax: 5.5, epMin: 350, key: 'div.m2', icon: 'crown', color: '#7b6fd4' },
  { min: 2100, prMax: 4.75, epMin: 400, key: 'div.m1', icon: 'crown', color: '#7b6fd4' },
  { min: 2150, prMax: 4.0, epMin: 400, key: 'div.g3', icon: 'crown', color: '#c9563f' },
  { min: 2200, prMax: 3.5, epMin: 450, key: 'div.g2', icon: 'crown', color: '#c9563f' },
  { min: 2250, prMax: 3.0, epMin: 500, key: 'div.g1', icon: 'crown', color: '#c9563f' },
  { min: 2300, prMax: 2.75, epMin: 500, key: 'div.g0', icon: 'crown', color: '#c9563f' },
  { min: 2350, prMax: 2.5, epMin: 600, key: 'div.sgm3', icon: 'crown', color: '#ffcf40' },
  { min: 2400, prMax: 2.25, epMin: 600, key: 'div.sgm2', icon: 'crown', color: '#ffcf40' },
  { min: 2500, prMax: 2.0, epMin: 600, key: 'div.sgm1', icon: 'crown', color: '#ffcf40' },
]

// ---- Rating esiklerinin CALISMA ZAMANI hidrasyonu ----
// Esikler artik yonetim panelinden (Ayarlar > Rating Ayar) duzenlenir ve /api/rank-divisions
// ucundan gelir. Yukaridaki tablolar VARSAYILAN'dir; applyRankThresholds() yalniz `min`
// alanlarini YERINDE gunceller (dizi/obje kimligi korunur) -> `ranks.ts` RANKS girdileri
// bu objelere baglidir (getter) ve otomatik senkron kalir. prMax/renk/ikon DEGISMEZ.
// MAIN_DIVISIONS satirlari ailenin TABAN kademesini izler (Lig sekmesi gruplamasi).
const MAIN_TO_TIER: Record<string, string> = {
  'div.rookie': 'div.rookie',
  'div.novice': 'div.novice',
  'div.beginner': 'div.beginner',
  'div.developing': 'div.developing',
  'div.intermediate': 'div.i3',
  'div.advanced': 'div.a3',
  'div.master': 'div.m3',
  'div.grandmaster': 'div.g3',
  'div.superGrandmaster': 'div.sgm3',
}

/**
 * Sunucudan gelen esikleri uygula. Yalniz BILINEN anahtarlar ve SAYI degerler kabul edilir;
 * sonuc KESIN ARTAN degilse tumuyle REDDEDILIR (bozuk ayar rutbeleri erisilemez yapmasin).
 * @returns uygulandi mi
 */
export function applyRankThresholds(mins: Record<string, unknown>): boolean {
  const next = DIVISIONS.map((d) => {
    const v = mins[d.key]
    return typeof v === 'number' && Number.isFinite(v) && v >= 0 ? Math.round(v) : d.min
  })
  for (let i = 1; i < next.length; i++) if (next[i] <= next[i - 1]) return false
  DIVISIONS.forEach((d, i) => {
    d.min = next[i]
  })
  const byKey = Object.fromEntries(DIVISIONS.map((d) => [d.key, d.min]))
  for (const m of MAIN_DIVISIONS) {
    const tier = MAIN_TO_TIER[m.key]
    if (tier !== undefined && byKey[tier] !== undefined) m.min = byKey[tier]
  }
  return true
}

/**
 * Sunucudan gelen PR UST esiklerini uygula. PR dusuk = iyi -> esikler kademe yukseldikce
 * KESIN AZALAN olmali; degilse tumuyle REDDEDILIR. Rookie SONSUZ kalir (JSON'da temsil
 * edilemez; sunucu da gondermez) -> her PR en kotu ihtimalle Rookie bandina duser.
 * @returns uygulandi mi
 */
export function applyPrThresholds(prMax: Record<string, unknown>): boolean {
  const next = DIVISIONS.map((d) => {
    if (d.key === 'div.rookie') return Infinity // taban band: daima sonsuz
    const v = prMax[d.key]
    return typeof v === 'number' && Number.isFinite(v) && v > 0 ? v : d.prMax
  })
  for (let i = 1; i < next.length; i++) if (!(next[i] < next[i - 1])) return false
  DIVISIONS.forEach((d, i) => {
    d.prMax = next[i]
  })
  const byKey = Object.fromEntries(DIVISIONS.map((d) => [d.key, d.prMax]))
  for (const m of MAIN_DIVISIONS) {
    const tier = MAIN_TO_TIER[m.key]
    if (tier !== undefined && byKey[tier] !== undefined) m.prMax = byKey[tier]
  }
  return true
}

/**
 * Sunucudan gelen MIN EP esiklerini uygula. EP kademe yukseldikce AZALMAYAN olmali (plato OK);
 * azalan bir deger tumuyle REDDEDILIR. Rookie dahil tum kademeler sayisaldir (0+).
 * @returns uygulandi mi
 */
export function applyEpThresholds(epMin: Record<string, unknown>): boolean {
  const next = DIVISIONS.map((d) => {
    const v = epMin[d.key]
    return typeof v === 'number' && Number.isFinite(v) && v >= 0 ? Math.round(v) : d.epMin
  })
  for (let i = 1; i < next.length; i++) if (next[i] < next[i - 1]) return false // azalmayan
  DIVISIONS.forEach((d, i) => {
    d.epMin = next[i]
  })
  const byKey = Object.fromEntries(DIVISIONS.map((d) => [d.key, d.epMin]))
  for (const m of MAIN_DIVISIONS) {
    const tier = MAIN_TO_TIER[m.key]
    if (tier !== undefined && byKey[tier] !== undefined) m.epMin = byKey[tier]
  }
  return true
}

/** Yururlukteki esikler (anahtar => min) — onbellege yazmak icin. */
export function rankThresholds(): Record<string, number> {
  return Object.fromEntries(DIVISIONS.map((d) => [d.key, d.min]))
}

/** Yururlukteki min EP esikleri (anahtar => epMin) — onbellege yazmak icin. */
export function epThresholds(): Record<string, number> {
  return Object.fromEntries(DIVISIONS.map((d) => [d.key, d.epMin]))
}

/** Yururlukteki PR ust esikleri (anahtar => prMax; rookie=Infinity HARIC — JSON'a yazilamaz). */
export function prThresholds(): Record<string, number> {
  return Object.fromEntries(
    DIVISIONS.filter((d) => Number.isFinite(d.prMax)).map((d) => [d.key, d.prMax]),
  )
}

// Rating -> seviye: rating'in ulastigi en yuksek kademe.
export function divisionOf(rating: number): Division {
  let d = DIVISIONS[0]
  for (const x of DIVISIONS) if (rating >= x.min) d = x
  return d
}

// Otoriter rank_key (div.*) -> Division. rank_key = 3-kriter sonucu (rating+PR+EP; PR/EP yalniz
// DUSURUR). Puan-only divisionOf yuksek-puan/dusuk-PR oyuncuyu sisirir -> rozet/site rank_key
// kullanir; bu kopru onu Division renk/etiketine cevirir. Bilinmeyen anahtar -> undefined.
export function divisionByKey(key: string): Division | undefined {
  return DIVISIONS.find((d) => d.key === key)
}

// Ana rutbeler (alt-tier'lar S1/S2, I1/I2 vb. katlanmis) - Lig sekmesi bunlari kullanir.
export const MAIN_DIVISIONS: Division[] = [
  { min: 0, prMax: Infinity, epMin: 0, key: 'div.rookie', icon: 'medal', color: '#8a8377' },
  { min: 1200, prMax: 40, epMin: 0, key: 'div.novice', icon: 'medal', color: '#9aa3ab' },
  { min: 1400, prMax: 30, epMin: 0, key: 'div.beginner', icon: 'medal', color: '#a1663a' },
  { min: 1450, prMax: 22, epMin: 20, key: 'div.developing', icon: 'trophy', color: '#cd7f32' },
  { min: 1500, prMax: 16.0, epMin: 50, key: 'div.intermediate', icon: 'trophy', color: '#e6b422' },
  { min: 1800, prMax: 10.0, epMin: 200, key: 'div.advanced', icon: 'trophy', color: '#3fb6a8' },
  { min: 2000, prMax: 6.5, epMin: 300, key: 'div.master', icon: 'crown', color: '#7b6fd4' },
  { min: 2150, prMax: 4.0, epMin: 400, key: 'div.grandmaster', icon: 'crown', color: '#c9563f' },
  { min: 2350, prMax: 2.5, epMin: 600, key: 'div.superGrandmaster', icon: 'crown', color: '#ffcf40' },
]

// Rating -> ana rutbe (Lig sekmesi gruplamasi icin).
export function mainDivisionOf(rating: number): Division {
  let d = MAIN_DIVISIONS[0]
  for (const x of MAIN_DIVISIONS) if (rating >= x.min) d = x
  return d
}

// PR -> seviye: PR dusuk = iyi. PR'nin girdigi ilk (en iyi) bracket.
export function divisionOfPR(pr: number): Division {
  const byPr = [...DIVISIONS].sort((a, b) => a.prMax - b.prMax)
  for (const d of byPr) if (pr <= d.prMax) return d
  return DIVISIONS[0]
}
