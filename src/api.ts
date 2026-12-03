// Laravel API istemcisi (token tabanli auth)
import type { Profile } from './storage'
import type { GameState, Player, Step } from './engine/types'
import { normalizeCountry } from './countries'
import { COIN_PACKAGES, type CoinPackage } from './coinPackages'
import { turnStarted, consumeBlur } from './secondScreen'
import { isIOSNativeApp } from './appEnv'

const API_URL =
  (import.meta.env.VITE_API_URL as string | undefined) ||
  // Dev'de Vite proxy'si kullanılır; böylece localhost/127.0.0.1 ile açılan
  // tarayıcı sayfası farklı origin'e CORS isteği göndermeden aynı hostta kalır.
  '/api'

const TOKEN_KEY = 'tavla.token'
const GATE_KEY = 'tavla.gate' // "kapali test" site sifresi (X-Site-Gate basligi)

// Kayit + sifre sifirlama ortak sifre politikasi (sunucu AuthController::passwordRules ile ayni):
// en az 12 karakter, en az 1 kucuk harf, 1 buyuk harf, 1 rakam. UX dogrulamasi; otorite sunucuda.
export function pwValid(v: string): boolean {
  return v.length >= 12 && /[a-z]/.test(v) && /[A-Z]/.test(v) && /[0-9]/.test(v)
}

// Arkadaş davet kodu: /?ref=KOD ile gelen ziyaretçinin kodunu sakla; kayıtta backend'e yolla
// (davet edene bağlanır, ödül ilk puanlı online maçta verilir). captureRef() App açılışında çağrılır.
const REF_KEY = 'tavla.ref'
export function captureRef(): void {
  try {
    const code = new URLSearchParams(window.location.search).get('ref')
    if (code && /^[A-Za-z0-9]{4,12}$/.test(code)) localStorage.setItem(REF_KEY, code.toUpperCase())
  } catch {
    /* yok */
  }
}
function refCode(): string | null {
  try {
    return localStorage.getItem(REF_KEY)
  } catch {
    return null
  }
}
function clearRef(): void {
  try {
    localStorage.removeItem(REF_KEY)
  } catch {
    /* yok */
  }
}

export function newCommandId(): string {
  if (typeof globalThis.crypto?.randomUUID === 'function') return globalThis.crypto.randomUUID()
  return `${Date.now()}-${Math.random().toString(16).slice(2)}-${Math.random().toString(16).slice(2)}`
}

export function getToken(): string | null {
  try {
    return localStorage.getItem(TOKEN_KEY)
  } catch {
    return null
  }
}

// Site kapisi (SITE_PASSWORD): sifreyi localStorage'da tut, her istekte X-Site-Gate yolla.
export function getGate(): string | null {
  try {
    return localStorage.getItem(GATE_KEY)
  } catch {
    return null
  }
}
export function setGate(v: string | null) {
  try {
    if (v) localStorage.setItem(GATE_KEY, v)
    else localStorage.removeItem(GATE_KEY)
  } catch {
    /* yok */
  }
}
// Kapi 401'i gelince App'in sifre ekranini acmasi icin geri cagri.
let gateHandler: (() => void) | null = null
export function onGateRequired(fn: () => void) {
  gateHandler = fn
}
function setToken(t: string | null) {
  try {
    if (t) localStorage.setItem(TOKEN_KEY, t)
    else localStorage.removeItem(TOKEN_KEY)
  } catch {
    /* yok */
  }
}

export interface ServerUser {
  id: number
  first_name: string
  last_name: string
  country: string
  province?: string | null
  nickname: string
  email: string
  phone?: string | null
  phone_verified_at?: string | null
  avatar?: string | null
  birth_date?: string | null
  rating?: number
  rank_key?: string | null // efektif rütbe (yeni sistem AÇIKken div.*; yoksa null -> rating'e düşer)
  coins?: number
  unlocks?: string[]
  prefs?: Record<string, string> | null // cihazdan-bağımsız tercihler (tahta/tema/ses/dil...) — web↔app senkron
  avatar_frame?: string | null
  checker?: string | null
  badges?: string[]
  plan?: string
  plan_active?: 'free' | 'premium'
  plan_until?: string | null
  plan_since?: string | null
  auto_renew?: boolean
  trial_used?: boolean
  wins?: number
  losses?: number
  games_played?: number
  tournaments_won?: number // kazanilan online turnuva sayisi (user_stats)
  bot_match_cost?: number // bota karsi oynama ucreti (coin); admin ayari, UI pesinen gosterir
  is_admin?: boolean
  is_support?: boolean
  email_verified_at?: string | null
  game_state?: unknown
}

// Sunucu kullanicisini frontend Profile'ina cevir
export function toProfile(u: ServerUser): Profile {
  return {
    firstName: u.first_name,
    lastName: u.last_name,
    country: normalizeCountry(u.country),
    province: u.province ?? '',
    nickname: u.nickname,
    email: u.email,
    phone: u.phone ?? '',
    avatar: u.avatar ?? undefined,
    birthDate: u.birth_date ?? undefined,
  }
}

class ApiError extends Error {
  status: number
  errors?: Record<string, string[]>
  gate = false // 401 site-kapisindan geldiyse (token gecersiz DEGIL)
  // Govde JSON degil (nginx/PHP-FPM HTML hata sayfasi: deploy'da FPM reload, 502/504 vb.).
  // Uygulamanin kendi cevabi DEGIL -> gecici sayilir; oturumu dusurmez, komut tekrar denenir.
  nonJson = false
  data?: unknown // ham yanıt gövdesi (ör. 403 konuşma yasağı: {error,muted_seconds,level})
  constructor(status: number, message: string, errors?: Record<string, string[]>) {
    super(message)
    this.status = status
    this.errors = errors
  }
}

// Oturum GERCEKTEN reddedildi mi (gecersiz/suresi dolmus token -> 401)? Ag kopuklugu
// (fetch TypeError), 5xx/502 (sunucu/proxy), JSON olmayan hata sayfasi veya site-kapisi
// 401'i oturumu DUSURMEMELI: token saklanir, baglanti gelince tekrar denenir.
export function isAuthRejected(e: unknown): boolean {
  return e instanceof ApiError && e.status === 401 && !e.gate && !e.nonJson
}

// Gecici (tekrar denenebilir) hata mi? Ag kopuklugu (fetch TypeError), proxy'nin 502/504'u
// veya JSON olmayan hata sayfasi. Uygulamanin JSON cevaplari (409/422/429, bilincli 503
// "dogrulama servisi yok" vb.) gecici DEGIL -> anlamli mesajlari aynen gosterilir.
export function isTransientError(e: unknown): boolean {
  if (e instanceof TypeError) return true
  return e instanceof ApiError && (e.nonJson || e.status === 502 || e.status === 504)
}

async function req<T>(path: string, options: RequestInit = {}, timeoutMs?: number): Promise<T> {
  const token = getToken()
  const gate = getGate()
  // ISTEK ZAMAN ASIMI (yalniz timeoutMs verilen cagrilar, or. oyun komutlari): sunucu TCP'yi
  // KABUL edip HIC cevap vermezse (doygun PHP-FPM/proxy istegi backlog'da tutar) ciplak fetch
  // SURESIZ asili kalir -> buton sonsuza dek "Gonderiliyor...", otoriter saat isler, rakip
  // sureden kazanir ([[turnuva-akicilik-validator-darbogazi]] artigi: sunucu darbogazi kuculdu
  // ama TEK stall'lu istek hâlâ hamleyi kurtarilamaz kilitliyordu). Zaman asiminda abort et ->
  // asagida gecici (nonJson) ApiError'a cevrilir -> roomCommand AYNI command_id ile guvenle
  // yeniden dener (sunucu idempotent; iki kez uygulanmaz).
  const ctrl = timeoutMs ? new AbortController() : null
  const timer = ctrl ? setTimeout(() => ctrl.abort(), timeoutMs) : null
  let res: Response
  try {
    res = await fetch(`${API_URL}${path}`, {
      ...options,
      signal: ctrl?.signal ?? options.signal,
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        ...(gate ? { 'X-Site-Gate': gate } : {}),
        // Güvenlik Kalkanı "kim hangi sayfada" için o anki SPA rotasını bildir (yalnız yol, gizli veri yok).
        ...(typeof location !== 'undefined' ? { 'X-Page': location.pathname } : {}),
        // iOS native app (Capacitor) UA'da Safari'den ayrışmaz -> kanalı doğru damgalamak için sunucuya bildir.
        ...(isIOSNativeApp() ? { 'X-App-Platform': 'ios' } : {}),
        ...(options.headers || {}),
      },
    })
  } catch (e) {
    if (ctrl?.signal.aborted) {
      const err = new ApiError(0, 'Sunucu zamanında yanıt vermedi')
      err.nonJson = true // gecici -> roomCommand yeniden dener (asili istek = 502/504 gibi)
      throw err
    }
    throw e // ag kopuklugu (fetch TypeError) — cagiran zaten gecici sayar
  } finally {
    if (timer) clearTimeout(timer)
  }
  const text = await res.text()
  let data
  try {
    data = text ? JSON.parse(text) : {}
  } catch {
    // Onceden burada ham SyntaxError firliyordu (status'suz) -> ekranda genel "Sunucuya
    // ulasilamadi" ciktiyor, gecici oldugu anlasilmiyordu.
    const err = new ApiError(res.status, 'Sunucu gecersiz yanit verdi')
    err.nonJson = true
    throw err
  }
  if (!res.ok) {
    // Site kapisi: yanlis/eksik sifre -> sifre ekranini ac, saklanan yanlis sifreyi temizle.
    if (res.status === 401 && (data as { gate?: boolean }).gate) {
      setGate(null)
      gateHandler?.()
      const err = new ApiError(res.status, data.message || 'Hata', data.errors)
      err.gate = true
      throw err
    }
    const err = new ApiError(res.status, data.message || 'Hata', data.errors)
    err.data = data
    throw err
  }
  return data as T
}

export { ApiError }

// Push bildirimi: Capacitor native uygulama FCM token'ini sunucuya kaydeder/siler.
// Web/tarayicida cagrilmaz (bkz. src/push.ts isNativePlatform guard).
export async function registerPushToken(token: string, platform = 'android'): Promise<void> {
  await req('/push/register', { method: 'POST', body: JSON.stringify({ token, platform }) })
}
export async function unregisterPushToken(token: string): Promise<void> {
  await req('/push/unregister', { method: 'POST', body: JSON.stringify({ token }) })
}

// GERÇEK-ZAMANLI PUSH yapılandırması (public): Reverb açık mı + public app key. enabled=false
// (varsayılan) iken istemci Echo'yu HİÇ kurmaz -> saf poll (dormant). SECRET dönmez.
export async function getRealtimeConfig(): Promise<{ enabled: boolean; key: string }> {
  return req('/realtime-config')
}

// Lig sayfası logoları (admin panelden yönetilir; realtime-config'ten gelir). Tam URL döner
// (boşsa backend gömülü varsayılanı verir). Modül-seviyesinde cache'li -> iki banner tek istek paylaşır.
let _brandingLogos: Promise<{ superLig: string; takimlar: string }> | null = null
export function getBrandingLogos(): Promise<{ superLig: string; takimlar: string }> {
  if (!_brandingLogos) {
    _brandingLogos = req<{ superLigLogo?: string; takimlarLigiLogo?: string }>('/realtime-config')
      .then((d) => ({
        superLig: d.superLigLogo || '/super-lig-logo.png',
        takimlar: d.takimlarLigiLogo || '/takimlar-ligi-logo.png',
      }))
      .catch(() => ({ superLig: '/super-lig-logo.png', takimlar: '/takimlar-ligi-logo.png' }))
  }
  return _brandingLogos
}

// Açılış Pratiği havuzu (public, lazy): band başı sayı + sayfalı pozisyonlar (bundle'a gömülü DEĞİL).
export async function getOpeningCounts(): Promise<Record<string, number>> {
  return req('/opening-positions/counts')
}
export async function getOpeningPage(
  band: string,
  page: number,
  per = 20,
): Promise<{ items: { xgid: string; answer: string; dice: string }[] }> {
  return req(`/opening-positions?band=${encodeURIComponent(band)}&page=${page}&per=${per}`)
}

// --- Fotograftan Pozisyon Analizi -------------------------------------------------
export interface PhotoHintCandidate {
  move: string
  equity?: number
  eqdiff?: number
  /** gnubg servisi notasyondan türetir (fixed-board index: beyaz p-1 / siyah 24-p); okları çizmek için */
  steps?: Step[]
}
export interface PhotoAnalysisResult {
  id: number
  status: 'pending' | 'done' | 'invalid' | 'failed'
  valid: boolean
  position: {
    points: number[]
    bar: { white: number; black: number }
    turn: string
    dice: number[]
    cube: { value: number; owner: string | null }
    matchLength?: number
    score?: { white: number; black: number }
    crawford?: boolean
    /** cekilmis (teklif edilmis) kup: by = ceken, value = teklif edilen deger. cube = cekilmeden onceki hal */
    cube_offer?: { by: 'white' | 'black'; value: number } | null
  } | null
  /** zar varsa result.hint (hamle adaylari); zar YOKSA gnubg kup analizi doner (cube + evaluate) */
  hint: {
    gnubgid?: string
    result?: { hint?: PhotoHintCandidate[] }
    cube?: { proper?: string; equities?: { noDouble?: number; doubleTake?: number; doublePass?: number } }
    /** [kazanma, gammon kazanma, bg kazanma, gammon kaybetme, bg kaybetme, equity] (sirasi gelen icin) */
    evaluate?: number[]
  } | null
  debug: {
    board_conf?: number
    checkers?: number
    white?: number
    black?: number
    dice_detected?: number
    valid?: boolean
    /** fotografi cekenin tas rengi; position.points'te POZITIF = fotografi ceken */
    photographer?: 'light' | 'dark'
    dice_side?: 'left' | 'right' | 'none'
    /** kendi kup modelimizle bulunan kup (yoksa null); zone: sag=ceken katladi (rakipte), sol=cekende, bar=ortada */
    cube?: {
      zone: 'offer' | 'offer_taken' | 'my_side' | 'opp_side' | 'front_me' | 'front_opp'
      owner: 'white' | 'black' | null
      offer_by?: 'white' | 'black' | null
      value: number
      /** model = CubeClassify 2/4 kesin okudu; model_ge8 = "8 veya ustu" (tam deger tahmini) */
      value_src?: 'model' | 'model_ge8' | 'centered'
    } | null
  } | null
  error: string | null
}

/** Kullanici ayarlari: kup (deger/sahip) + mac (uzunluk 0=para, skor, crawford). 'white' = fotografi
 * ceken. Ayni taninan konum bu ayarlarla gnubg'ye yeniden -> guncel sonuc (foto/tanima tekrar yok). */
export interface PhotoSettings {
  cube_value: number
  cube_owner: 'white' | 'black' | null
  /** CEKILMIS kup (ortada, kimsenin degil): ceken oyuncu; cube_value = teklif edilen deger */
  cube_offer: 'white' | 'black' | null
  match_length: number
  score_me: number
  score_opp: number
  crawford: boolean
  /** kullanici zar okumasini duzeltir ([] veya [d1,d2]); gonderilmezse tanimanin okudugu kalir */
  dice?: number[]
  /** kullanici sirayi duzeltir ('white' = ceken/bende, 'black' = rakip/karsida); yoksa tanima kalir */
  turn?: 'white' | 'black'
}
export async function setPhotoAnalysisSettings(id: number, s: PhotoSettings): Promise<PhotoAnalysisResult> {
  return req(`/photo-analysis/${id}/settings`, { method: 'POST', body: JSON.stringify(s) })
}

/** Tahta fotografini yukle -> kuyruk kaydi (id + pending). multipart -> req() DEGIL (json zorlar); dogrudan fetch. */
export async function uploadPhotoAnalysis(file: Blob, flip = false): Promise<{ id: number; status: string }> {
  const token = getToken()
  const gate = getGate()
  const fd = new FormData()
  fd.append('image', file, 'board.jpg')
  if (flip) fd.append('flip', '1')
  const res = await fetch(`${API_URL}/photo-analysis`, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...(gate ? { 'X-Site-Gate': gate } : {}),
    },
    body: fd, // Content-Type (multipart boundary) tarayici tarafindan set edilir
  })
  const text = await res.text()
  const data = text ? JSON.parse(text) : {}
  if (!res.ok) {
    throw new ApiError(res.status, (data as { message?: string }).message || 'Yükleme başarısız', (data as { errors?: Record<string, string[]> }).errors)
  }
  return data
}

/** Analiz kaydini poll et (pending -> done/invalid/failed). */
export async function getPhotoAnalysis(id: number): Promise<PhotoAnalysisResult> {
  return req(`/photo-analysis/${id}`)
}

/** "Hatali tarama bildir" -> kayit admin incelemesine isaretlenir (elle duzeltme + egitim etiketi). */
export async function reportPhotoAnalysis(id: number): Promise<{ ok: boolean }> {
  return req(`/photo-analysis/${id}/report`, { method: 'POST' })
}

// --- Admin foto duzeltme (/foto-duzelt/<id>): gercek Board'da duzelt -> ground_truth kaydet ---
export interface AdminPhotoAnalysis {
  id: number
  position: PhotoAnalysisResult['position'] | null
  recognized: { dice: number[]; cube: { value: number; owner: string | null } | null }
  flip: boolean
  photographer: string | null
  status: string
  valid: boolean
  image_url: string
}

/** Admin: kaydi getir (tanınan konum + okunan zar/küp + imzalı görsel URL). */
export async function adminGetPhotoAnalysis(id: number): Promise<AdminPhotoAnalysis> {
  return req(`/admin/photo-analysis/${id}`)
}

/** Admin: duzeltilmis konumu egitim etiketi (ground_truth) olarak kaydet. */
export async function adminLabelPhotoAnalysis(id: number, groundTruth: object): Promise<{ ok: boolean }> {
  return req(`/admin/photo-analysis/${id}/label`, { method: 'POST', body: JSON.stringify({ ground_truth: groundTruth }) })
}

// --- Video analiz (/video-analiz): maç videosu yukle -> geometri oturt -> .mat + gnubg ---
export type VideoStatus = 'uploaded' | 'fitted' | 'queued' | 'processing' | 'review' | 'ready' | 'failed'

export interface VideoJobRow {
  id: number
  title: string | null
  winner: string | null
  loser: string | null
  match_length: number
  status: VideoStatus
  progress: number
  match_id: number | null
  created_at: string
}

/** Düzenlenebilir kaynak tur (editör): p=W/B, d=zar ("31"), m=notasyon, t=saniye zaman damgası,
 * k=tür ('cube'=küp kararı; yoksa hamle), s=turnsPlayed (segmentasyon). */
export interface VideoTurn {
  p: string
  d?: string
  m?: string
  t?: number
  k?: string
  s?: number
}

export interface VideoJobDetail {
  id: number
  title: string | null
  match_length: number
  status: VideoStatus
  progress: number
  match_id: number | null
  mat_text: string | null
  turns: VideoTurn[] | null
  analysis: MatReview | null
  version: number
  error: string | null
}

export interface VideoUploadMeta {
  match_length: number
  title?: string
  winner?: string
  loser?: string
}

/** Maç videosu yukle -> VideoJob (geometri oturtmaya hazir). multipart -> dogrudan fetch. */
export async function videoUpload(
  file: Blob,
  meta: VideoUploadMeta,
  onProgress?: (pct: number) => void,
): Promise<{ id: number; status: VideoStatus; frame_url: string | null }> {
  const token = getToken()
  const gate = getGate()
  const fd = new FormData()
  fd.append('video', file, 'match.mp4')
  fd.append('match_length', String(meta.match_length))
  if (meta.title) fd.append('title', meta.title)
  if (meta.winner) fd.append('winner', meta.winner)
  if (meta.loser) fd.append('loser', meta.loser)
  // XHR (fetch'in aksine upload.onprogress verir -> büyük video % göstergesi).
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest()
    xhr.open('POST', `${API_URL}/video/upload`)
    xhr.setRequestHeader('Accept', 'application/json')
    if (token) xhr.setRequestHeader('Authorization', `Bearer ${token}`)
    if (gate) xhr.setRequestHeader('X-Site-Gate', gate)
    xhr.upload.onprogress = (e) => {
      if (onProgress && e.lengthComputable) onProgress(Math.round((e.loaded / e.total) * 100))
    }
    xhr.onload = () => {
      const data = xhr.responseText ? JSON.parse(xhr.responseText) : {}
      if (xhr.status >= 200 && xhr.status < 300) resolve(data)
      else reject(new ApiError(xhr.status, (data as { message?: string }).message || 'Yükleme başarısız', (data as { errors?: Record<string, string[]> }).errors))
    }
    xhr.onerror = () => reject(new ApiError(0, 'Ağ hatası (yükleme)'))
    xhr.send(fd)
  })
}

/** Oturtulan geometriyi kaydet -> isleme kuyruguna al. */
export async function videoGeometry(id: number, geometry: object): Promise<{ status: VideoStatus }> {
  return req(`/video/${id}/geometry`, { method: 'POST', body: JSON.stringify({ geometry }) })
}

/** Tek isin durumu (poll). */
export async function videoStatus(id: number): Promise<VideoJobDetail> {
  return req(`/video/${id}`)
}

/** Kullanicinin video isleri (gecmis). */
export async function videoList(): Promise<{ jobs: VideoJobRow[] }> {
  return req('/video')
}

/** Geometri oturtma karesi: endpoint auth:sanctum (Bearer) -> <img src> token tasiyamaz;
 * token'li fetch ile blob cekip objectURL dondur (cagiran revokeObjectURL yapmali). */
export async function videoFrameBlob(id: number): Promise<string> {
  const token = getToken()
  const res = await fetch(`${API_URL}/video/${id}/frame`, {
    headers: { ...(token ? { Authorization: `Bearer ${token}` } : {}) },
  })
  if (!res.ok) throw new ApiError(res.status, 'Kare alınamadı')
  return URL.createObjectURL(await res.blob())
}

/** .mat'i gnubg ile analiz et -> hint sakla + READY. Dönen analysis = MatReview şekli. */
export async function videoAnalyze(id: number): Promise<{ status: VideoStatus; analysis: MatReview }> {
  return req(`/video/${id}/analyze`, { method: 'POST' })
}

/** İnceleme düzeltmesi: düzeltilmiş turlar (t=zaman damgası dahil) -> .mat yeniden + sürüm + analiz. */
export async function videoCorrect(
  id: number,
  turns: VideoTurn[],
): Promise<{ status: VideoStatus; analysis: MatReview }> {
  return req(`/video/${id}/correct`, { method: 'POST', body: JSON.stringify({ turns }) })
}

/** Optimize videonun imzalı geçici URL'i (inceleme oynatıcısı <video src>). Bearer header yok -> imza. */
export async function videoMediaUrl(id: number): Promise<{ url: string }> {
  return req(`/video/${id}/media-url`)
}

export async function register(
  input: Profile & { password: string },
): Promise<ServerUser> {
  const data = await req<{ user: ServerUser; token: string }>('/register', {
    method: 'POST',
    body: JSON.stringify({
      first_name: input.firstName,
      last_name: input.lastName,
      country: input.country,
      province: input.province ?? null,
      avatar: input.avatar ?? null,
      birth_date: input.birthDate || null,
      nickname: input.nickname,
      email: input.email,
      phone: input.phone || null,
      password: input.password,
      referral_code: refCode(),
    }),
  })
  setToken(data.token)
  clearRef() // kayıt tamam -> davet kodu tekrar kullanılmasın
  return data.user
}

// Google Sign-In istemci kimligi (gizli degil). tavlatv.com'a tasindiginda yeni "tavla"
// Google Cloud projesinde (proje no 164766354103) yeni OAuth istemcisi olusturuldu.
export const GOOGLE_CLIENT_ID =
  '164766354103-tnibk42t91nng26tehvbpjejks3mt5v5.apps.googleusercontent.com'

// iOS native Google Sign-In istemci kimligi (AYNI proje 164766354103 — serverClientId olarak
// GOOGLE_CLIENT_ID kullanilir, backend onu dogrular). iOS OAuth client bundle=com.tavlatv.app.
// Reversed hali (URL scheme) codemagic.yaml'da Info.plist'e enjekte edilir. Android webClientId
// kullanir, bu yalniz iOS icindir.
export const GOOGLE_IOS_CLIENT_ID =
  '164766354103-h8g304p9for1hvid2prbkbe07hvvfvif.apps.googleusercontent.com'

// Google ID token'i ile giris/kayit. isNew=true ise takma isim secmesi istenir.
export async function googleLogin(
  credential: string,
): Promise<{ user: ServerUser; isNew: boolean }> {
  const data = await req<{ user: ServerUser; token: string; isNew: boolean }>('/auth/google', {
    method: 'POST',
    body: JSON.stringify({ credential, referral_code: refCode() }),
  })
  setToken(data.token)
  if (data.isNew) clearRef() // yeni kayıt davet koduyla bağlandı -> tüket
  return { user: data.user, isNew: data.isNew }
}

// Apple identity token (iOS native) ile giris/kayit. isNew=true ise takma isim secmesi istenir.
export async function appleLogin(
  identityToken: string,
): Promise<{ user: ServerUser; isNew: boolean }> {
  const data = await req<{ user: ServerUser; token: string; isNew: boolean }>('/auth/apple', {
    method: 'POST',
    body: JSON.stringify({ identity_token: identityToken, referral_code: refCode() }),
  })
  setToken(data.token)
  if (data.isNew) clearRef()
  return { user: data.user, isNew: data.isNew }
}

// Android APK (native köprü enjekte olmayan WebView: GIS engelli, beyaz ekran) için SİSTEM-TARAYICI
// OAuth code akışı. Dönüş adresi App-Link (AndroidManifest + /.well-known/assetlinks.json ile eşleşir).
// KANONİK host www'SUZ: www.tavlatv.com -> 301 -> tavlatv.com. App-Link/redirect redirect'i KABUL ETMEZ
// -> www'suz (tavlatv.com) kullan (assetlinks.json tavlatv.com'da 200, manifest host da tavlatv.com).
export const GOOGLE_APP_REDIRECT = 'https://tavlatv.com/auth/google/app-return'

// Google yetkilendirme URL'i -> sistem tarayıcısında açılır (accounts.google.com, allowNavigation dışı
// olduğundan Capacitor harici tarayıcıda açar). Google giriş sonrası code'u GOOGLE_APP_REDIRECT'e döner.
export function googleAuthUrl(state: string): string {
  const p = new URLSearchParams({
    client_id: GOOGLE_CLIENT_ID,
    redirect_uri: GOOGLE_APP_REDIRECT,
    response_type: 'code',
    scope: 'openid email profile',
    state,
    prompt: 'select_account',
    access_type: 'online',
  })
  return 'https://accounts.google.com/o/oauth2/v2/auth?' + p.toString()
}

// App-Link ile app'e dönen 'code'u sunucuda id_token'a takas edip giriş yap (googleLogin ile aynı yanıt).
export async function googleCodeLogin(code: string): Promise<{ user: ServerUser; isNew: boolean }> {
  const data = await req<{ user: ServerUser; token: string; isNew: boolean }>('/auth/google/code', {
    method: 'POST',
    body: JSON.stringify({ code, redirect_uri: GOOGLE_APP_REDIRECT, referral_code: refCode() }),
  })
  setToken(data.token)
  if (data.isNew) clearRef()
  return { user: data.user, isNew: data.isNew }
}

// Arkadaş davet (referral) durumu + davet maili gönderme.
export type ReferralStatus = {
  code: string
  link: string
  reward: number
  count: number
  daily_limit: number
  remaining_today: number
}
export async function referralStatus(): Promise<ReferralStatus> {
  return req<ReferralStatus>('/me/referral')
}
export async function sendReferralInvite(email: string): Promise<{ ok: boolean; remaining_today: number }> {
  return req<{ ok: boolean; remaining_today: number }>('/me/referral/invite', {
    method: 'POST',
    body: JSON.stringify({ email }),
  })
}

export async function login(loginId: string, password: string): Promise<ServerUser> {
  const data = await req<{ user: ServerUser; token: string }>('/login', {
    method: 'POST',
    body: JSON.stringify({ login: loginId, password }),
  })
  setToken(data.token)
  return data.user
}

// Sifremi unuttum -> sifirlama linki gonder
export async function forgotPassword(email: string): Promise<void> {
  await req('/forgot-password', { method: 'POST', body: JSON.stringify({ email }) })
}

// E-posta dogrulama: tekrar gonder (6 haneli kod + link e-postaya gider)
export async function resendVerification(): Promise<void> {
  await req('/email/resend', { method: 'POST' })
}

// E-posta kodu dogrula -> basarida guncel kullaniciyi (email_verified_at dolu) dondurur.
export async function verifyEmailCode(code: string): Promise<ServerUser> {
  const data = await req<{ user: ServerUser }>('/email/verify-code', {
    method: 'POST',
    body: JSON.stringify({ code }),
  })
  return data.user
}

// Telefon OTP: kayitli numaraya 6 haneli kod gonder (SMS). Kod yanitta DONMEZ.
export async function sendPhoneOtp(): Promise<void> {
  await req('/phone/send-otp', { method: 'POST' })
}

// Telefon OTP dogrula -> basarida guncel kullaniciyi (phone_verified_at dolu) dondurur.
export async function verifyPhoneOtp(code: string): Promise<ServerUser> {
  const data = await req<{ user: ServerUser }>('/phone/verify-otp', {
    method: 'POST',
    body: JSON.stringify({ code }),
  })
  return data.user
}

// Sifreyi sifirla (link'teki token + yeni sifre)
export async function resetPassword(
  email: string,
  token: string,
  password: string,
): Promise<void> {
  await req('/reset-password', {
    method: 'POST',
    body: JSON.stringify({ email, token, password }),
  })
}

// ZAMAN ASIMI ZORUNLU: ciplak /me (acilis auth + yeniden-baglanma) timeoutsuz calisirsa,
// sunucu TCP'yi KABUL edip hic cevap vermedigi anda (uyku/aglar-arasi gecis sonrasi yari-acik
// baglanti; uzun omurlu PWA'da sik) fetch SURESIZ asili kalir -> meWithRetry sonsuza bekler ->
// finish() hic cagrilmaz -> authChecked=false -> "Yükleniyor…"da ebediyen takilma. Abort ->
// gecici ApiError (nonJson) -> meWithRetry yeniden dener, bitince firlar -> app acilir (token
// korunur; baglanti gelince reconnect effect oturumu geri yukler).
export async function me(timeoutMs = 10_000): Promise<ServerUser> {
  const data = await req<{ user: ServerUser }>('/me', {}, timeoutMs)
  return data.user
}

// RevenueCat (Android Play Billing) Premium senkronu: app satın alma sonrası + açılışta çağrılır.
// Sunucu RC REST'ten abone durumunu OTORİTER okur, premium'u uygular. Döner: güncel plan durumu.
export async function syncRevenueCat(): Promise<{ ok: boolean; premium: boolean; plan: string; plan_until: string | null }> {
  return req('/iap/revenuecat/sync', { method: 'POST' })
}

// Tüketilir coin paketi satın alma sonrası: sunucu RC REST non_subscriptions'tan OTORİTER okur,
// henüz kredilendirilmemiş satın almaları cüzdana ekler (idempotent). Döner: eklenen coin + bakiye.
export async function syncRevenueCatCoins(): Promise<{ ok: boolean; granted: number; coins: number }> {
  return req('/iap/revenuecat/coins', { method: 'POST' })
}

// Acilista oturumu coz: gecici hatada (ag kopuk, 5xx) kisa geri-cekilmeyle tekrar dene
// (1s, 2s, 4s). 401 (gecersiz token) aninda firlar; deneme bitince son hata firlar.
export async function meWithRetry(isCancelled: () => boolean, tries = 4): Promise<ServerUser> {
  for (let i = 0; ; i++) {
    try {
      return await me()
    } catch (e) {
      if (isAuthRejected(e) || i >= tries - 1 || isCancelled()) throw e
      await new Promise((r) => setTimeout(r, 1000 * 2 ** i))
    }
  }
}

export interface MyStats {
  user: ServerUser
  rank: number
  total: number
  // YENI rutbe sistemi (rating + PR + EP) icin: guncel pencere-PR (son 400 EP, dusuk=iyi; null=veri yok)
  // ve toplam tecrube (EP). Rutbeler sayfasi "sartlar + kendi durumun" bunlari gosterir.
  rankWindowPr?: number | null
  rankEp?: number
}

export async function myStats(): Promise<MyStats> {
  const data = await req<{
    user: ServerUser
    rank: number
    total_players: number
    rank_window_pr?: number | null
    rank_ep?: number
  }>('/me')
  return {
    user: data.user,
    rank: data.rank,
    total: data.total_players,
    rankWindowPr: data.rank_window_pr ?? null,
    rankEp: data.rank_ep ?? 0,
  }
}

// "Şikayetlerim": oyuncunun gönderdiği küfür şikayetleri + yönetim sonucu (durum).
export interface MyChatReport {
  id: number
  reported_name: string | null
  room_code: string
  messages: { slot: string; name: string; text: string }[]
  status: 'new' | 'in_progress' | 'resolved'
  created_at: string | null
}
export async function myChatReports(): Promise<MyChatReport[]> {
  const data = await req<{ reports: MyChatReport[] }>('/me/chat-reports')
  return data.reports ?? []
}

export async function updateProfile(input: Profile): Promise<ServerUser> {
  const data = await req<{ user: ServerUser }>('/profile', {
    method: 'PUT',
    body: JSON.stringify({
      first_name: input.firstName,
      last_name: input.lastName,
      country: input.country,
      province: input.province ?? null,
      avatar: input.avatar ?? null,
      birth_date: input.birthDate || null,
      nickname: input.nickname,
      email: input.email,
      phone: input.phone || null,
    }),
  })
  return data.user
}

export async function logout(): Promise<void> {
  try {
    await req('/logout', { method: 'POST' })
  } catch {
    /* yoksay */
  }
  setToken(null)
  // A-30: paylaşılan cihazda bir sonraki kullanıcıya hesap verisi kalmasın (sepet, bekleyen
  // rapor/settle, oyun kaydı kuyruğu — açılışta YENİ kullanıcının token'ıyla yeniden denenirdi).
  // Misafir oda token'ı (tavla.playerToken) bilinçli korunur (misafir oyunu oturumdan bağımsız).
  for (const k of ['cart', 'tavla.pendingReport', 'tavla.pendingSettle', GAMELOG_QUEUE_KEY]) {
    try {
      localStorage.removeItem(k)
    } catch {
      /* depolama yok */
    }
  }
}

// Profili sifirla (temiz baslangic): maclar/PR/istatistik/basarim silinir, rating baslangica doner.
// Hesap/jeton/odeme/kostum KORUNUR. Guncel kullaniciyi doner.
export async function resetProfile(): Promise<ServerUser> {
  const data = await req<{ user: ServerUser }>('/account/reset', { method: 'POST' })
  return data.user
}

// Hesabi kalici olarak sil
export async function deleteAccount(): Promise<void> {
  try {
    await req('/account', { method: 'DELETE' })
  } finally {
    setToken(null)
  }
}

export async function nicknameAvailable(
  nickname: string,
): Promise<{ available: boolean; reason?: 'taken' | 'blocked' | 'invalid' }> {
  const data = await req<{ available: boolean; reason?: 'taken' | 'blocked' | 'invalid' }>(
    `/nickname-available?nickname=${encodeURIComponent(nickname)}`,
  )
  return { available: data.available, reason: data.reason }
}

export interface LeaderRow {
  rank: number
  id?: number
  name: string
  avatar?: string | null
  frame?: string | null
  country?: string | null
  rating: number
  rank_key?: string | null // efektif rütbe (yeni sistem AÇIKken)
  career_pr?: number | null // Ünvan sekmesi: PR sütunu (null=veri yok -> '–')
  coins?: number
  wxp?: number
  wins: number
  losses: number
  games: number
  premium?: boolean // süresi geçerli ücretli plan -> avatar üstünde taç
  is_admin?: boolean // yönetici -> isim yanında kırmızı kalkan rozeti
  is_support?: boolean // destek -> isim yanında krem kalkan rozeti
  status?: PresenceStatus // isim yani nokta: busy -> kirmizi, offline -> gri
}

export interface ShopState {
  catalog: Record<string, number>
  unlocks: string[]
  avatar_frame: string | null
  checker: string | null
  coins: number
}
export async function getShop(): Promise<ShopState> {
  return req('/shop')
}
export async function buyItem(id: string): Promise<{ unlocks: string[]; coins: number }> {
  return req('/shop/buy', { method: 'POST', body: JSON.stringify({ id }) })
}
export async function selectFrame(id: string | null): Promise<{ avatar_frame: string | null }> {
  return req('/shop/frame', { method: 'POST', body: JSON.stringify({ id: id ?? 'none' }) })
}
export async function selectChecker(id: string | null): Promise<{ checker: string | null }> {
  return req('/shop/checker', { method: 'POST', body: JSON.stringify({ id: id ?? 'none' }) })
}

// Cihazdan-bağımsız tercihleri (tahta/tema/ses/dil...) sunucuya yansıt (merge). Best-effort:
// kozmetik senkron, hata UX'i bozmasın. Yalnız giriş yapılmışsa çağrılır (prefs.ts gate'ler).
export async function savePrefs(prefs: Record<string, string>): Promise<void> {
  try {
    await req('/me/prefs', { method: 'POST', body: JSON.stringify({ prefs }) })
  } catch {
    /* best-effort kozmetik sync */
  }
}

export async function leaderboard(limit = 100, by: 'rating' | 'coins' | 'wxp' = 'rating'): Promise<LeaderRow[]> {
  const data = await req<{ players: LeaderRow[] }>(`/leaderboard?limit=${limit}&by=${by}`)
  return data.players
}

// Ünvan Sıralaması: efektif rütbeye göre (GM > Advanced > ...). Satır: ünvan+puan+WXP+PR.
export async function rankLeaderboard(limit = 100): Promise<LeaderRow[]> {
  const data = await req<{ players: LeaderRow[] }>(`/leaderboard/rank?limit=${limit}`)
  return data.players
}

// PR Sıralaması (Career PR): havuzlanmis PR (dusuk=iyi) + analiz edilmis maç/karar.
export interface PrLeaderRow {
  rank: number
  id?: number
  name: string
  avatar?: string | null
  frame?: string | null
  country?: string | null
  rating?: number // isim altindaki rutbe icin (site geneli rutbe = rating)
  rank_key?: string | null // efektif rütbe (yeni sistem AÇIKken; yoksa rating'e düşer)
  career_pr: number // TAM hassasiyet (UI 2 ondalik gosterir)
  matches: number
  decisions: number
  premium?: boolean
  is_admin?: boolean // yönetici -> isim yanında kırmızı kalkan rozeti
  is_support?: boolean // destek -> isim yanında krem kalkan rozeti
  status?: PresenceStatus // isim yani nokta: busy -> kirmizi, offline -> gri
}
export async function prLeaderboard(limit = 10): Promise<{ players: PrLeaderRow[]; minMatches: number; minDecisions: number }> {
  const d = await req<{ players: PrLeaderRow[]; min_matches: number; min_decisions: number }>(`/leaderboard/pr?limit=${limit}`)
  return { players: d.players, minMatches: d.min_matches, minDecisions: d.min_decisions }
}

// Bireysel Düello sıralaması: bireysel galibiyet + takım (üyelerin toplam düello galibiyeti).
export interface DuelIndividualRow {
  user_id: number
  nickname: string
  avatar?: string | null
  rating: number
  wins: number
}
export interface DuelTeamRow {
  team_id: number
  name: string
  tag: string
  logo?: string | null
  color1: string
  color2: string
  member_count?: number
  wins: number
}
export async function duelLeaderboard(limit = 100): Promise<{ individual: DuelIndividualRow[]; teams: DuelTeamRow[] }> {
  return req<{ individual: DuelIndividualRow[]; teams: DuelTeamRow[] }>(`/duels/leaderboard?limit=${limit}`)
}

// Liderlik araması (ilk 100'de olmayanlar kendini bulur): isme göre eşleşen oyuncular + GERÇEK sırası.
// Dönen satır by'a göre LeaderRow (rating/coins/wxp) veya PrLeaderRow (pr) — çağıran bildiği için cast eder.
export async function searchLeaderboard(q: string, by: 'rating' | 'coins' | 'wxp' | 'pr'): Promise<(LeaderRow | PrLeaderRow)[]> {
  const d = await req<{ players: (LeaderRow | PrLeaderRow)[] }>(`/leaderboard/search?q=${encodeURIComponent(q)}&by=${by}`)
  return d.players
}

// Site geneli top-3 rozet haritası: PR sıralamasında ilk 3 (madalya) + Rating sıralamasında
// ilk 3 (kupa). İsimlerin yanındaki TopRankBadge bunu okur. {id, rank(1..3)}.
export interface TopRankEntry {
  id: number
  rank: number
}
export interface TopRanks {
  pr: TopRankEntry[]
  rating: TopRankEntry[]
}
export async function topRanks(): Promise<TopRanks> {
  return req<TopRanks>('/top-ranks')
}

// Site geneli rol haritası: yönetici + destek kullanıcı id'leri (isim yanı kalkan).
export interface Roles {
  admins: number[]
  support: number[]
}
export async function roles(): Promise<Roles> {
  return req<Roles>('/roles')
}

// Site geneli online durum noktası: çevrimiçi (son 70sn görülmüş, 'offline' değil) kullanıcı id'leri.
export async function onlineIds(): Promise<number[]> {
  const d = await req<{ ids: number[] }>('/online-ids')
  return d.ids ?? []
}

// id -> efektif rütbe anahtarı (div.*). Yeni sistem AÇIKken dolu; KAPALIyken boş (rozet rating'e düşer).
// PlayerIdentity (useRank) ekrandaki id'leri batch'ler -> tek istek.
export async function fetchRanks(ids: number[]): Promise<Record<number, string>> {
  if (!ids.length) return {}
  const d = await req<{ ranks: Record<string, string> }>(`/ranks?ids=${ids.join(',')}`)
  const out: Record<number, string> = {}
  for (const [k, v] of Object.entries(d.ranks ?? {})) out[Number(k)] = v
  return out
}

// ---- Sol menu yapilandirmasi (admin panelden: sira/ad/gorunurluk/grup) ----
export interface MenuOverride {
  key: string
  sort: number
  visible: boolean
  group?: string | null // admin grup atamasi (null/undefined -> pages.ts varsayilani)
  labels: Record<string, string> // dil kodu -> ozel ad (bos ise i18n kullanilir)
  title?: Record<string, string> // opsiyonel SAYFA basligi override'i (dil -> metin; bos -> i18n)
  sub?: Record<string, string> // opsiyonel SAYFA aciklamasi override'i (dil -> metin; bos -> i18n)
  custom?: boolean // admin-eklemeli özel öğe mi (pages.ts'te YOK -> href ile render)
  href?: string | null // özel öğe hedefi: '/rota' (SPA) veya 'https://...' (yeni sekme)
  icon?: string | null // admin-secili ikon (IconName); bos -> slug'tan turetilir
}
// Grup basligi override'i (admin "Menü Grupları"). labels bos -> i18n varsayilani (bilinen gruplar).
export interface MenuGroupCfg {
  key: string
  sort: number
  visible: boolean
  collapsed?: boolean // grup menude katli (kapali) mi baslar (varsayilan; kullanici override eder)
  labels: Record<string, string>
}
// Halka acik; hata olursa bos -> frontend pages.ts + i18n varsayilanlarina duser.
export async function getMenuConfig(): Promise<{ items: MenuOverride[]; groups: MenuGroupCfg[] }> {
  try {
    const d = await req<{ items: MenuOverride[]; groups?: MenuGroupCfg[] }>('/menu-config')
    return { items: d.items || [], groups: d.groups || [] }
  } catch {
    return { items: [], groups: [] }
  }
}

// Admin "Tavla/Avatar/Pul Tasarımı": grup/fiyat/satış ayarları + özel tahtalar. Hata -> null (önbellek kalır).
export async function getShopDesigns(): Promise<import('./shopDesigns').ShopDesigns | null> {
  try {
    const d = await req<import('./shopDesigns').ShopDesigns>('/board-designs')
    return { designs: Array.isArray(d.designs) ? d.designs : [], items: Array.isArray(d.items) ? d.items : [] }
  } catch {
    return null
  }
}

// Footer kolon override'i (admin "Footer Kolonları"): sira + gorunurluk + baslik (labels[lang]).
export interface FooterColumnCfg {
  key: string
  sort: number
  visible: boolean
  labels: Record<string, string> // dil kodu -> ozel baslik (bos ise i18n foot.* varsayilani)
}
// Footer kolon-ici link override'i (admin "Footer Baglantilari"): sira + gorunurluk + baslik.
export interface FooterLinkCfg {
  key: string // frontend footer oge key'i (pages.ts / App.tsx) ile birebir
  column: string
  sort: number
  visible: boolean
  labels: Record<string, string> // dil kodu -> ozel baslik (bos ise frontend varsayilani)
}
// Footer sponsor karuseli (admin "Sponsorlar"): logo + kisa ad (+opsiyonel link).
export interface SponsorCfg {
  name: string
  logo: string // uploads yolu (mediaSrc ile cozulur)
  link?: string | null
}
// Halka acik; hata/bos -> App.tsx sabit varsayilan footer sirasini kullanir.
export async function getFooterConfig(): Promise<{ columns: FooterColumnCfg[]; links: FooterLinkCfg[]; sponsors: SponsorCfg[] }> {
  try {
    const d = await req<{ columns?: FooterColumnCfg[]; links?: FooterLinkCfg[]; sponsors?: SponsorCfg[] }>('/footer-config')
    return { columns: d.columns || [], links: d.links || [], sponsors: d.sponsors || [] }
  } catch {
    return { columns: [], links: [], sponsors: [] }
  }
}

// Coin paketleri — panelden (Mağaza > Coin Paketleri) yönetilir; fiyat değişince site anında
// yansır. Erişilemezse statik COIN_PACKAGES'e düşer (dükkân yine açılır). id=slug, price TL.
export async function getCoinPackages(): Promise<CoinPackage[]> {
  try {
    const d = await req<{ packages?: CoinPackage[] }>('/shop/coin-packages')
    // BOŞ dizi = admin TÜM paketleri yayından kaldırdı -> boş göster (mağazadan gizle). Yalnız
    // yanıt bozuk (packages yok) ya da ağ hatasında statik COIN_PACKAGES'e düş (dükkân yine açılır).
    return d.packages ?? COIN_PACKAGES
  } catch {
    return COIN_PACKAGES
  }
}

// Premium yillik uyelik fiyati (TL) — admin panelden (Magaza > Coin ve Premium > Premium Fiyati)
// yonetilir. Satin alma fiyati sunucu-otoriter; bu uc yalniz GOSTERIM icin. Hata/bos ise null.
export async function getMembershipPrice(): Promise<number | null> {
  try {
    const d = await req<{ yearly_try?: number }>('/shop/membership-price')
    return typeof d.yearly_try === 'number' ? d.yearly_try : null
  } catch {
    return null
  }
}

// Google Etiketi (gtag.js) yapilandirmasi — admin panelden (Ayarlar > Site Ayarlari) yonetilir.
// enabled=false / id=null ise hicbir Google script'i yuklenmez (bkz analytics.ts).
export async function getSiteTags(): Promise<{ gtag: { enabled: boolean; id: string | null } }> {
  return req<{ gtag: { enabled: boolean; id: string | null } }>('/site-tags')
}

// Rutbe esikleri (admin: Ayarlar > Rating Ayar). Anahtarlar badges.ts DIVISIONS key'leri
// ('div.i3' vb.). divisions = rating ALT esigi (artan), prMax = PR UST esigi (azalan).
// Rookie prMax GELMEZ (sonsuz, JSON'da temsil edilemez). Hata/bos ise cagiran varsayilanda kalir.
export interface RankDivisionCfg {
  divisions: Record<string, number>
  prMax: Record<string, number>
  epMin: Record<string, number>
  announce: boolean // admin "rütbe sistemi yenilendi" duyuru bannerı açık mı
}
export async function getRankDivisions(): Promise<RankDivisionCfg> {
  const d = await req<{
    divisions?: Record<string, number>
    prMax?: Record<string, number>
    epMin?: Record<string, number>
    announce?: boolean
  }>('/rank-divisions')
  return {
    divisions: d.divisions || {},
    prMax: d.prMax || {},
    epMin: d.epMin || {},
    announce: !!d.announce,
  }
}

// ---- Kulupler & Lig ----
export interface ClubSummary {
  id: number
  name: string
  tag: string | null
  description: string | null
  members_count: number
  points: number
}
export interface ClubMemberRow {
  user_id: number
  nickname: string
  avatar?: string | null
  rating: number
  role: 'owner' | 'member'
  points: number
  wins: number
  losses: number
  premium?: boolean // ücretli plan -> PREMIUM
}
export interface ClubFull extends ClubSummary {
  owner_id: number
  table: ClubMemberRow[]
}
export async function listClubs(): Promise<ClubSummary[]> {
  const d = await req<{ clubs: ClubSummary[] }>('/clubs')
  return d.clubs
}
export async function getClub(id: number): Promise<ClubFull> {
  const d = await req<{ club: ClubFull }>(`/clubs/${id}`)
  return d.club
}
export async function myClub(): Promise<ClubFull | null> {
  const d = await req<{ club: ClubFull | null }>('/me/club')
  return d.club
}
export async function createClub(input: {
  name: string
  tag?: string
  description?: string
}): Promise<ClubFull> {
  const d = await req<{ club: ClubFull }>('/clubs', {
    method: 'POST',
    body: JSON.stringify(input),
  })
  return d.club
}
export async function joinClub(id: number): Promise<ClubFull> {
  const d = await req<{ club: ClubFull }>(`/clubs/${id}/join`, { method: 'POST' })
  return d.club
}
export async function leaveClub(): Promise<void> {
  await req('/clubs/leave', { method: 'POST' })
}

// Mac gecmisi (giris yapan kullanici)
export interface MyMatch {
  id: number
  has_log?: boolean
  won: boolean
  // Yalniz TAKMA AD (gizlilik: ad soyad API'den donmez).
  self_name?: string | null
  opponent_rating: number
  // Rakibin OTORİTER maç-sonu rating/delta; -(self delta) tahmini PR ×2 ödülünde yanlıştı.
  opponent_rating_after?: number | null
  opponent_delta?: number | null
  opponent_name?: string | null
  opponent_pr?: number | null
  rating_before: number
  rating_after: number
  delta: number
  // PR ×2 ödülü: >0 ise delta'nın yarısı bu bonustur (base Elo + eşit bonus). Rozet için.
  rating_bonus?: number | null
  match_length?: number | null
  pr?: number | null
  coins_after?: number | null
  // Tavlai Luck V1 — gnubg NATIVE MWC% (TEK şans kaynağı; istemci HAM luck kaldırıldı).
  luck_mwc?: number | null
  opponent_luck_mwc?: number | null
  // Maç Özeti: luck EQUITY (cost) + JOKER sayısı (per oyuncu)
  luck_emg?: number | null
  luck_jokers?: number | null
  opponent_luck_emg?: number | null
  opponent_luck_jokers?: number | null
  score_self?: number | null
  score_opp?: number | null
  // TEK-KAYNAK PR (otoriter=gnubg): self kendi satırından, rakip karşı satırdan (online) / pvb kolonu.
  // İstatistik/Maç Özeti bunlarla sonuç kartıyla AYNI tek doğru PR'ı gösterir.
  gnubg_pr?: number | null
  gnubg_checker_pr?: number | null
  gnubg_cube_pr?: number | null
  opponent_gnubg_pr?: number | null
  opponent_gnubg_checker_pr?: number | null
  opponent_gnubg_cube_pr?: number | null
  classic?: boolean // Klasik Tavla maçı: "Klasik" rozeti + .mat indirme yok
  // ORTAK maç kodu (oda): iki oyuncuda da AYNI. Satır id'si (id) kişiye özel -> kullanıcıya bu gösterilir.
  room_code?: string | null
  created_at?: string | null
  engine?: 'motor' | 'gnubg' // Analizi üreten motor (Task 4). Yoksa/gnubg: mevcut görünüm.
}
// Sayfalama + filtre: offset/limit (30'ar yükle), q (rakip adı arama), from (tarih >= ISO)
export interface MyMatchesQuery {
  offset?: number
  limit?: number
  q?: string
  from?: string
  len?: number // maç tipi filtresi: 1/3/5/7… puanlık; 0 = jeton oyunu; undefined = tüm tipler
}
export async function myMatches(opts: MyMatchesQuery = {}): Promise<MyMatch[]> {
  const p = new URLSearchParams()
  if (opts.offset) p.set('offset', String(opts.offset))
  if (opts.limit) p.set('limit', String(opts.limit))
  if (opts.q && opts.q.trim()) p.set('q', opts.q.trim())
  if (opts.from) p.set('from', opts.from)
  if (opts.len != null) p.set('len', String(opts.len))
  const qs = p.toString()
  const data = await req<{ matches: MyMatch[] }>(`/me/matches${qs ? `?${qs}` : ''}`)
  return data.matches
}

// Maç tipi filtre seçenekleri: kullanıcının oynadığı distinct maç uzunlukları (0=jeton, 1/3/5/7…).
export async function myMatchLengths(): Promise<number[]> {
  const data = await req<{ lengths: number[] }>('/me/match-lengths')
  return Array.isArray(data.lengths) ? data.lengths : []
}

// Profil analizi (grafikler)
export interface ByLength {
  length: number
  games: number
  wins: number
  win_pct: number
  avg_pr: number | null
}
export interface Analytics {
  rating_history: number[]
  rating_dates?: string[] // rating_history ile hizali gun (YYYY-MM-DD)
  coins_history: number[]
  coins_dates?: string[] // coins_history ile hizali gun (YYYY-MM-DD)
  pr_history: number[] // OTORITER havuzlanmis gnubg_pr gecmisi (dusuk=iyi)
  pr_dates?: string[] // pr_history ile hizali gun (YYYY-MM-DD)
  luck_history: number[] // gnubg luck_mwc (MWC%) gecmisi (+ = sansli)
  luck_dates?: string[] // luck_history ile hizali gun (YYYY-MM-DD)
  by_length: ByLength[]
  wxp: number
  games: number
  wins: number
  losses: number
}
export async function myAnalytics(): Promise<Analytics> {
  return req<Analytics>('/me/analytics')
}

// 7 gunluk ucretsiz deneme baslat
export async function startTrial(plan: 'premium'): Promise<{ user: ServerUser }> {
  return req('/membership/trial', { method: 'POST', body: JSON.stringify({ plan }) })
}

// Otomatik yenilemeyi ac/kapat (kapaliysa plan_until'da biter, tekrar tahsilat olmaz)
export async function setAutoRenew(enabled: boolean): Promise<{ user: ServerUser }> {
  return req('/membership/auto-renew', { method: 'POST', body: JSON.stringify({ enabled }) })
}

// Ödeme yöntemi: kart (PayTR) veya havale/EFT (IBAN'a manuel gönderim).
export type PayMethod = 'card' | 'bank_transfer'

// Havale ödemesi dönüşü (kart URL'si YERİNE): IBAN + referans (açıklamaya yazılır).
// Ödeme 'pending' kalır; admin dekontu görüp panelden elle onaylar.
export interface BankTransferResult {
  bankTransfer: true
  reference: string // ödeme açıklamasına yazılacak sipariş no
  amount: number // kurus
  iban: string
  name: string
  bank: string
  note?: string
  coins?: number
}
// Kart ödemesi dönüşü: PayTR kaldırıldı -> uygulama-içi CardForm açılır. Sunucuda PENDING Payment
// oluşur (card=true); SPA formu amount ile gösterir. Online tahsilat yok (admin/ileride işler).
export interface CardCheckoutResult {
  card: true
  payment_id: number
  amount: number
  coins?: number
  discount?: number
  code?: string | null
  // Shopier aktifse: kullanıcıyı buraya yönlendir (hosted ödeme sayfası). Yoksa PENDING kart akışı.
  shopier?: boolean
  redirect?: string
}
export type CheckoutResult = CardCheckoutResult | BankTransferResult
export function isBankTransfer(r: CheckoutResult): r is BankTransferResult {
  return (r as BankTransferResult).bankTransfer === true
}
// Shopier hosted ödeme yönlendirmesi var mı? Varsa tarayıcı o URL'e gider (CardForm atlanır).
export function shopierRedirect(r: CheckoutResult): string | null {
  const url = (r as CardCheckoutResult).redirect
  return typeof url === 'string' && url ? url : null
}

// Shopier redirect URL'inden ödeme order_id'sini çıkar (/pay/shopier/<order>). Dönüş sonrası
// durum yoklamak için saklanır.
export function shopierOrderFromRedirect(url: string): string | null {
  const m = url.match(/\/pay\/shopier\/([^/?#]+)/)
  return m ? decodeURIComponent(m[1]) : null
}

// Shopier ödeme sonrası durum yoklama (buyer Shopier'den siteye DÖNMÜYOR -> SPA bunu pollar).
// paid olunca balance = kullanıcının güncel coin bakiyesi (yetkili). 404 -> {status:'unknown'}.
export async function paymentStatus(order: string): Promise<{ status: string; coins: number; balance?: number; kind?: string }> {
  return req(`/pay/status/${encodeURIComponent(order)}`)
}

// Havale/EFT bilgisi (halka açık). Kapalıysa {enabled:false}.
export interface BankInfo {
  enabled: boolean
  // Kart ödemesi Shopier hosted sayfasına mı gidiyor ('shopier') yoksa eski PENDING akışı mı ('manual').
  card_gateway?: 'shopier' | 'manual'
  iban?: string
  name?: string
  bank?: string
  note?: string
}
export async function getBankTransferInfo(): Promise<BankInfo> {
  const info = await req<BankInfo>('/pay/bank-transfer')
  // iOS App Store (2.5.19/3.1.1): uygulama-ici havale/EFT odeme yolu GOSTERILMEZ -> enabled=false'a
  // zorla (tum method picker'lari + havale ekranlari bankInfo?.enabled'e bagli, hepsi kapanir).
  // Kart akisi icin gereken card_gateway KORUNUR. Web/Android etkilenmez.
  return isIOSNativeApp() ? { ...info, enabled: false } : info
}

// Abonelik odemesi baslat. Kart: {url} doner. Havale: BankTransferResult doner.
export async function subscribe(
  plan: 'premium',
  period: 'yearly' = 'yearly', // yalnız yıllık üyelik (aylık kaldırıldı)
  method: PayMethod = 'card',
): Promise<CheckoutResult> {
  // iOS App Store: premium dijital mal web odemesi YOK -> yalniz Apple IAP.
  if (isIOSNativeApp()) throw new Error('Uyelik icin App Store satin alimini kullan.')
  return req('/subscribe', { method: 'POST', body: JSON.stringify({ plan, period, method }) })
}
// Sepetteki coin paketlerini satin al -> odeme kaydi olusur.
// Kart: submitUrl (uygulama-ici form) + url (yedek). Havale: IBAN + referans.
export async function buyCoins(
  items: { id: string; qty: number }[],
  code?: string | null,
  method: PayMethod = 'card',
): Promise<CheckoutResult> {
  // iOS App Store (3.1.1): dijital mal web odemesi YOK -> coin yalniz Apple IAP. Hard guard (UI gated olsa da).
  if (isIOSNativeApp()) throw new Error('Jeton satin almak icin App Store satin alimini kullan.')
  return req('/shop/coins', { method: 'POST', body: JSON.stringify({ items, code: code || undefined, method }) })
}

// "Üyeliğini Uzat" -> 1 yillik Premium uzatma satin al. Fiyat SUNUCUDA (config/paytr.renew).
// Kart: submitUrl -> uygulama-ici kart formu. Havale: IBAN + referans. amount: kurus.
export async function buyMembership(method: PayMethod = 'card'): Promise<CheckoutResult> {
  // iOS App Store (3.1.1): premium dijital mal web odemesi YOK -> yalniz Apple IAP paywall. Hard guard.
  if (isIOSNativeApp()) throw new Error('Uyelik icin App Store satin alimini kullan.')
  return req('/shop/membership', { method: 'POST', body: JSON.stringify({ method }) })
}

// Indirim kodu dogrula (odeme baslatmadan): sunucu sepet toplamindan indirimi hesaplar.
// Tutarlar KURUS (TL x100). Hatali kod -> req reject (mesaj gosterilir).
export interface PromoResult {
  code: string
  type: 'percent' | 'fixed'
  value: number
  discount: number // kurus
  subtotal: number // kurus
  final: number // kurus
}
export async function validatePromo(
  items: { id: string; qty: number }[],
  code: string,
): Promise<PromoResult> {
  return req('/shop/promo/validate', { method: 'POST', body: JSON.stringify({ items, code }) })
}

// ---- Fiziksel urun magazasi (Tavla, zar, kitap, zar kulesi vb.) ----
// Odeme tipi urun bazinda: coin (aninda) veya money (PayTR). Renk = gorsel varyant.
export interface ProductColor {
  name: string
  hex: string
}
export interface Product {
  id: number
  slug: string
  name: string
  category: string | null // kategori slug (gruplama)
  category_name?: string | null // kategori adı (panelden, gösterim)
  description?: string | null
  images: string[] // dosya adlari (disk 'uploads')
  colors: ProductColor[]
  payment_type: 'coin' | 'money' | 'both'
  coin_price: number | null
  money_price: number | null // kurus
  stock: number
}
export interface ShippingInput {
  ship_name: string
  ship_phone: string
  ship_address: string
  ship_city: string
  ship_postal?: string
  note?: string
}
export interface OrderInput extends ShippingInput {
  product_id: number
  qty: number
  color?: string | null
  payment_type: 'coin' | 'money'
  idempotency_key?: string
}
export interface ProductOrder {
  id: number
  product_name: string
  color?: string | null
  qty: number
  payment_type: 'coin' | 'money'
  coin_cost: number | null
  amount: number | null // kurus
  status: string
  status_label: string
  tracking?: string | null
  ship_name: string
  ship_city: string
  created_at?: string | null
}
// Coin siparis: {ok, kind:'coin', coins, order}. Money siparis: {ok, kind:'money', card, amount, order_id, payment_id}.
// Money'de (kart) uygulama-içi CardForm açılır (PayTR kaldırıldı); pending Payment oluşur.
export interface OrderResult {
  ok: boolean
  kind: 'coin' | 'money'
  coins?: number
  order?: ProductOrder
  card?: true
  amount?: number // kurus
  order_id?: number
  payment_id?: number
}
export async function getProducts(): Promise<Product[]> {
  const r = await req<{ products: Product[] }>('/products')
  return r.products
}
// Mağaza sekmesi adı (admin panelden); ürünü olmayan rezerve kategoriler (coin) dahil.
export interface ShopCategory {
  slug: string
  name: string
  image?: string | null // kapak görseli (ham yol; /uploads/ ile öneklenir)
}
// Katalog + TÜM yayın kategorileri (tek fetch). Coin sekmesi adı buradan alınır.
export async function getShopCatalog(): Promise<{ products: Product[]; categories: ShopCategory[] }> {
  const r = await req<{ products: Product[]; categories?: ShopCategory[] }>('/products')
  return { products: r.products, categories: r.categories ?? [] }
}
export async function orderProduct(input: OrderInput): Promise<OrderResult> {
  return req('/products/order', { method: 'POST', body: JSON.stringify(input) })
}
export async function getMyOrders(): Promise<ProductOrder[]> {
  const r = await req<{ orders: ProductOrder[] }>('/me/orders')
  return r.orders
}

// ---- Adres defteri (Adreslerim) ----
export interface Address {
  id: number
  type: 'shipping' | 'billing'
  title?: string | null
  name: string
  phone: string
  address: string
  city: string
  district?: string | null
  postal?: string | null
  is_default: boolean
  company?: string | null
  tax_office?: string | null
  tax_number?: string | null
}
export type AddressInput = Omit<Address, 'id' | 'is_default'> & { is_default?: boolean }

export async function getAddresses(): Promise<Address[]> {
  const r = await req<{ addresses: Address[] }>('/addresses')
  return r.addresses
}
export async function createAddress(input: AddressInput): Promise<Address> {
  const r = await req<{ address: Address }>('/addresses', { method: 'POST', body: JSON.stringify(input) })
  return r.address
}
export async function updateAddress(id: number, input: AddressInput): Promise<Address> {
  const r = await req<{ address: Address }>(`/addresses/${id}`, { method: 'PUT', body: JSON.stringify(input) })
  return r.address
}
export async function deleteAddress(id: number): Promise<void> {
  await req(`/addresses/${id}`, { method: 'DELETE' })
}

// ---- Ortak sepet: fiziksel ürün satırları ----
export interface CartProductLine {
  product_id: number
  qty: number
  color?: string | null
}
// Sepetteki COIN ödemeli ürünler -> anında sipariş (çok-ürün, atomik).
export async function cartCoinOrder(
  items: CartProductLine[],
  shippingAddressId: number,
  billingAddressId?: number | null,
  note?: string,
  idempotencyKey?: string,
): Promise<{ ok: boolean; coins: number; orders: ProductOrder[] }> {
  return req('/products/cart/coin', {
    method: 'POST',
    body: JSON.stringify({
      items,
      shipping_address_id: shippingAddressId,
      billing_address_id: billingAddressId ?? null,
      note: note || undefined,
      idempotency_key: idempotencyKey,
    }),
  })
}
// Sepetin PARA kısmı (coin paketleri + para-ürünleri) -> tek PayTR ödemesi.
export async function cartCheckout(input: {
  coin_items?: { id: string; qty: number }[]
  products?: CartProductLine[]
  shipping_address_id?: number | null
  billing_address_id?: number | null
  note?: string
  code?: string | null
  method?: PayMethod
}): Promise<CheckoutResult> {
  // iOS App Store: uygulama-ici web odemesi (kart/havale) YOK. Coin paketi Apple IAP'ten; para-urun
  // uygulama icinde satilmaz. Hard guard (UI gated olsa da transaction'i garanti kapatir).
  if (isIOSNativeApp()) throw new Error('Uygulama icinde odeme yapilamiyor. App Store satin alimini kullan.')
  return req('/shop/cart-checkout', { method: 'POST', body: JSON.stringify(input) })
}

// Herkese acik oyuncu profili
export interface PublicProfile {
  id: number
  name: string
  avatar?: string | null
  frame?: string | null
  country?: string | null
  rating: number
  coins: number
  wins: number
  losses: number
  games: number
  tournaments_won?: number // kazanilan online turnuva sayisi (user_stats)
  rank: number
  rank_key?: string | null // efektif rütbe (yeni sistem AÇIKken div.*; yoksa rating'e düşer)
  career_pr?: number | null // Career PR (dusuk=iyi); null/0 maç = veri yok
  career_pr_matches?: number // PR'a sayilan (analiz edilmis) maç sayisi
  career_pr_decisions?: number
  form: boolean[] // en yeni once, true=galibiyet
  badges?: string[]
  featured?: FeaturedBadge[] // oyuncunun ÖNE ÇIKARDIĞI (seçtiği) başarımlar (max 3); seçmediyse boş
  online?: boolean // cevrimici mi (last_seen son 2 dk)
  status?: PresenceStatus // cevrimiciyse gercek durum (busy -> "Oyun Kabul Etmiyor" kirmizi); yoksa 'offline'
  premium?: boolean // süresi geçerli ücretli plan -> avatar üstünde taç
  is_admin?: boolean // yönetici -> isim yanında kırmızı kalkan + "Hata Bildir" düğmesi
  is_support?: boolean // destek -> isim yanında krem kalkan + "Hata Bildir" düğmesi
  is_friend?: boolean // bakan kişiyle ZATEN arkadaş mı -> "Arkadaş ol" gizlenir (site geneli)
  viewer_is_admin?: boolean // BAKAN yönetici mi (başkasının profili) -> moderasyon bloğu her yolda çıkar
  muted_until?: string | null // YALNIZ yönetici görür: aktif konuşma yasağı bitişi (ISO) veya null
  admin_note?: string | null // YALNIZ yönetici görür: bu kullanıcıya yazılmış admin notu (yoksa null)
  admin_note_by_name?: string | null // YALNIZ yönetici: notu son yazan yöneticinin takma adı
  admin_note_at?: string | null // YALNIZ yönetici: notun son yazılma zamanı (ISO)
}
export async function userProfile(id: number): Promise<PublicProfile> {
  return req<PublicProfile>(`/users/${id}/profile`)
}


export async function claimDaily(): Promise<{ claimed: boolean; reward?: number; coins: number }> {
  return req('/shop/daily', { method: 'POST' })
}

export interface Friend {
  id: number
  name: string
  avatar?: string | null
  frame?: string | null
  country?: string | null
  rating: number
  online?: boolean
  premium?: boolean // süresi geçerli ücretli plan -> avatar üstünde taç
}

export async function getFriends(): Promise<{ friends: Friend[]; incoming: Friend[] }> {
  return req('/friends')
}

export interface GameInvite {
  id: number
  code: string
  from: string
  avatar?: string | null
  rating?: number | null // davet edenin rating'i (sayı + rütbe gösterilir)
  target: number // 1 = Tek Oyun; >1 = Maç uzunluğu (puan)
  timeControl?: string | null // casual | normal | speed
  unrated?: boolean // puansiz arkadas maci (rating yok, PR genel siralamaya girmez)
  classic?: boolean // Klasik Tavla daveti (kup yok + mars=2) -> davetli kartinda rozet
  duel?: boolean // DÜELLO daveti -> banner'da kılıç ikonu + "düelloya çağırıyor" etiketi
  fromUserId?: number // davet edenin kullanıcı id'si (takım etiketi/amblem için useTeamTag)
  // Davetli bu macta kazanirsa/kaybederse rating degisimi (sunucu Elo'su). null = mac puansiz.
  ratingPreview?: { win: number; loss: number } | null
  // Coin POT (0/undefined = bahissiz -> gosterilmez). settle/live-matches ile AYNI derivasyon:
  // yuzde-bahiste iki tarafin floor(bakiye*bet_pct/100) degerinin MIN'i; sabit oyunda stake. Kabul
  // aninda ayni formulle kesinlesir (canli bakiyeden -> aradaki pencerede bakiye degisirse ufak sapar).
  pot?: number
}
export interface TournNotice {
  tid: number
  tname: string
  match: string
  oppId: number
  oppName: string
  /** Tur (0 = ilk tur -> kura animasyonu) ve toplam tur sayisi (son = final). */
  round?: number
  rounds?: number
}
export interface AppNotification {
  id: number
  title: string
  body?: string | null
  icon?: string | null
  action?: string | null // eyleme donuk bildirim (or. 'friend_request' -> "Kabul Et" butonu)
  actor_id?: number | null // eylemin ilgili oldugu kullanici (or. istegi gonderen)
  read: boolean
  created_at?: string | null
}
export async function ping(): Promise<{
  invites: GameInvite[]
  tournament_matches: TournNotice[]
  tourn_waiting?: { tid: number; tname: string }[]
  reward_ready: boolean
  reward_seconds?: number
  reward_coins?: number
  coins: number
  notifications?: AppNotification[]
  unread?: number
  dm_unread?: number
  status?: PresenceStatus // kendi durumu (durum secici senkron)
}> {
  return req('/ping', { method: 'POST' })
}
// Bildirimleri okundu isaretle (id verilmezse hepsi)
export async function markNotificationsRead(ids?: number[]): Promise<void> {
  await req('/notifications/read', {
    method: 'POST',
    body: JSON.stringify(ids ? { ids } : {}),
  })
}
// Bildirimleri sil (ids verilirse tek/seçili; verilmezse hepsi). Profil ekranından.
export async function deleteNotifications(ids?: number[]): Promise<void> {
  await req('/notifications/delete', {
    method: 'POST',
    body: JSON.stringify(ids ? { ids } : {}),
  })
}
export async function inviteFriend(
  userId: number,
  opts?: { target?: number; timeControl?: string; unrated?: boolean; classic?: boolean; betPct?: number; duel?: boolean },
): Promise<{ code: string; ratingPreview?: { win: number; loss: number } | null }> {
  // Düello: potsuz + puansız -> bet_pct GÖNDERME (backend 0'a zorlar), duel:true işaretle.
  const body = opts?.duel
    ? { target: opts?.target ?? 1, time_control: opts?.timeControl ?? null, duel: true }
    : { target: opts?.target ?? 1, time_control: opts?.timeControl ?? null, unrated: !!opts?.unrated, classic: !!opts?.classic, bet_pct: opts?.betPct ?? 10 }
  return req(`/friends/${userId}/invite`, { method: 'POST', body: JSON.stringify(body) })
}
// Bireysel Düello daveti: çevrimiçi oyuncuyu 1/3/5 puanlık puansız düelloya çağır (coin/bahis yok).
export async function inviteDuel(userId: number, points: 1 | 3 | 5): Promise<{ code: string }> {
  return inviteFriend(userId, { target: points, duel: true }) as Promise<{ code: string }>
}
export async function respondInvite(
  id: number,
  accept: boolean,
): Promise<{ code: string | null; target: number; timeControl?: string | null; classic?: boolean; bet_pct?: number }> {
  return req(`/invites/${id}/respond`, { method: 'POST', body: JSON.stringify({ accept }) })
}
// Davet EDEN daveti iptal eder (bekleme ekraninda "Oyunu Iptal Et"): oda koduna ait KENDI
// bekleyen davetini sil -> alicinin daveti banner'i sonraki /ping poll'unda kalkar.
export async function cancelInvite(code: string): Promise<void> {
  await req('/invites/cancel', { method: 'POST', body: JSON.stringify({ code }) })
}

export async function requestFriend(nickname: string): Promise<{ status: string }> {
  return req('/friends/request', { method: 'POST', body: JSON.stringify({ nickname }) })
}

// Id ile arkadaslik istegi (cevrimici oyuncu paneli gibi nickname olmayan yerler)
export async function requestFriendById(userId: number): Promise<{ status: string }> {
  return req('/friends/request', { method: 'POST', body: JSON.stringify({ user_id: userId }) })
}

export async function acceptFriend(userId: number): Promise<void> {
  await req(`/friends/${userId}/accept`, { method: 'POST' })
}

export async function removeFriend(userId: number): Promise<void> {
  await req(`/friends/${userId}`, { method: 'DELETE' })
}

// ---- Ozel mesajlasma (DM) ----
export interface ChatUser {
  id: number
  name: string
  avatar?: string | null
  frame?: string | null
  country?: string | null
  rating: number
  online?: boolean
  premium?: boolean // süresi geçerli ücretli plan -> PREMIUM
  system?: boolean // Tavla TV Yönetim (resmi hesap) -> engellenemez, Engelle butonu gizlenir
}
export interface ChatMessage {
  id: number
  body: string
  image?: string | null // base64 data-URL gorsel (opsiyonel; metinle birlikte veya tek basina)
  mine: boolean
  read?: boolean // gonderdigim mesaj karsi tarafca okundu mu (mavi cift tik)
  edited?: boolean // mesaj duzenlendi mi ("(duzenlendi)" rozeti)
  created_at?: string | null
}
export interface ChatThread {
  user: ChatUser
  last: { body: string; has_image?: boolean; mine: boolean; read?: boolean; created_at?: string | null } | null
  unread: number
  request?: boolean // BENIM onayimi bekleyen gelen mesaj istegi (arkadas degiliz)
  blocked?: boolean // ben bu kullaniciyi blokladim mi (kebab: "Blok kaldir")
}

// Gelen kutusu: mesajlasilan kisiler + son mesaj + okunmamis sayisi + istek bayragi.
// requestCount: onayimi bekleyen gelen istek sayisi (İstekler sekmesi rozeti).
export async function getThreads(): Promise<{ threads: ChatThread[]; requestCount?: number }> {
  return req('/messages')
}
// Bir kisiyle konusma (gelenler okundu isaretlenir). typing: karsi taraf bana yaziyor mu.
// request: bu konusma benim onayimi bekleyen bir istek mi (banner icin).
export async function getThread(
  userId: number,
): Promise<{ user: ChatUser; messages: ChatMessage[]; typing?: boolean; request?: boolean; blocked?: boolean }> {
  return req(`/messages/${userId}`)
}
// Kebab menüsü: sohbeti SİL (kullanıcıya özel gizleme — karşı taraf etkilenmez), blokla / blok kaldır.
export async function deleteConversation(userId: number): Promise<void> {
  await req(`/messages/${userId}`, { method: 'DELETE' })
}
export async function blockUser(userId: number): Promise<void> {
  await req(`/messages/${userId}/block`, { method: 'POST' })
}
// Özel mesajlaşmayı (tüm yazışma) yönetime şikayet et. Metin sunucudan çekilir (istemci göndermez).
export async function reportConversation(userId: number): Promise<{ ok: boolean; duplicate?: boolean }> {
  return await req(`/messages/${userId}/report`, { method: 'POST' })
}
export async function unblockUser(userId: number): Promise<void> {
  await req(`/messages/${userId}/block`, { method: 'DELETE' })
}
// Gelen mesaj istegini kabul et (konusma normal gelen kutusuna gecer)
export async function acceptRequest(userId: number): Promise<void> {
  await req(`/messages/${userId}/accept`, { method: 'POST' })
}
// Gelen mesaj istegini reddet (konusma kalkar; karsi taraf tekrar yazamaz)
export async function declineRequest(userId: number): Promise<void> {
  await req(`/messages/${userId}/decline`, { method: 'POST' })
}
// "Yaziyor…" nabzi (yazarken periyodik gonderilir; fire-and-forget)
export async function sendTyping(userId: number): Promise<void> {
  await req(`/messages/${userId}/typing`, { method: 'POST' })
}
// Arkadasa mesaj gonder (opsiyonel base64 gorsel; metin bos olabilir ama en az biri gerekli)
export async function sendMessage(
  userId: number,
  body: string,
  image?: string | null,
): Promise<{ message: ChatMessage; warning?: ChatWarning | null }> {
  return req(`/messages/${userId}`, { method: 'POST', body: JSON.stringify({ body, image: image ?? null }) })
}
// Yonetici: bir DM mesajini kalici sil (backend is_admin denetler)
export async function deleteMessage(userId: number, messageId: number): Promise<void> {
  await req(`/messages/${userId}/${messageId}`, { method: 'DELETE' })
}
// Kendi mesajini duzenle (yalniz gonderenin, gonderiminden 5 dk icinde; backend sahiplik+sure denetler)
export async function editMessage(
  userId: number,
  messageId: number,
  body: string,
): Promise<{ message: ChatMessage; warning?: ChatWarning | null }> {
  return req(`/messages/${userId}/${messageId}`, { method: 'PATCH', body: JSON.stringify({ body }) })
}
// Toplam okunmamis mesaj sayisi (rozet tazeleme)
export async function messagesUnread(): Promise<{ unread: number }> {
  return req('/messages/unread')
}

// ---- Turnuvalar ----
export interface TPlayer {
  id: number
  name: string
  rating: number
  avatar?: string | null
  premium?: boolean // kayıt anındaki premium (snapshot) -> PREMIUM
}
export interface TMatch {
  key: string
  p1: TPlayer | null
  p2: TPlayer | null
  winner: number | null
  /** Bu macin uzunlugu (puan); oda ilk kez alininca sunucu yazar. */
  target?: number
  /** Mac odasinin kodu; bir oyuncu "Oyna"ya ilk bastiginda sunucu yazar (izleme icin). */
  room?: string | null
  /** Bu macin suresi (dk, oyuncu basina); oda alininca sunucu yazar. */
  minutes?: number | null
  /** Biten macin skoru (bracket oyuncu sirasiyla) veya hukmen (rakip gelmedi) veya cift maglubiyet. */
  score?: { p1?: number; p2?: number; walkover?: boolean; double_loss?: boolean } | null
  /** Swiss yonetici sonuc duzeltme: cift maglubiyet (iki taraf da gelmedi) -> galipsiz ama cozulu hucre. */
  double_loss?: boolean
  /** ÜÇÜNCÜLÜK MAÇI: son turda (index 1) iki yarı final kaybedeninin oynadığı maç. */
  third_place?: boolean
  /** FINAL için açılış zamanı (ISO): 3.'lük maçı bitince +1dk. Bundan önce final oynanamaz (gate). */
  opens_at?: string | null
}
/** 3 Haklı Swiss canlı sıralama satırı (backend SwissEngine::liveStandings). */
export interface SwissStanding {
  id: number
  name: string
  status: 'active' | 'eliminated' | 'withdrawn' | 'dq'
  losses: number
  wins: number // ilerleme galibiyeti (bay + hükmen dahil)
  realWins: number // gerçekten oynanıp kazanılan
  played: number // gerçek oynanan maç (= realWins + gerçek mağlubiyet)
  byes: number
  averaj: number // puan averajı: gerçek maçlarda alınan − verilen
  lives: number // kalan hak = max(0, livesCap - losses)
}

/** 3 Haklı Swiss canlı durumu (yalnız type='swiss_triple' turnuvalarda dolu). */
export interface SwissState {
  round: number
  active: number
  total: number
  standings: SwissStanding[]
  final?: { id: number; name: string; rank: number | null; status: string; losses: number; wins: number; realWins: number; played: number; byes: number; averaj: number; lives: number }[] | null
  note?: string | null // 'no_champion' vb.
  config?: { match_length: number; final_length: number | null; round_minutes: number | null; final_minutes: number | null } | null
  optimal_last?: boolean
  max_lives?: number
  schedule?: Record<string, string> // { "1": "2026-11-05 20:00:00", ... } tur başlangıç tarih/saatleri
  next_at?: string | null // sıradaki (henüz çekilmemiş) turun planlanan tarih/saati
  next_draw_at?: string | null // otomatik mod: "Kura Geri Sayımı" hedef zamanı (ISO8601)
  next_round?: number // sıradaki tur numarası
  awaiting_draw?: boolean // o anki tur bitti, sıradaki turun kurası yönetim tarafından çekilecek
}

/** Swiss motoru kullanan tipler: TavlaTV Swiss (online) + Dışarda Swiss (salon). */
export type TournamentType = 'bracket' | 'swiss_triple' | 'swiss_outdoor'
export const isSwissType = (t?: string | null): boolean => t === 'swiss_triple' || t === 'swiss_outdoor'
/** Dışarda (salon) Swiss mi? Online oynanmaz; maçlar salonda oynanıp organizatör/admin sonuç girer. Backend Tournament::isOutdoorType aynası. */
export const isOutdoorType = (t?: string | null): boolean => t === 'swiss_outdoor'

export interface Tournament {
  id: number
  name: string
  /** Turnuva tipi: eleme ağacı / TavlaTV Swiss / Dışarda Swiss (salon). */
  type?: TournamentType
  /** 3 Haklı Swiss hak sayısı (1/2/3). Liste rozetinde "{n} Haklı Swiss" için. */
  swiss_lives?: number
  /** 3 Haklı Swiss canlı durumu (yalnız type='swiss_triple'). */
  swiss?: SwissState | null
  /** Duzenlenme yeri / otel adi (fiziksel mekan). */
  venue?: string | null
  /** Turnuvayi duzenleyen kurum (panelden secilir). logo = ciplak yol, /uploads/ ile oneklenir. */
  organizer?: { id: number; name: string; logo?: string | null } | null
  /** Turnuvaya özel logo (düzenleyen kurumdan bağımsız); çıplak yol, /uploads/ ile öneklenir. */
  logo?: string | null
  size: number
  status: 'open' | 'running' | 'finished'
  count: number
  /** Giris yapan uye bu turnuvaya kayitli mi (ana sayfa Katil/Iptal butonu). Ozet uctan gelir. */
  joined?: boolean
  prize_coins?: number
  prize_desc?: string | null
  /** Siralamaya gore odul tablosu: index 0 = 1.lik. Turnuva bitince otomatik odenir. */
  prizes?: { coins: number; desc?: string | null }[]
  /** Yuzdeli odul havuzu: giris ucretleri −%10 komisyon, kalan pool_pcts (1./2./3.) ile dagitilir.
   *  Acikken prizes[0..2] havuz payini (o anki tahmin) ZATEN icerir. */
  pool_enabled?: boolean
  pool_pcts?: number[] | null
  pool_collected?: number
  entry_fee?: number
  entry_fee_try?: number // TL katilim ucreti (KURUS); >0 ise turnuva TL'li (kart/3D ile katilinir, coin yok)
  has_password?: boolean // true = sifreli turnuva; katilmak icin sifre gerekir (sifrenin kendisi sizdirilmaz)
  premium_only?: boolean // katilim: true = yalniz Premium, false = tum uyeler (misafir asla)
  rev?: string // canli guncelleme surumu (kayitta katilimcilar, basladiktan sonra yalniz mac sonuclari)
  /** Son katilim tarihi (ISO); turnuva tam bu anda otomatik baslar. */
  register_until?: string | null
  /** Otomatik baslama zamani (ISO) = register_until. Geri sayim bunu kullanir. */
  starts_at?: string | null
  /** Mac uzunluklari (puan). semi/final null -> normal tur uzunlugu (match_length). */
  match_length?: number
  semi_length?: number | null
  final_length?: number | null
  /** Mac sureleri (dk, oyuncu basina). semi/final null -> normal tur; hepsi null -> saat modu. */
  round_minutes?: number | null
  semi_minutes?: number | null
  final_minutes?: number | null
  players?: TPlayer[]
  bracket?: TMatch[][]
  champion_id?: number | null
  /** Biten turnuvanin sampiyonu — ozet listede (index) de gelir (ana sayfa Top List kolonu). */
  champion?: { id: number; name: string; avatar?: string | null; premium?: boolean } | null
  finished_at?: string | null // bitiş zamanı (status 'finished'); Top List "Turnuva Birincileri" en son biten sırası
  /** Lobi duyurulari (admin panelden; en yeni ustte). Yeni duyuruda istemci zil calar. */
  announcements?: { id: number; message: string; at: string | null }[]
  /** Son 90sn icinde aktif (online) oyuncu id'leri — bracket/katilimci online noktasi. */
  online_ids?: number[]
  /** Bitmis bracket maclarinin PR'lari: match_prs[ODA_KODU_BUYUK][userId] = PR. */
  match_prs?: Record<string, Record<string, number>>
}

export async function listTournaments(): Promise<Tournament[]> {
  const d = await req<{ tournaments: Tournament[] }>('/tournaments')
  return d.tournaments
}

// ---- Türkiye Online Tavla Ligi (bağımsız modül) -------------------------------
export interface LeagueUserBrief { id: number; nickname: string; name?: string; avatar?: string | null; rating: number }
export interface LeagueSeasonSummary {
  id: number; name: string; status: string; current_round: number; rounds_total: number
  champion?: LeagueUserBrief | null
}
export interface LeagueSeasonMeta extends LeagueSeasonSummary {
  league_match_length: number; knockout_match_length: number
  applications_open_at?: string | null; applications_close_at?: string | null
  prizes: Array<{ key: string; coins?: number; badge?: string; desc?: string }>
  min_players: number; max_players: number
  /** Lig duyurulari (admin lig sayfasindan; en yeni ustte). Turnuva ile ayni sekil; yeni duyuruda zil. */
  announcements?: { id: number; message: string; at: string | null }[]
}
export interface LeagueStandingRow {
  rank: number | null; user: LeagueUserBrief; points: number; wins: number; losses: number
  byes: number; opp_points: number; beaten_points: number; rating: number; status: string
}
export interface LeagueMatchRow {
  id: number; p1: LeagueUserBrief | null; p2: LeagueUserBrief | null; result: string
  winner_user_id: number | null; bye: boolean; mandatory_at?: string | null
  deadline_at?: string | null; start_at?: string | null; room_code?: string | null
}
export interface LeagueMyMatch extends LeagueMatchRow {
  phase: string; round: number; target: number
  appointment: { confirmed_at?: string | null; proposal?: { at: string; by: number } | null; history?: unknown[] } | null
  am_p1: boolean; ready_p1?: string | null; ready_p2?: string | null
}

export async function getLeague(): Promise<{ active: LeagueSeasonMeta | null; finished: LeagueSeasonSummary[]; rules: string }> {
  return req('/league')
}
export async function getLeagueSeason(id: number): Promise<{
  season: LeagueSeasonMeta
  standings: LeagueStandingRow[]
  fixtures: Array<{ round: number; matches: LeagueMatchRow[] }>
  bracket: Record<string, LeagueMatchRow[]>
  participants: { accepted: LeagueUserBrief[]; reserve: LeagueUserBrief[] }
}> {
  return req(`/league/${id}`)
}
export async function getLeagueMe(seasonId: number): Promise<{
  participation: { status: string; seed: number | null; reserve_order: number | null } | null
  next_match: LeagueMyMatch | null
}> {
  return req(`/league/${seasonId}/me`)
}
export async function applyToLeague(seasonId: number): Promise<{ ok: boolean }> {
  return req(`/league/${seasonId}/apply`, { method: 'POST' })
}
export async function proposeLeagueTime(matchId: number, at: string): Promise<{ ok: boolean }> {
  return req(`/league/match/${matchId}/propose`, { method: 'POST', body: JSON.stringify({ at }) })
}
export async function confirmLeagueTime(matchId: number): Promise<{ ok: boolean }> {
  return req(`/league/match/${matchId}/confirm`, { method: 'POST' })
}
export async function readyLeagueMatch(matchId: number): Promise<{ ok: boolean; room: string | null }> {
  return req(`/league/match/${matchId}/ready`, { method: 'POST' })
}
export async function leagueMatchRoom(matchId: number): Promise<{ code: string; target: number }> {
  return req(`/league/match/${matchId}/room`, { method: 'POST' })
}

// ---- Takımlar Ligi (turnuva/league'den bağımsız) ---------------------------
export interface TeamBrief {
  id: number; name: string; tag: string; logo?: string | null
  color1: string; color2: string; rating_avg: number; member_count: number; is_champion: boolean
  status?: string // 'active' | 'pending' (yönetim onayında) | 'closed'
}
export interface TeamUserBrief { id: number; nickname?: string; avatar?: string | null; rating?: number; tag?: string | null }
export interface TeamRankRow extends TeamBrief { rank: number }
export interface TeamRulesInfo {
  found_cost: number; min_rated: number; capacity: number; max_assistants: number
  min_rank_members: number; lineup_size: number; rename_cost: number; cooldown_hours: number
  points: { win: number; draw: number; loss: number }
}
export interface TeamMe {
  membership: { team: TeamBrief; role: string; premium_grace_until?: string | null } | null
  managed?: { team_id: number; applications: Array<{ id: number; user: TeamUserBrief }>; sent_invites?: Array<{ id: number; user: TeamUserBrief }> } | null
  transfer_offer?: number | null
  applications: Array<{ id: number; team: TeamBrief | null }>
  invites: Array<{ id: number; team: TeamBrief | null }>
  eligibility: { premium: boolean; rated_matches: number; min_rated: number; cooldown_until?: string | null; can_create: boolean; found_cost: number }
}
export interface TeamDetail {
  team: TeamBrief & { description?: string | null; applications_open: boolean; min_apply_rating: number | null; has_pending_logo?: boolean; coin_balance?: number; can_grant?: boolean; awards: Array<{ season: string; season_name: string; rank: number; points: number }> }
  members: Array<{ role: string; user: TeamUserBrief; premium_grace_until?: string | null }>
}
// Geçmiş sezon şampiyonları (rank 1). team null = takım kapanmış (ad korunur).
export interface TeamChampionRow { season: string; season_name: string; team: TeamBrief | null; team_name: string; points: number }

export async function getTeams(q?: string): Promise<{ ranking?: TeamRankRow[]; results?: TeamBrief[]; rules?: TeamRulesInfo }> {
  return req('/teams' + (q ? '?q=' + encodeURIComponent(q) : ''))
}
/** Site geneli id→etiket haritası (isim yanında [ETİKET]) — /roles deseni. */
export interface TeamTagInfo { tag: string; name?: string | null; logo?: string | null; color1: string; color2: string }
export async function teamTags(): Promise<{ tags: Record<string, TeamTagInfo> }> {
  return req('/team-tags')
}
export async function getTeam(id: number): Promise<TeamDetail> {
  return req(`/teams/${id}`)
}
export async function getTeamsChampions(): Promise<{ champions: TeamChampionRow[] }> {
  return req('/teams/champions')
}
export async function getMyTeam(): Promise<TeamMe> {
  return req('/my-team')
}
export async function createTeam(data: { name: string; tag: string; color1?: string; color2?: string; description?: string; logo?: string; logo_upload?: string }): Promise<{ team: TeamBrief }> {
  return req('/teams', { method: 'POST', body: JSON.stringify(data) })
}
export async function updateTeamIdentity(id: number, data: Record<string, unknown>): Promise<{ team: TeamBrief }> {
  return req(`/teams/${id}`, { method: 'PATCH', body: JSON.stringify(data) })
}
export async function renameTeam(id: number, name?: string | null, tag?: string | null): Promise<{ team: TeamBrief }> {
  return req(`/teams/${id}/rename`, { method: 'POST', body: JSON.stringify({ name, tag }) })
}
export async function applyTeam(id: number): Promise<{ id: number }> {
  return req(`/teams/${id}/apply`, { method: 'POST' })
}
export async function cancelTeamApplication(id: number): Promise<{ ok: boolean }> {
  return req(`/team-applications/${id}/cancel`, { method: 'POST' })
}
export async function decideTeamApplication(id: number, accept: boolean): Promise<{ ok: boolean }> {
  return req(`/team-applications/${id}/decide`, { method: 'POST', body: JSON.stringify({ accept }) })
}
export async function inviteToTeam(id: number, userId: number): Promise<{ id: number }> {
  return req(`/teams/${id}/invite`, { method: 'POST', body: JSON.stringify({ user_id: userId }) })
}
export async function acceptTeamInvite(id: number): Promise<{ ok: boolean }> {
  return req(`/team-invites/${id}/accept`, { method: 'POST' })
}
export async function declineTeamInvite(id: number): Promise<{ ok: boolean }> {
  return req(`/team-invites/${id}/decline`, { method: 'POST' })
}
export async function revokeTeamInvite(id: number): Promise<{ ok: boolean }> {
  return req(`/team-invites/${id}/revoke`, { method: 'POST' })
}
export async function leaveTeam(teamId: number): Promise<{ ok: boolean }> {
  return req(`/teams/${teamId}/leave`, { method: 'POST' })
}
export async function kickTeamMember(id: number, userId: number): Promise<{ ok: boolean }> {
  return req(`/teams/${id}/kick`, { method: 'POST', body: JSON.stringify({ user_id: userId }) })
}
export async function promoteTeamMember(id: number, userId: number): Promise<{ ok: boolean }> {
  return req(`/teams/${id}/promote`, { method: 'POST', body: JSON.stringify({ user_id: userId }) })
}
export async function demoteTeamMember(id: number, userId: number): Promise<{ ok: boolean }> {
  return req(`/teams/${id}/demote`, { method: 'POST', body: JSON.stringify({ user_id: userId }) })
}
export async function transferTeam(id: number, userId: number): Promise<{ ok: boolean }> {
  return req(`/teams/${id}/transfer`, { method: 'POST', body: JSON.stringify({ user_id: userId }) })
}
export async function acceptTeamTransfer(id: number): Promise<{ ok: boolean }> {
  return req(`/teams/${id}/transfer/accept`, { method: 'POST' })
}
export async function closeTeam(id: number, confirm: boolean): Promise<{ ok: boolean }> {
  return req(`/teams/${id}/close`, { method: 'POST', body: JSON.stringify({ confirm }) })
}
export async function getTeamAudits(id: number): Promise<{ audits: Array<{ action: string; actor_id: number | null; target_user_id: number | null; meta: unknown; at: string | null }> }> {
  return req(`/teams/${id}/audits`)
}
export async function getTeamChat(id: number): Promise<{ messages: Array<{ id: number; body: string; pinned: boolean; user: TeamUserBrief | null; at: string | null }> }> {
  return req(`/teams/${id}/chat`)
}
export async function postTeamChat(id: number, body: string): Promise<{ message: unknown }> {
  return req(`/teams/${id}/chat`, { method: 'POST', body: JSON.stringify({ body }) })
}
export async function pinTeamMessage(id: number, pinned: boolean): Promise<{ ok: boolean }> {
  return req(`/team-messages/${id}/pin`, { method: 'POST', body: JSON.stringify({ pinned }) })
}
/** Takım bakiyesinden bir üyeye coin aktar (kurucu/yardımcı). Döner: yeni bakiye. */
export async function grantTeamCoins(teamId: number, userId: number, amount: number): Promise<{ ok: boolean; coin_balance: number }> {
  return req(`/teams/${teamId}/grant`, { method: 'POST', body: JSON.stringify({ user_id: userId, amount }) })
}

/** Ana sayfa turnuva reklam gorseli (panelden, en fazla 3). Tiklaninca turnuva detayi acilir. */
export interface TournamentAd {
  id: number
  image: string
  /** Düzenleyen (organizatör) logosu — sol panelde başlığın üstünde. Opsiyonel. */
  logo?: string | null
  /** Görsel üstüne bindirilen editoryal metin (opsiyonel; boşsa çıplak görsel). */
  kicker?: string | null
  title?: string | null
  subtitle?: string | null
  meta?: string | null
  cta?: string | null
  /** Sol panel arka plan rengi (#rrggbb). Boşsa varsayılan krem. */
  panel_color?: string | null
  tournament_id: number | null
  tournament_name: string | null
  /** Serbest hedef link. Doluysa tıklanınca turnuva yerine buraya gidilir (dış URL yeni sekme, iç yol aynı sekme). */
  link?: string | null
}
export async function listTournamentAds(): Promise<TournamentAd[]> {
  const d = await req<{ ads: TournamentAd[] }>('/tournament-ads')
  return d.ads
}

// ---- Reklam seritleri (ana sayfada paneller arasi) ----
export type AdSlotPos = 'top' | 'middle' | 'bottom'
export interface AdSlot {
  id: number
  slot: AdSlotPos
  image: string // masaustu gorsel (1120x180)
  image_mobile?: string | null // mobil gorsel (720x300) — opsiyonel
  link?: string | null // tiklaninca acilacak URL — opsiyonel
  hide_in_app?: boolean // true ise native uygulamada gizlenir (web/mobil tarayici etkilenmez)
}
export async function listAdSlots(): Promise<AdSlot[]> {
  const d = await req<{ ads: AdSlot[] }>('/ad-slots')
  return d.ads
}
// "Saka reklami" tiklamasini kaydet (giris yapmissa kullaniciyi iliskilendirir). Fire-and-forget.
export async function recordAdClick(adId: number): Promise<void> {
  await req(`/ad-slots/${adId}/click`, { method: 'POST' })
}
// Reklama inanip tiklayanlarin adlari (modal icinde gosterilir).
export async function adClickers(adId: number): Promise<{ names: string[]; count: number }> {
  return req<{ names: string[]; count: number }>(`/ad-slots/${adId}/clickers`)
}

// Siteye ilk girildiginde gosterilen KARE pop-up ("Giris Kare Banner"). Yayindaki ilki doner.
export interface EntryPopup {
  id: number
  image: string
  image_mobile?: string | null
  link?: string | null
  frequency: 'once' | 'session' | 'daily' | 'always' // gosterim sikligi (frontend gate); once = kalici bir kez
  audience: 'all' | 'guest' | 'member' // hedef kitle (login durumuna gore gate)
  v: number // surum (updated_at ts) — gorsel degisince yeniden goster
}
export async function getEntryPopup(): Promise<EntryPopup | null> {
  const d = await req<{ popup: EntryPopup | null }>('/entry-popup')
  return d.popup
}

// ---- Hukuki sayfalar + cerez (KVKK/gizlilik/cerez/kullanim/uyelik) ----
export interface LegalPageRef {
  slug: string
  title: string
}
export interface LegalPage {
  slug: string
  title: string
  seo_title?: string | null
  seo_description?: string | null
  body?: string | null
}
export async function listLegalPages(): Promise<LegalPageRef[]> {
  const d = await req<{ pages: LegalPageRef[] }>('/legal-pages')
  return d.pages
}
export async function getLegalPage(slug: string): Promise<LegalPage | null> {
  try {
    const d = await req<{ page: LegalPage | null }>(`/legal-pages/${encodeURIComponent(slug)}`)
    return d.page
  } catch {
    return null
  }
}

export interface CookieRow {
  name: string
  provider?: string | null
  purpose?: string | null
  category: 'necessary' | 'functional' | 'analytics' | 'marketing'
  duration?: string | null
}
export async function getCookies(): Promise<CookieRow[]> {
  const d = await req<{ cookies: CookieRow[] }>('/cookies')
  return d.cookies
}

// Cerez onay yapilandirmasi (banner/modal metin + surum + script ID'leri). Bkz src/consent.ts
export async function getCookieConsent(): Promise<import('./consent').ConsentConfig> {
  const d = await req<{ consent: import('./consent').ConsentConfig }>('/cookie-consent')
  return d.consent
}

// ---- Yonetim paneli (admin) ----
export interface AdminUser {
  id: number
  name: string
  email: string
  country?: string | null
  rating: number
  coins: number
  wins: number
  losses: number
  games: number
  last_seen?: string | null
  created_at?: string | null
  is_admin: boolean
  banned: boolean
}
export interface AdminUsersResp {
  users: AdminUser[]
  total: number
  page: number
  last_page: number
}
export async function adminListUsers(q = '', page = 1): Promise<AdminUsersResp> {
  const params = new URLSearchParams({ page: String(page) })
  if (q) params.set('q', q)
  return req<AdminUsersResp>(`/admin/users?${params.toString()}`)
}
export async function adminUpdateUser(
  id: number,
  patch: { coins?: number; is_admin?: boolean; banned?: boolean },
): Promise<AdminUser> {
  const d = await req<{ user: AdminUser }>(`/admin/users/${id}`, {
    method: 'PATCH',
    body: JSON.stringify(patch),
  })
  return d.user
}
export interface AdminMatch {
  won: boolean
  opponent_rating: number
  rating_before: number
  rating_after: number
  delta: number
  created_at: string
}
export async function adminUserMatches(id: number): Promise<AdminMatch[]> {
  const d = await req<{ matches: AdminMatch[] }>(`/admin/users/${id}/matches`)
  return d.matches
}
// Konuşma yasağı (sohbet susturma). minutes=0 -> yasağı kaldır. Döner: muted_until (ISO | null).
export async function adminChatMute(id: number, minutes: number): Promise<{ muted_until: string | null }> {
  return req<{ muted_until: string | null }>(`/admin/users/${id}/chat-mute`, {
    method: 'POST',
    body: JSON.stringify({ minutes }),
  })
}
// Admin notu yaz/temizle (profil üstü). Boş metin -> notu siler. Döner: not + son yazan admin + zaman.
export async function adminSetNote(
  id: number,
  note: string,
): Promise<{ admin_note: string | null; admin_note_by_name?: string | null; admin_note_at?: string | null }> {
  return req(`/admin/users/${id}/note`, {
    method: 'POST',
    body: JSON.stringify({ note }),
  })
}
// ---- Icerik (hizmet / blog / haber / etkinlik / kulup) ----
export type ContentType = 'service' | 'blog' | 'news' | 'event' | 'club' | 'ad' | 'quiz' | 'magazine' | 'kurum' | 'otel' | 'makale'
export interface Content {
  id: number
  type: ContentType
  title: string
  slug?: string | null // kısa/SEO URL slug'ı (makale); boşsa slugify(title) kullanılır
  body?: string | null
  organizer?: string | null
  place?: string | null
  hotel?: string | null // etkinligin yapildigi otel adi (Oteller listesinden)
  province?: string | null
  country?: string | null // 'Türkiye' | 'KKTC'
  contact?: string | null
  contacts?: { name: string; phone: string }[] | null
  links?: { instagram?: string | null; youtube?: string | null; website?: string | null; email?: string | null; maps?: string | null } | null
  image?: string | null
  gallery?: string[] | null
  video_id?: string | null
  event_at?: string | null
  event_end?: string | null // etkinlik bitis (cok gunlu turnuva)
  created_at?: string | null // kayit tarihi (haber yayin tarihi fallback'i)
  sort: number
  published: boolean
  show_tavlatv?: boolean | null // admin: takvim kartinda TavlaTV yayin bayragi goster (varsayilan kapali)
  views?: number | null // makale/haber okunma sayisi (yeni yazi 40-150 arasi rastgele baslar)
}
export async function listContents(type: ContentType): Promise<Content[]> {
  const d = await req<{ items: Content[] }>(`/contents?type=${encodeURIComponent(type)}`)
  return d.items
}

// Makale/haber detayi acilinca okunma sayacini +1 yap; sunucunun dondurdugu yeni degeri don.
// Sessiz best-effort: hata olursa cagiran optimistik yerel sayiyi korur.
export async function bumpContentView(id: number): Promise<number> {
  const d = await req<{ views: number }>(`/contents/${id}/view`, { method: 'POST' })
  return d.views
}

// ---- Haber yorumlari (kayitli kullanici birakir -> onay bekler -> admin onaylayinca yayinda) ----
export interface ContentComment {
  id: number
  body: string
  author: string // takma ad (yoksa ilk ad)
  avatar?: string | null
  frame?: string | null
  created_at?: string | null
}
// Bir haberin ONAYLANMIS yorumlari (en yeni once). Herkese acik.
export async function listComments(contentId: number): Promise<ContentComment[]> {
  const d = await req<{ comments: ContentComment[] }>(`/contents/${contentId}/comments`)
  return d.comments
}
// Yorum birak (giris gerekir). Onay bekler -> 'pending' doner (henuz yayinda gorunmez).
export async function postComment(contentId: number, body: string): Promise<{ status: string; id: number }> {
  return req<{ status: string; id: number }>(`/contents/${contentId}/comments`, {
    method: 'POST',
    body: JSON.stringify({ body }),
  })
}

// ---- Bilgi sayfalari (/bilgi/<slug> sekmeleri; admin panelden RichEditor ile duzenlenir) ----
// NOT: /api/info-pages artik SEO icerik sayfalarini da (online-tavla, nasil-oynanir,
// tavla-rehberi/<yazi>, turnuva-kurallari) dondurur -> slug tipi string'e genisletildi.
export type InfoPageSlug = 'about' | 'services' | 'glossary' | 'ranks' | 'scoring' | 'badges' | 'fair' | 'pr' | (string & {})
export interface InfoPage {
  slug: InfoPageSlug
  title: string
  body?: string | null
  gallery?: string[] | null // varsayilan galeri (<resimgalerisi>)
  galleries?: { name: string; images: string[] }[] | null // isimli galeriler (<ad>)
  sort: number
  section?: string | null // "footer:<kolon>" | "menu:<grup>" -> App.tsx footer/menu enjeksiyonu
}
export async function listInfoPages(): Promise<InfoPage[]> {
  const d = await req<{ pages: InfoPage[] }>('/info-pages')
  return d.pages
}

// İletişim / turnuva organizasyonu talebi. Footer "İletişim" sayfasindaki ve turnuva
// organizasyonu landing'lerindeki formdan gonderilir. Misafir de gonderebilir.
export interface ContactInput {
  name: string
  org?: string | null
  email?: string | null
  phone?: string | null
  subject?: string | null // kurumsal | belediye | avm | online | genel
  city?: string | null
  event_date?: string | null
  participants?: number | null
  message: string
  source_page?: string | null
  url?: string | null
}
export async function sendContact(input: ContactInput): Promise<{ ok: boolean; id: number }> {
  return req<{ ok: boolean; id: number }>('/contact', {
    method: 'POST',
    body: JSON.stringify(input),
  })
}
export async function adminListContents(type?: ContentType): Promise<Content[]> {
  const q = type ? `?type=${encodeURIComponent(type)}` : ''
  const d = await req<{ items: Content[] }>(`/admin/contents${q}`)
  return d.items
}
export async function createContent(data: Partial<Content>): Promise<Content> {
  const d = await req<{ item: Content }>('/admin/contents', {
    method: 'POST',
    body: JSON.stringify(data),
  })
  return d.item
}
export async function updateContent(id: number, data: Partial<Content>): Promise<Content> {
  const d = await req<{ item: Content }>(`/admin/contents/${id}`, {
    method: 'PUT',
    body: JSON.stringify(data),
  })
  return d.item
}
export async function deleteContent(id: number): Promise<void> {
  await req(`/admin/contents/${id}`, { method: 'DELETE' })
}

// ---- Hata gunlugu (blunder log) ----
export interface BlunderEntry {
  loss: number
  played: string
  best: string
  pos?: string | null // JSON: hamle oncesi GameState
  steps?: string | null // JSON: en iyi hamlenin Step[]
  player?: string | null
  // Mac baglami (hangi mac / kiminle / kac kac) — eski kayitlarda null
  opp?: string | null // insan rakip adi (AI ise null)
  ai_level?: number | null // AI zorluk 1..10 (insan ise null)
  score_me?: number | null
  score_opp?: number | null
  won?: boolean | null
  created_at?: string
}
export async function listBlunders(): Promise<BlunderEntry[]> {
  const d = await req<{ blunders: BlunderEntry[] }>('/blunders')
  return d.blunders
}
export async function saveBlunders(
  items: {
    loss: number
    played: string
    best: string
    pos?: string
    steps?: string
    player?: string
    opp?: string | null
    ai_level?: number | null
    score_me?: number | null
    score_opp?: number | null
    won?: boolean | null
  }[],
): Promise<void> {
  if (items.length === 0) return
  await req('/blunders', { method: 'POST', body: JSON.stringify({ items }) })
}
export async function finishTournament(id: number): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>(`/tournaments/${id}/finish`, { method: 'POST' })
  return d.tournament
}

// ---- Hata Gunlugu (Error Journal) ----
// Backend sunucu-taraflı analiz (17 kategori sınıflandırma + günlük toplama).
// Frontend equity/PR/classification TEKRAR HESAPLAMAZ; bu ciktiyi gosterir.
export type EJSeverity = 'inaccuracy' | 'mistake' | 'blunder'
export type EJPeriod = 'today' | '3d' | '7d' | '30d' | 'all'
export interface EJCategoryStat {
  category: string
  decisions: number
  errors: number
  errorRate: number // 0..1
  equityLoss: number
  blunders?: number
}
// Özet çizgi grafiği: gün (ya da >90 gün aralıkta hafta) başına hata oranı
export interface EJTrendPoint {
  date: string // YYYY-MM-DD (haftalıksa haftanın Pazartesi'si)
  decisions: number
  errors: number
  blunders: number
  errorRate: number // 0..1
  weekly?: boolean
}
export interface EJSummary {
  gamesAnalyzed: number
  decisionsAnalyzed: number
  totalErrors: number
  inaccuracies: number
  mistakes: number
  blunders: number
  totalEquityLoss: number
  averageEquityLoss: number
  categories: EJCategoryStat[]
  trend?: EJTrendPoint[]
}
export interface EJEntry {
  id: string
  matchId: string
  playedAt: string | null
  moveNumber: number
  category: string
  tags: string[]
  severity: EJSeverity
  equityLoss: number
  playedMove: string | null
  bestMove: string | null
  playedEquity: number | null
  bestEquity: number | null
  dice: [number, number] | null
  player: string | null
  myPip: number | null
  opponentPip: number | null
  position: GameState | null
  bestSteps: Step[]
  playedSteps: Step[]
  alternatives: { notation: string; equity: number }[]
  engine?: string | null // 'gnubg-best' = en iyi hamle + equity gnubg'den (hakem)
  // Hatanın yapıldığı maç (rakip/tür/sonuç)
  match?: {
    opponent: string | null
    opponentUserId: number | null
    type: string | null
    length: number | null
    won: boolean
    score: [number | null, number | null]
    at: string | null
  } | null
}
export interface EJResponse {
  period: string
  from: string | null
  to: string | null
  summary: EJSummary
  entries: EJEntry[]
  categoryOrder: string[]
  insights: { topWeakness: EJCategoryStat | null; biggestLoss: EJCategoryStat | null }
}
export async function errorJournal(
  period: EJPeriod = '7d',
  category?: string | null,
  limit = 50,
): Promise<EJResponse> {
  const p = new URLSearchParams({ period, limit: String(limit) })
  if (category) p.set('category', category)
  return req<EJResponse>(`/me/error-journal?${p.toString()}`)
}
export async function startTournament(id: number): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>(`/tournaments/${id}/start`, { method: 'POST' })
  return d.tournament
}
export async function deleteTournament(id: number): Promise<void> {
  await req(`/tournaments/${id}`, { method: 'DELETE' })
}
export async function showTournament(id: number): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>(`/tournaments/${id}`)
  return d.tournament
}
// Canli poll: rev degismediyse sunucu 204 doner -> null (tam detay ~80KB yeniden inmez).
export async function pollTournament(id: number, rev?: string): Promise<Tournament | null> {
  const q = rev ? `?rev=${encodeURIComponent(rev)}` : ''
  const d = await req<{ tournament?: Tournament }>(`/tournaments/${id}${q}`)
  return d.tournament ?? null
}
// Suren turnuva maclarinin canli izleyici sayilari (ODA->n) + canli mac skoru (ODA->{userId: skor}).
// Detay poll'undan ayri, hafif. Bracket'i oda icine girmeden guncel tutar.
export interface TournamentLive {
  counts: Record<string, number>
  scores: Record<string, Record<string, number>>
}
export async function tournamentViewers(id: number): Promise<TournamentLive> {
  const d = await req<{ counts?: Record<string, number>; scores?: Record<string, Record<string, number>> }>(
    `/tournaments/${id}/viewers`,
  )
  return { counts: d.counts ?? {}, scores: d.scores ?? {} }
}
export async function createTournament(
  name: string,
  size: number,
  prizeCoins = 0,
  prizeDesc = '',
  entryFee = 0,
): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>('/tournaments', {
    method: 'POST',
    body: JSON.stringify({
      name,
      size,
      prize_coins: prizeCoins,
      prize_desc: prizeDesc || null,
      entry_fee: entryFee,
    }),
  })
  return d.tournament
}
// Canlı Turnuva Sistemi (dernek/grup paneli): şifre doğrula -> formu aç.
export async function liveTournamentLogin(password: string): Promise<{ ok: boolean; name: string }> {
  return req<{ ok: boolean; name: string }>('/live-tournament/login', {
    method: 'POST',
    body: JSON.stringify({ password }),
  })
}

export interface LiveTournamentForm {
  name: string
  type: TournamentType
  size: number
  match_length?: number
  swiss_lives?: number
  swiss_auto_draw?: boolean
  register_until?: string | null
  join_password?: string | null
}

// Şifre + form -> turnuva kur (sunucu şifreyi tekrar doğrular).
export async function liveTournamentCreate(
  password: string,
  form: LiveTournamentForm,
): Promise<{ ok: boolean; id: number; name: string }> {
  return req<{ ok: boolean; id: number; name: string }>('/live-tournament/create', {
    method: 'POST',
    body: JSON.stringify({ password, ...form }),
  })
}

// ---- Organizatör Paneli (Dışarda/salon Swiss: atanmış yetkili yönetir) ----
export interface OrganizerTournament {
  id: number
  name: string
  type: string
  status: string
  count: number
  size: number
}
export interface OrganizerDetail {
  id: number
  name: string
  type: string
  status: string
  canStart: boolean
  canDraw: boolean
  round: number
  players: { id: number; name: string; offline: boolean }[]
  pending: { key: string; round: number | null; p1: { id: number; name: string }; p2: { id: number; name: string } }[]
  /** Swiss durumu; bitmiş turnuvada swiss.final = sonuç sıralaması (aksi halde final null). */
  swiss?: SwissState | null
  /** Şampiyon oyuncu id'si (bitmemişse 0). */
  champion_id?: number
}
export interface OrganizerByeEligible { id: number; name: string }

export async function organizerTournaments(): Promise<OrganizerTournament[]> {
  const d = await req<{ tournaments: OrganizerTournament[] }>('/organizer/tournaments')
  return d.tournaments ?? []
}
export async function organizerTournament(id: number): Promise<OrganizerDetail> {
  return req<OrganizerDetail>(`/organizer/tournaments/${id}`)
}
export async function organizerAddParticipant(id: number, name: string): Promise<{ ok: boolean; id: number }> {
  return req(`/organizer/tournaments/${id}/participants`, { method: 'POST', body: JSON.stringify({ name }) })
}
export async function organizerRemoveParticipant(id: number, playerId: number): Promise<{ ok: boolean }> {
  return req(`/organizer/tournaments/${id}/participants/remove`, { method: 'POST', body: JSON.stringify({ id: playerId }) })
}
export async function organizerEnterResult(id: number, match: string, winner: number): Promise<{ ok: boolean }> {
  return req(`/organizer/tournaments/${id}/result`, { method: 'POST', body: JSON.stringify({ match, winner }) })
}
export async function organizerStart(id: number): Promise<{ ok: boolean }> {
  return req(`/organizer/tournaments/${id}/start`, { method: 'POST' })
}
// Kura çek. bye verilmezse ve bay gerekiyorsa {ok:false, needsBye:[...], round} döner (organizatör seçer).
export async function organizerDraw(
  id: number,
  bye?: number,
): Promise<{ ok: boolean; needsBye?: OrganizerByeEligible[]; round?: number }> {
  return req(`/organizer/tournaments/${id}/draw`, {
    method: 'POST',
    body: JSON.stringify(bye != null ? { bye } : {}),
  })
}

export async function joinTournament(id: number, password?: string): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>(`/tournaments/${id}/join`, {
    method: 'POST',
    body: password ? JSON.stringify({ password }) : undefined,
  })
  return d.tournament
}
// TL'li turnuvaya katilim odemesi baslat (YALNIZ kart/3D). Donus: uygulama-ici kart formu (submitUrl).
// Sifreli turnuvada password gonderilir (odeme baslamadan dogrulanir). Basarili odeme callback'inde
// oyuncu turnuvaya kaydedilir (coinle/join ile katilim YOK).
export async function payTournamentEntry(id: number, password?: string): Promise<CardCheckoutResult> {
  return req(`/tournaments/${id}/pay`, {
    method: 'POST',
    body: password ? JSON.stringify({ password }) : undefined,
  })
}
export async function leaveTournament(id: number): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>(`/tournaments/${id}/leave`, { method: 'POST' })
  return d.tournament
}
// Diskalifiye (yalniz yonetici): oyuncuyu turnuvadan cikar.
export async function disqualifyTournament(id: number, userId: number): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>(`/tournaments/${id}/disqualify`, {
    method: 'POST',
    body: JSON.stringify({ user_id: userId }),
  })
  return d.tournament
}
export async function announceTournament(id: number, message: string): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>(`/tournaments/${id}/announce`, {
    method: 'POST',
    body: JSON.stringify({ message }),
  })
  return d.tournament
}
export async function updateTournamentAnnounce(id: number, annId: number, message: string): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>(`/tournaments/${id}/announce/${annId}`, {
    method: 'POST',
    body: JSON.stringify({ message }),
  })
  return d.tournament
}
export async function deleteTournamentAnnounce(id: number, annId: number): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>(`/tournaments/${id}/announce/${annId}`, {
    method: 'DELETE',
  })
  return d.tournament
}
// Lig (Süper Lig) duyurulari — turnuva ile BIREBIR ayni sozlesme; guncel sezon meta'si doner.
export async function announceLeague(seasonId: number, message: string): Promise<LeagueSeasonMeta> {
  const d = await req<{ season: LeagueSeasonMeta }>(`/league/${seasonId}/announce`, {
    method: 'POST',
    body: JSON.stringify({ message }),
  })
  return d.season
}
export async function updateLeagueAnnounce(seasonId: number, annId: number, message: string): Promise<LeagueSeasonMeta> {
  const d = await req<{ season: LeagueSeasonMeta }>(`/league/${seasonId}/announce/${annId}`, {
    method: 'POST',
    body: JSON.stringify({ message }),
  })
  return d.season
}
export async function deleteLeagueAnnounce(seasonId: number, annId: number): Promise<LeagueSeasonMeta> {
  const d = await req<{ season: LeagueSeasonMeta }>(`/league/${seasonId}/announce/${annId}`, {
    method: 'DELETE',
  })
  return d.season
}
export async function reportTournament(
  id: number,
  matchKey: string,
  winnerId: number,
): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>(`/tournaments/${id}/report`, {
    method: 'POST',
    body: JSON.stringify({ match: matchKey, winner_id: winnerId }),
  })
  return d.tournament
}

// Rakip GELMEDI -> hukmen (walkover) kazan. Oda acildiktan 1dk sonra rakip odaya hic
// girmemisse cagiran maci hukmen kazanir; sunucu sureyi+rakip yoklugunu dogrular.
export async function tournamentNoShow(id: number, matchKey: string): Promise<Tournament> {
  const d = await req<{ tournament: Tournament }>(`/tournaments/${id}/no-show`, {
    method: 'POST',
    body: JSON.stringify({ match: matchKey, token: playerToken() }),
  })
  return d.tournament
}

// Turnuva maci icin paylasimli oda kodu + bu turun mac uzunlugu (iki oyuncu ayni koda girer)
export async function tournamentMatchRoom(id: number, matchKey: string): Promise<{ code: string; target: number }> {
  const d = await req<{ code: string; target?: number }>(`/tournaments/${id}/match-room`, {
    method: 'POST',
    body: JSON.stringify({ match: matchKey }),
  })
  return { code: d.code, target: d.target ?? 1 }
}

/** Turnuvanin ri. turunun mac suresi (dk; sunucudaki Tournament::roundMinutes ile ayni kural). */
export function tournamentRoundMinutes(tr: Tournament, ri: number, rounds: number): number | null {
  const base = tr.round_minutes || null
  if (ri === rounds - 1) return tr.final_minutes || base
  if (ri === rounds - 2) return tr.semi_minutes || base
  return base
}

/** Turnuvanin ri. turunun mac uzunlugu (sunucudaki Tournament::roundTarget ile ayni kural). */
export function tournamentRoundTarget(tr: Tournament, ri: number, rounds: number): number {
  const base = tr.match_length || 1
  if (ri === rounds - 1) return tr.final_length || base
  if (ri === rounds - 2) return tr.semi_length || base
  return base
}

export async function loadServerGame(): Promise<unknown | null> {
  const data = await req<{ game: unknown }>('/game')
  return data.game ?? null
}

export async function saveServerGame(game: unknown): Promise<void> {
  await req('/game', { method: 'PUT', body: JSON.stringify({ game }) })
}

export function isApiConfigured(): boolean {
  return true
}

// ---- Multiplayer odalari ----
const PLAYER_TOKEN_KEY = 'tavla.playerToken'

function newGuestCapability(): string {
  // Oda token'i guest seat yetkisidir; tahmin edilebilir Math.random() kullanma.
  const bytes = new Uint8Array(32)
  const webCrypto = globalThis.crypto
  if (!webCrypto?.getRandomValues) {
    throw new Error('Web Crypto gerekli')
  }
  webCrypto.getRandomValues(bytes)
  let binary = ''
  for (const byte of bytes) binary += String.fromCharCode(byte)
  // replace(/g) kullan (replaceAll DEGIL): replaceAll Chrome 85+; eski Android WebView'de
  // (<85) boot'ta token uretirken TypeError atip tum uygulamayi cokertir -> beyaz ekran.
  return 'p_' + btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=/g, '')
}

// Bu istemci icin kalici rastgele token (hesap gerekmez)
export function playerToken(): string {
  try {
    let t = localStorage.getItem(PLAYER_TOKEN_KEY)
    if (!t) {
      t = newGuestCapability()
      localStorage.setItem(PLAYER_TOKEN_KEY, t)
    }
    return t
  } catch {
    // Web Crypto yoksa guest yetkisi üretme; tahmin edilebilir fallback güvenli değildir.
    return ''
  }
}

export type Slot = 'p1' | 'p2'
export interface ChatMsg {
  slot: Slot | 'sys' | 'admin' // 'sys' = TavlaTV sistem mesajı (ortalı); 'admin' = izleyen yönetici/destek mesajı
  name: string
  text: string
  id: string
  uid?: number // gönderen kullanıcı id'si (isim önünde rol kalkanı için) — admin mesajlarında dolu
  role?: 'admin' | 'support' // admin/destek mesajı -> isim ÖNÜNDE RoleBadge
  tone?: 'ok' | 'warn' // sys satırı rengi: 'ok' = yeşil (yasak kalktı), 'warn'/yok = kırmızı (yasak/uyarı)
}
// Sunucu-otoriter saat goruntusu (poll/update ile doner). white/black = kalan ana sure (sn),
// delay = aktif oyuncunun kalan hamle gecikmesi, active = sirasi gelen renk, afk = AFK
// kaybina kalan saniye (yalniz son 15sn'de dolu; degilse null), loss = saat kaybi.
export interface RoomClock {
  white: number
  black: number
  delay: number
  active: 'white' | 'black' | null
  afk: number | null
  running: boolean
  loss: { winner: 'white' | 'black'; reason: string } | null
}
export interface RoomView {
  code: string
  p1_name: string
  p1_rating: number | null
  p1_avatar: string | null
  p1_frame?: string | null
  p1_country?: string | null
  p1_premium?: boolean
  p1_user_id?: number | null // herkese açık profil için (misafir=null)
  p2_name: string | null
  p2_rating: number | null
  p2_avatar: string | null
  p2_frame?: string | null
  p2_country?: string | null
  p2_premium?: boolean
  p2_user_id?: number | null
  state: unknown
  messages: ChatMsg[]
  /** Sohbeti kapatan slot ('p1'/'p2'); null = sohbet acik. Biri kapatinca iki taraf da yazamaz. */
  chat_off_by?: Slot | null
  version: number
  status: 'waiting' | 'mm_waiting' | 'playing' | 'finished'
  target?: number | null
  /** Oyuncu basina ana sure (sn): turnuva turunun elle girilen suresi (null = mod varsayilani). */
  clock_bank?: number | null
  stake?: number // anlasilan sabit bahis (coklu secimde eslesmede kesinlesir)
  pot?: number // oynanan gercek tutar: yuzde-bahis maçta iki bahsin kucugu, sabitte = stake
  clock?: RoomClock | null
  // Sunucu-otoriter mod (Faz 2c). true ise istemci zar/hamleyi SUNUCUDAN alir (serverRoll/
  // serverMove) + server_state uygular; false (varsayilan) eski akis (degisiklik yok).
  authoritative?: boolean
  // SUNUCU-OTORİTER BOT (PvB): true ise oda bir bot maçı (p2 = sunucu botu). İstemci yerel motoru
  // KULLANMAZ; roll/move'u sunucuya yollar, botun cevabı server_state / serverMove.bot'tan gelir.
  bot?: boolean
  classic?: boolean // Klasik Tavla (kup yok + mars=2) -> HUD/rozet/match.classic kaynagi
  bot_level?: number | null // bot zorluk 1-10 (HUD "Seviye X" + isim)
  server_state?: GameState | null // otoriter tahta (yalniz authoritative iken dolu)
  server_version?: number
  server_winner?: string | null // 'white'|'black' bir oyun bitince
  server_match?: ServerMatch | null // otoriter maç skoru + küp + Crawford (authoritative iken)
  dice_commit?: string | null // provably-fair taahhut (dice_seed sunucuda gizli)
  // BAĞIMSIZ Faz 1: true ise zar SUNUCUDAN alinir (serverRoll); hamle/tahta/kup LEGACY kalir.
  // authoritative'den AYRI (o tam otoriter yol). Bahisli (para) odalarda acilir.
  dice_authority?: boolean
  dice_seed?: string | null // REVEAL: yalniz mac bitince dolu (provably-fair dogrulama)
  dice_client_seed?: string | null // REVEAL: istemci tohum katkisi (dogrulamada gerekir)
  dice_client_seed_frozen?: string | null // ADİL ZAR v2: açılıştan itibaren donmuş clientSeed (iki tarafa da)
  // REVEAL: her el/acilis kaydi. Normal el {index,slot,dice}; acilis {opening,white,black,starter}.
  dice_rolls?: Array<
    | { index: number; slot: string; dice: number[] }
    | { opening: number; white: number; black: number; starter: 'white' | 'black' }
  > | null
  // CANLI hamle önizlemesi (cosmetic): sıradaki oyuncunun o an oynadığı/geri aldığı adımlar ->
  // rakip adım adım animasyonla görür. Otorite DEĞİL (server_state/version ayrı).
  live?: { slot: Slot; steps: Step[]; turn?: Player | null; seq?: number } | null
  bet_pct?: number
  mode?: string | null // 'ranked' | 'friendly' — rovans sonrasi puanli/puansiz ayrimi korunur
  // ROVANS: iki tarafin cevabi (null|'yes'|'no') + anlasma saglandiysa YENI odanin kodu.
  rematch?: { p1: string | null; p2: string | null; code: string | null } | null
  // Hedefli davet bekleme odasi: davet edilen reddetti (yalniz p1'e, oda 'waiting' iken).
  invite_declined?: boolean
}

export async function createRoom(
  name: string,
  rating?: number,
  avatar?: string,
  timeControl?: string,
  target = 1,
  unrated = false, // puansiz arkadas maci
  classic = false, // Klasik Tavla (kup yok + mars=2)
  betPct = 10, // yuzde bahis (potsuz mac yok -> min %10)
): Promise<{ room: RoomView; slot: Slot }> {
  return req('/rooms', {
    method: 'POST',
    body: JSON.stringify({
      token: playerToken(),
      name,
      rating: rating ?? null,
      avatar: avatar ?? null,
      time_control: timeControl ?? null,
      target,
      unrated,
      classic,
      bet_pct: betPct,
    }),
  })
}

export async function joinRoom(
  code: string,
  name: string,
  rating?: number,
  avatar?: string,
  timeControl?: string,
): Promise<{ room: RoomView; slot: Slot }> {
  return req(`/rooms/${encodeURIComponent(code)}/join`, {
    method: 'POST',
    body: JSON.stringify({ token: playerToken(), name, rating: rating ?? null, avatar: avatar ?? null, time_control: timeControl ?? null }),
  })
}

// Belirli kodla odaya gir (yoksa olustur, varsa katil). Turnuva maclari icin.
export async function enterRoom(
  code: string,
  name: string,
  rating?: number,
  avatar?: string,
  timeControl?: string,
  target?: number, // maç uzunluğu (davetten): oda ilk kez kurulursa server_match target'ı
): Promise<{ room: RoomView; slot: Slot }> {
  return req(`/rooms/${encodeURIComponent(code)}/enter`, {
    method: 'POST',
    body: JSON.stringify({ token: playerToken(), name, rating: rating ?? null, avatar: avatar ?? null, time_control: timeControl ?? null, target: target ?? null }),
  })
}

// Hizli eslesme: bekleyen biriyle esle ya da havuza gir. matched=true -> hemen basla.
export async function matchmake(
  name: string,
  rating?: number,
  avatar?: string,
  stake?: number,
  userId?: number,
  minRating?: number,
  maxRating?: number, // Rakip Seviyesi: kabul edilen rakip rating UST siniri (0 = serbest)
  betPct?: number,
  targets?: number[],
  timeControl?: string,
  stakes?: number[], // Tek Oyun: kabul edilen coklu bahis; kesisen tutarla eslesir
  classic = false, // Klasik Tavla (kup yok + mars=2): AYRI eslesme havuzu
  opponentId?: number, // Oyun Arayanlar'dan HEDEFLI katilim: YALNIZ bu oyuncuyla eslesilir (havuz fallback yok)
): Promise<{ room: RoomView; slot: Slot; matched: boolean }> {
  return req('/matchmaking', {
    method: 'POST',
    body: JSON.stringify({
      token: playerToken(),
      name,
      rating: rating ?? null,
      avatar: avatar ?? null,
      stake: stake ?? 0,
      stakes: stakes ?? null, // verilmezse backend [stake]'e duser
      user_id: userId ?? null,
      min_rating: minRating ?? 0,
      max_rating: maxRating ?? 0,
      bet_pct: betPct ?? 0,
      targets: targets ?? [1],
      time_control: timeControl ?? null,
      classic,
      opponent_id: opponentId ?? null,
    }),
  })
}
// ROVANS: "ayni ayarlarla yeniden" cevabi. Iki taraf da accept=true derse sunucu eski odanin
// ayarlariyla (uzunluk, bahis, mod, tempo) YENI oda acar ve kodunu rematch.code ile bildirir.
export async function rematchRoom(
  code: string,
  accept: boolean,
): Promise<{ ok: boolean; rematch?: { p1: string | null; p2: string | null; code: string | null } }> {
  return req(`/rooms/${encodeURIComponent(code)}/rematch`, {
    method: 'POST',
    body: JSON.stringify({ token: playerToken(), accept }),
  })
}

// Bahisli online mac coin transferi (mac bitince cagrilir)
export async function settleRoom(
  code: string,
  won: boolean,
): Promise<{ ok: boolean; pending?: boolean; coins?: number; stake?: number; won?: boolean; won_amount?: number; commission?: number }> {
  return req(`/rooms/${code}/settle`, {
    method: 'POST',
    body: JSON.stringify({ token: playerToken(), won }),
  })
}

// Settle'i odenene kadar birkac kez dene: sunucu kazanani iki tarafli mutabakat
// veya senkron mac durumundan cozer; rakip beyani/durum gec gelirse 'pending' doner.
export async function settleRoomConfirmed(
  code: string,
  won: boolean,
): Promise<{ ok: boolean; pending?: boolean; coins?: number; stake?: number; won?: boolean; won_amount?: number; commission?: number }> {
  let last: Awaited<ReturnType<typeof settleRoom>> = { ok: false }
  for (let i = 0; i < 4; i++) {
    try {
      last = await settleRoom(code, won)
    } catch {
      /* gecici hata -> yeniden dene */
    }
    if (last.ok || !last.pending) return last
    await new Promise((r) => setTimeout(r, 1200))
  }
  return last
}

export async function cancelMatchmake(opts: { keepalive?: boolean } = {}): Promise<void> {
  // keepalive=true → sayfa kapanırken/gizlenirken de teslim (sekme kapat / mobil arka plan ->
  // seeker ÖLÜ kalmasın; hayalet-seeker ABANDON bug'ının ÖNLEYİCİ tarafı; sunucu void'i yedek).
  await req('/matchmaking/cancel', {
    method: 'POST',
    body: JSON.stringify({ token: playerToken() }),
    keepalive: opts.keepalive,
  })
}

// Canli maclar (izlenebilir odalar)
export interface LiveMatch {
  code: string
  p1_id?: number | null // top-3 rozeti (PR madalya / Rating kupa) için
  p1_name: string
  p1_rating?: number | null
  p1_avatar?: string | null
  p1_premium?: boolean
  p1_score?: number | null // maç skoru (server_match.score.white) — "kaç kaç"
  p2_id?: number | null
  p2_name: string
  p2_rating?: number | null
  p2_avatar?: string | null
  p2_premium?: boolean
  p2_score?: number | null // maç skoru (server_match.score.black)
  stake: number
  bet_pct: number
  pot?: number // kazananin alacagi coin (0 = potsuz eski mac)
  target?: number | null
  mode?: 'ranked' | 'friendly' | 'tournament'
  classic?: boolean // Klasik Tavla (kup yok + mars=2) -> canli mac listesinde rozet
  duel?: boolean // Bireysel Düello -> canli mac listesinde "Düello" kategorisi
}
export async function liveMatches(): Promise<LiveMatch[]> {
  const data = await req<{ matches: LiveMatch[] }>('/live-matches')
  return data.matches
}

// Oyuncu durumu (kendi belirledigi): Musait | Oyuna Hazir | Oyun Kabul Etmiyor | Cevrimdisi Gorun
// 'ghost' = YALNIZCA yonetici: hayalet modu. Cevrimici/izleyici listelerinde HIC gorunmez.
export type PresenceStatus = 'available' | 'ready' | 'busy' | 'offline' | 'ghost'

// Cevrimici oyuncular (son 70sn ping'lemis) -> ana sayfa paneli
export interface OnlinePlayer {
  id: number
  name: string
  avatar?: string | null
  frame?: string | null
  country?: string | null
  rating: number
  premium?: boolean // süresi geçerli ücretli plan -> avatar üstünde taç
  is_admin?: boolean // yönetici -> isim yanında kırmızı kalkan rozeti
  is_support?: boolean // destek -> isim yanında krem kalkan rozeti
  status?: PresenceStatus // durum noktasi rengi (offline olanlar listede gelmez)
  in_game?: boolean // aktif maçta (YZ/normal) -> "Oyna" (davet) butonu gizlenir
  has_team?: boolean // takımı var mı -> düello uygunluğu (düello yalnız takımlılar arası)
}
export async function onlinePlayers(): Promise<OnlinePlayer[]> {
  const data = await req<{ players: OnlinePlayer[] }>('/online-players')
  return data.players
}

// Oyun Arayanlar: (1) mm_waiting havuzunda AKTIF arayanlar (kind='seeking') + (2) oynamaya
// MUSAIT cevrimici oyuncular (kind='available'). seeking -> kuyruga katil; available -> davet et.
export interface Seeker {
  kind: 'seeking' | 'available'
  id: number
  name: string
  rating?: number | null
  avatar?: string | null
  frame?: string | null
  country?: string | null
  premium?: boolean
  targets: number[] // kabul edilen mac uzunluklari (coklu secim)
  stake: number
  stakes: number[]
  bet_pct: number
  risk?: number // arayanin riske ettigi tutar (%-bahis: arayan bakiyesinin bet_pct'si; sabit: stake) -> istemci kendi riskiyle min'ler = gercek pot
  classic?: boolean // Klasik Tavla (kup yok + mars=2) -> rozet + "eslesme" ayni moda katar
  time_control: 'casual' | 'normal' | 'speed' // eslesme icin tempo (kuyruga katilirken ayni olmali)
  min_opp_rating?: number | null // Rakip Seviyesi: arayanin kabul ettigi alt rating (null = serbest)
  max_opp_rating?: number | null // Rakip Seviyesi: ust rating (null = serbest)
  since?: string | null // havuza giris zamani (ISO) — "ne kadardir ariyor"
  waitFor?: string | null // yalnız kendi satırımda (mySeek): hedefli davet beklenen rakibin adı (açık arama değil)
}
export async function seekers(): Promise<Seeker[]> {
  const data = await req<{ seekers: Seeker[] }>('/seekers')
  return data.seekers
}

// Kendi durumunu degistir (Musait/Hazir/Mesgul/Cevrimdisi). Sunucu son_gorulme'yi de tazeler.
export async function setPresenceStatus(status: PresenceStatus): Promise<PresenceStatus> {
  const d = await req<{ status: PresenceStatus }>('/me/presence-status', {
    method: 'POST',
    body: JSON.stringify({ status }),
  })
  return d.status
}

// Devam eden (playing) online maclarim -> geri donebilmek icin
export interface ActiveRoom {
  code: string
  slot: 'p1' | 'p2'
  opp_name: string | null
  opp_rating: number | null
  opp_avatar: string | null
  opp_country?: string | null
  opp_premium?: boolean
  target: number | null
  score: { white: number; black: number } | null
  // SUNUCU-OTORİTER BOT: bu oda bir bot maçı mı (rejoin'de yerel motor değil sunucu akışı kurulur).
  bot?: boolean
  bot_level?: number | null
  // TURNUVA MACI MI: istemci bu odaları lobi oto-resume/banner'dan HARİÇ tutar (giriş yalnız
  // TournMatchReady akışından; generic rejoin confirmLeave-hükmen bug'ına yol açıyordu).
  tournament?: boolean
  // Turnuva odasıysa: rejoin tournMatchRef'i bunlarla kurar (sonuç raporu + no-show + ready guard).
  tid?: number | null
  tmatch?: string | null
  opp_id?: number | null
}
export async function myActiveRooms(): Promise<ActiveRoom[]> {
  const data = await req<{ rooms: ActiveRoom[] }>('/me/active-rooms')
  return data.rooms
}

// Oyun sonucu -> Elo puani guncelle (rakip puanina gore). Guncel puani doner.
export async function reportRating(
  won: boolean,
  opponentRating: number,
  matchLength?: number,
  pr?: number | null,
  scoreSelf?: number | null,
  scoreOpp?: number | null,
  opponentName?: string | null,
  opponentPr?: number | null,
  log?: string | null,
  ranked = true,
  matchType: 'coin' | 'match' | 'ai' = 'match', // Jeton (coin) / N-puanlik / yapay zeka
  roomCode?: string | null, // online oda kodu -> backend friendly odayi kesin puansiz yapar
  extra?: { gammons?: number; backgammons?: number; min_win_prob?: number | null; ach_flags?: string[] },
  mat?: string | null, // .mat (gnubg NATIVE luck V1 — backend analyse match ile per-oyuncu MWC%)
): Promise<{
  rating: number
  rating_before?: number // OTORİTER maç-öncesi rating; delta bundan çizilir (yerel user.rating drift -> sahte +1 önlenir)
  achievements?: UnlockedAchievement[]
  // Maç PUANLI mı (Elo/PR üretti mi) + değilse SEBEP -> sonuç ekranı "puansız maç" etiketi.
  rated?: boolean
  rating_reason?: 'bot' | 'unrated' | 'guest' | 'friendly_cap' | 'friendly' | 'casual' | null
  friendly_rating_limit?: number // "günlük limit doldu (N)" metni için
  match_result_id?: number // canlı ekran gnubg PR'ını bununla poll'lar (matchGnubgPr)
  gnubg_authoritative?: boolean // true -> gösterilen PR gnubg olacak (async); ekran "analiz ediliyor" gösterir
  pr_self?: number | null // sunucu-otoriter kendi PR (kendi log'undan)
  pr_opponent?: number | null // rakibin sunucu-otoriter PR'i (varsa)
  // XG kirilimi (sonuc ekrani "Pul Oyunu PR" / "Kup PR") — ayni log'dan pul/kup ayri havuzlanir.
  pr_checker_self?: number | null
  pr_cube_self?: number | null // hic sayilan kup karari yoksa null -> "—"
  pr_checker_opponent?: number | null
  pr_cube_opponent?: number | null
  luck_mwc_self?: number | null // gnubg NATIVE MWC-luck % (V1, async -> ilkin null) — TEK şans kaynağı
  luck_mwc_opp?: number | null // rakibin gnubg MWC-luck %'si (varsa)
  luck_emg_self?: number | null // Maç Özeti: luck equity (cost)
  luck_emg_opp?: number | null
  luck_jokers_self?: number | null // Maç Özeti: joker sayısı
  luck_jokers_opp?: number | null
}> {
  return req('/rating/report', {
    method: 'POST',
    body: JSON.stringify({
      won,
      opponent_rating: opponentRating,
      match_length: matchLength ?? null,
      match_type: matchType,
      pr: pr ?? null,
      score_self: scoreSelf ?? null,
      score_opp: scoreOpp ?? null,
      opponent_name: opponentName ?? null,
      opponent_pr: opponentPr ?? null,
      log: log ?? null,
      mat: mat ?? null,
      ranked,
      room_code: roomCode ?? null,
      // Basarim sinyalleri (opsiyonel): mars/katmerli mars sayisi, en dusuk kazanma %,
      // oyun-ici olaylar (prime6/comeback/closeout). Yoksa ilgili rozet tetiklenmez.
      gammons: extra?.gammons ?? 0,
      backgammons: extra?.backgammons ?? 0,
      min_win_prob: extra?.min_win_prob ?? null,
      ach_flags: extra?.ach_flags ?? [],
    }),
  })
}

// HAKEM=gnubg: canlı sonuç ekranı, maç sonrası gnubg PR (async) hazır olana kadar bunu poll'lar.
// ready=false iken "analiz ediliyor" gösterilir; ready=true olunca gösterilen PR gnubg olur.
export async function matchGnubgPr(id: number): Promise<{
  ready: boolean
  // GERÇEK per-pozisyon ilerleme (hazır değilken): analiz edilen/toplam + yüzde. null -> yok (eski
  // maç / henüz yazılmadı) -> istemci zaman-tahminine düşer.
  progress?: { done: number; total: number; pct: number } | null
  settled?: boolean // analiz KESİN bitti (PR çıksa da çıkmasa da) -> settled && !ready => PR yok, "—"
  pr: number | null
  checker_pr: number | null
  cube_pr: number | null
  opponent_pr?: number | null // rakip gnubg-otoriter PR (pvb bot + online; sunucu tek kaynak)
  opponent_checker_pr?: number | null
  opponent_cube_pr?: number | null
  rating_bonus?: number | null // PR ×2 ödülü: bu oyuncu kazandı+PR daha iyiyse ek rating (>0) — else null
  // OTORİTER rating değişimi (self + rakip) — PR ×2 bonusu DAHİL. Sonuç ekranı tahmin yerine bunu
  // gösterir (sıfır-toplam varsayımı PR bonusu/asimetri ile bozuluyordu). Puansızsa null.
  rating_delta?: number | null
  rating_after?: number | null
  opponent_rating_delta?: number | null
  opponent_rating_after?: number | null
  luck_ready: boolean
  luck_mwc: number | null // insan (satır sahibi) gnubg NATIVE şans %
  opponent_luck_mwc: number | null // bot gnubg NATIVE şans %
  luck_emg?: number | null // Maç Özeti: luck equity (cost)
  luck_jokers?: number | null // Maç Özeti: joker sayısı
  opponent_luck_emg?: number | null
  opponent_luck_jokers?: number | null
}> {
  // Görünen endpoint adı 'match-pr-tavlatv' (marka; Network'te gnubg görünmez).
  return req(`/me/match-pr-tavlatv/${id}`)
}

// Online mac PR cifti (sunucu-otoriter): iki oyuncu ayni degerleri gorsun diye
// sonuc ekrani bunu okur. Rakip henuz raporlamadiysa opponent null gelebilir.
export async function matchPr(
  roomCode: string,
): Promise<{
  self: number | null
  opponent: number | null
  self_settled?: boolean // analiz KESİN bitti mi (PR çıksa da çıkmasa da — mezar taşı)
  opponent_settled?: boolean // rakip analizi bitti mi -> null+settled = kalıcı "—" (loader durdur)
  rating_bonus?: number | null // PR ×2 ödülü: bu oyuncu kazandı+PR daha iyiyse ek rating (>0) — else null
  checker_self?: number | null // XG kirilimi: pul-yalniz PR
  cube_self?: number | null // XG kirilimi: kup-yalniz PR (kup karari yoksa null)
  checker_opponent?: number | null
  cube_opponent?: number | null
  luck_mwc_self?: number | null // gnubg NATIVE MWC-luck % (V1) — TEK şans kaynağı
  luck_mwc_opp?: number | null
  luck_emg_self?: number | null // Maç Özeti: luck equity (cost)
  luck_emg_opp?: number | null
  luck_jokers_self?: number | null // Maç Özeti: joker sayısı
  luck_jokers_opp?: number | null
}> {
  try {
    return await req(`/me/match-pr?room_code=${encodeURIComponent(roomCode)}`)
  } catch {
    return { self: null, opponent: null }
  }
}

// ÇAĞIRANIN bu odadaki OTORİTER sonucu (rating + match_result_id). Maç bitişini POLL ile gören
// (rapor ETMEYEN) taraf, rating/PR'ı kendi raporu yerine SUNUCUDAN okur. pending=true -> henüz settle
// olmadı (kısa aralıkla tekrar poll'la). Hata -> pending gibi davran (tekrar dene).
export async function roomResult(code: string): Promise<{
  pending: boolean
  match_result_id?: number
  won?: boolean
  rated?: boolean
  rating_reason?: 'bot' | 'unrated' | 'guest' | 'friendly' | 'casual' | null
  rating_before?: number | null
  rating_after?: number | null
  delta?: number | null
  opponent_rating?: number | null
  score_self?: number | null
  score_opp?: number | null
  match_length?: number
  coins_after?: number | null
}> {
  try {
    return await req(`/me/room-result/${encodeURIComponent(code)}`)
  } catch {
    return { pending: true }
  }
}

// ---- Pozisyon Analizi: GNU Backgammon motoru (sunucu) ----
// PositionAnalyzer "GNU" motorunu secince cagrilir. Tarayicidaki wildbg'ye EK; gnubg sunucuda.
// probs = 6'li DISLAYAN [wn,wg,wb,ln,lg,lb] (wildbg ile ayni) -> mevcut gosterim aynen calisir.
export interface GnuMove {
  notation: string // gnubg hamle notasyonu ("8/5 6/5")
  equity: number // cubeful/EMG equity
  probs: number[] | null // 6'li [wn,wg,wb,ln,lg,lb] (yoksa null)
}
export interface GnuAnalysis {
  engine: string
  gnubgid?: string | null
  probs?: number[] | null // zarsiz: pozisyon degerlendirmesi
  moves?: GnuMove[] | null // zarli: aday hamleler
  cube?: unknown
}
export async function analyzePosition(body: {
  points: number[]
  bar: { white: number; black: number }
  turn: Player
  dice: number[] // [] veya [d1,d2] (cift zar bile [d,d]; gnubg genisletir)
  cube?: { value: number; owner: Player | null }
  score?: { white: number; black: number }
  matchLength?: number
  plies?: number // 0 (hizli) | 2 (derin)
}): Promise<GnuAnalysis> {
  return req<GnuAnalysis>('/analyze-position', {
    method: 'POST',
    body: JSON.stringify(body),
  })
}

// ---- Mat Analiz: yuklenen .mat maci gnubg ile TAM analiz (ozet istatistikler) ----
export interface MatPlayerSummary {
  name: string | null
  blunders: number | null // "very bad" isaretli hamleler
  errors: number | null // "bad" isaretli hamleler
  inaccuracies: number | null // "doubtful" isaretli hamleler
  missedDoubles: number | null
  equityLost: number | null // Error rate (total) EMG
  erPerMove: number | null // Error rate (per move) mEMG
  snowieErrorRate: number | null
  chequerRating: string | null
  cubeRating: string | null
  overallRating: string | null
}
export interface MatStatRow {
  label: string
  values: (string | null)[]
}
export interface MatStatSection {
  title: string
  rows: MatStatRow[]
}
export interface MatAnalysis {
  ok: boolean
  matchLength: number | null
  names: string[] | null
  players: MatPlayerSummary[]
  stats: { sections: MatStatSection[] }
  statistics_match: string // gnubg ham 'show statistics match' metni (detay/yedek)
  plies?: number
}
export async function analyzeMat(mat: string, plies = 2): Promise<MatAnalysis> {
  return req<MatAnalysis>('/analyze-mat', {
    method: 'POST',
    body: JSON.stringify({ mat, plies }),
  })
}

// ---- Mat Analiz FAZ 2: hamle-hamle inceleme (MatchReport görüntüleyici için LogEntry[]) ----
export interface MatReview {
  ok: boolean
  engine?: 'motor' | 'gnubg' // Analizi üreten motor (Task 3/4 ekledi). Yoksa/gnubg: mevcut görünüm.
  error?: string // ok=false && engine='motor' → 'motor-review-missing' | 'motor-review-corrupt'
  matchLength: number | null
  names: string[] | null
  decisions: number
  log: import('./ui/MatchReport').LogEntry[]
  // Maç Özeti şansı (gnubg matchluck; p0=beyaz, p1=siyah). Yoksa/başarısızsa undefined -> '—'.
  luck?: { p0: MatLuckSide; p1: MatLuckSide }
  // OTORİTER PR = gnubg'nin KENDİ Snowie error rate'i (XG-birebir; p0=beyaz, p1=siyah). Verilirse
  // MatReview bunu gösterir (log'dan türetilen şişik PR yerine). pr>100 cap/null -> taraf null olabilir.
  snowie?: { p0: MatSnowieSide | null; p1: MatSnowieSide | null }
  hc?: 'white' | 'black' | null // izleyenin (bu satırın) rengi — client log'suz maçta self/opp hizası
}
export interface MatSnowieSide {
  pr: number // genel PR (gnubg Snowie, XG)
  checker_pr: number | null
  cube_pr: number | null
}
export interface MatLuckSide {
  mwc: number | null // MWC% (şans yüzdesi)
  cost: number | null // luck EMG (equity cost)
  jokers: number | null // joker sayısı
}
export async function reviewMat(mat: string, plies = 2, progressKey?: string): Promise<MatReview> {
  return req<MatReview>('/review-mat', {
    method: 'POST',
    body: JSON.stringify({ mat, plies, progress_key: progressKey }),
  })
}
// Mat Analiz GERÇEK ilerleme poll'u (gnubg /dev/shm'e yazar, backend okur). Analiz bitince/yokken 0/0.
export async function reviewMatProgress(key: string): Promise<{ done: number; total: number }> {
  return req<{ done: number; total: number }>(`/review-mat/progress/${encodeURIComponent(key)}`)
}

// ==================== BASARIMLAR (ACHIEVEMENTS) ====================
export type AchievementTier = 'bronze' | 'silver' | 'gold' | 'diamond' | null
export type AchievementRarity = 'common' | 'uncommon' | 'rare' | 'epic' | 'legendary' | 'mythic'

export interface UnlockedAchievement {
  slug: string
  name: string
  desc: string
  icon: string
  tier: AchievementTier
  rarity: AchievementRarity
  rewardCoin: number
}

export interface AchievementItem {
  slug: string
  category: string
  name: string
  desc: string
  icon: string
  tier: AchievementTier
  rarity: AchievementRarity
  rarityPct: number
  rewardCoin: number
  hidden: boolean
  unlocked: boolean
  unlockedAt: string | null
  progress: number
  target: number
  progressPct: number
}

export interface FeaturedBadge {
  slug: string
  name: string
  icon: string
  desc?: string | null // isim yanı tooltip (üstüne gelince ne olduğu)
  tier: AchievementTier
  rarity: AchievementRarity
}

export interface AchievementCatalog {
  total: number
  unlockedCount: number
  featured: string[]
  items: AchievementItem[]
}

// Giris yapan kullanicinin tam katalogu (progress + rarity + unlock durumu).
export async function fetchAchievements(): Promise<AchievementCatalog> {
  return req('/me/achievements')
}

// Halka acik katalog (Bilgi > Rozetler / misafir). Gizli rozetler '???'.
export async function fetchPublicAchievements(): Promise<{ total: number; items: AchievementItem[] }> {
  return req('/achievements')
}

// Sergilenen (max 3) rozetleri kaydet. Yalniz kazanilmislar kabul edilir.
export async function setFeaturedBadges(slugs: string[]): Promise<{ featured: FeaturedBadge[] }> {
  return req('/me/achievements/featured', { method: 'POST', body: JSON.stringify({ slugs }) })
}

// Henuz animasyon gosterilmemis unlock'lar (doner + backend'de "goruldu" isaretler).
export async function fetchUnseenAchievements(): Promise<{ items: UnlockedAchievement[] }> {
  return req('/me/achievements/unseen')
}

// Profil performans istatistikleri: Medyan Hata Orani (kategori bazli) + WXP/G/M/Kaz%.
export type MedianFilter = 'all' | '7d' | '30d' | '90d' | '1y'
export interface MedianCategory {
  label: string
  median_pr: number | null
  sample_count: number
}
export interface PooledCategory {
  label: string
  pooled_pr: number | null
  decisions: number
}
export interface PerformanceStats {
  median_error_rate: {
    filter: MedianFilter
    categories: Record<string, MedianCategory> // coin,1,3,5,7
  }
  // XG-style HAVUZLANMIS PR (§13): asıl PR metriği (maç PR ortalaması değil, Σloss/Σkarar×500).
  pooled_pr?: {
    filter: MedianFilter
    categories: Record<string, PooledCategory>
  }
  wxp: {
    total: number
    wins: number
    losses: number
    total_matches: number
    win_rate: number
  }
  // Career PR (PR Sıralaması): havuzlanmis kariyer PR + leaderboard uygunlugu.
  career?: {
    pr: number | null
    matches: number
    decisions: number
    min_matches: number
    min_decisions: number
    eligible: boolean
    matches_needed: number
    decisions_needed: number
    cube_pr: number | null // kariyer küp PR (yeterli küp kararı birikince); yoksa null
    cube_decisions: number
    cube_decisions_needed: number // küp PR için gereken ek küp kararı
  }
  // Luck ortalaması: geçmiş maçların gnubg native luck_mwc (MWC%) ortalaması (+ = şanslı). null = veri yok.
  luck?: {
    avg_mwc: number | null
    matches: number
  }
}
export async function performanceStats(period: MedianFilter = 'all'): Promise<PerformanceStats> {
  return req<PerformanceStats>(`/me/performance-stats?period=${period}`)
}

// WXP kategori kirilimi (yalniz kendi): coin/1/3/5/7 -> kazanilan mac + mac basina WXP + toplam.
export interface WxpBreakdownCat {
  key: string // 'coin' | '1' | '3' | '5' | '7'
  wins: number
  per: number // mac basina WXP
  wxp: number // kategori toplam WXP
}
export interface WxpBreakdown {
  total: number
  categories: WxpBreakdownCat[]
}
export async function wxpBreakdown(): Promise<WxpBreakdown> {
  return req<WxpBreakdown>('/me/wxp-breakdown')
}

// Zar Ortalamalari: zar-basina Sen/Rakip kirilimi (decision_analyses).
export type DicePhase = 'all' | 'opening' | 'contact' | 'race'
export interface DiceRoll {
  dice: string // "6-3" (kanonik: buyuk-kucuk)
  n: number // kac kez oynandi
  freq: number // % pay (dagilim; tum zarlar ~%100'e toplanir)
  avgError: number // ortalama equity kaybi (dusuk=iyi)
  avgPip: number | null // ortalama pip
  winRate: number // % (bu tarafin perspektifi)
}
export interface DiceSide {
  sample: number
  openingWinRate: number | null // Acilis Kazanma % (faz filtresinden bagimsiz)
  rolls: DiceRoll[]
}
export interface DiceStats {
  phase: DicePhase
  self: DiceSide
  opponent: DiceSide
}
export async function diceStats(phase: DicePhase = 'all'): Promise<DiceStats> {
  return req<DiceStats>(`/me/dice-stats?phase=${phase}`)
}

// Bir macin tam analiz log'u (JSON string; { hc, log } yapisi). Yoksa null.
export async function matchLogById(id: number): Promise<string | null> {
  const data = await req<{ log: string | null }>(`/me/matches/${id}/log`)
  return data.log
}

// HAKEM=gnubg: bir maçın hamle-hamle analizini GNUBG ile getir (MatchReport'un yediği LogEntry[]).
// Sunucu .mat'i kurup gnubg reviewMatch çalıştırır. Ağır (~saniyeler) -> çağıran loader gösterir.
// ok=false ise (servis yok / log yok) çağıran eski yerel-log yoluna düşebilir.
export async function matchGnubgReview(id: number, plies = 2): Promise<MatReview> {
  // Kullanıcıya görünen endpoint adı 'tavlatv-review' (marka; Network'te gnubg görünmez).
  return req<MatReview>(`/me/matches/${id}/tavlatv-review?plies=${plies}`)
}

// İzleyici MAÇ ÖZETİ: biten odanın "Maç Özeti" verisi (oyuncuların gördüğü AYNI tablo). Herkese
// açık; ağır gnubg review SUNUCUDA bir kez hesaplanıp önbelleklenir -> herkes aynı sonucu alır.
export interface RoomSummary {
  ready: boolean
  log?: import('./ui/MatchReport').LogEntry[]
  names?: string[] | null
  matchLength?: number | null
  luck?: { white: import('./analysis/matchSummary').LuckInfo | null; black: import('./analysis/matchSummary').LuckInfo | null }
  authPr?: { white: import('./analysis/matchSummary').AuthPr | null; black: import('./analysis/matchSummary').AuthPr | null }
  progress?: number | null // PR hazır değilken gerçek analiz yüzdesi (en yavaş taraf); yoksa null → zaman-tahmini
  engine?: 'motor' | 'gnubg' // Task 6 rozeti; motor+motorError → terminal hata
  motorError?: string // motor-review-missing | motor-review-corrupt; set → terminal, poll durur
}
export async function roomSummary(code: string): Promise<RoomSummary> {
  return req<RoomSummary>(`/rooms/${encodeURIComponent(code)}/summary`)
}

// ---- ADİL ZAR v2: oyuncu tohumu ----
// Sunucu tohumu + commit oda KURULURKEN üretilir. Oyuncu kendi rastgele tohumunu ancak commit'i
// GÖRDÜKTEN sonra yollar (poll ?cs= veya roll client_seed) -> sunucu kendi tohumunu oyuncununkine
// göre seçemez. Tohum oda başına localStorage'da tutulur: yenilemede aynı kalır ve maç sonunda
// Zar Kontrol "kendi tohumun hesaba katıldı mı" kontrolünü gösterebilir. Sunucu ilk zardan sonra
// yeni katkı kabul etmez (gönderim idempotent).
const DICE_SEED_KEY = 'tavla.diceSeeds'
const commitSeen = new Set<string>()

// [oda, tohum, oyuncu?] — oyuncu=1: bu cihaz bu odada zar attı (izleyici değil).
function readDiceSeeds(): Array<[string, string, number?]> {
  try {
    const v = JSON.parse(localStorage.getItem(DICE_SEED_KEY) || '[]')
    return Array.isArray(v) ? v : []
  } catch {
    return []
  }
}

// Bu cihazın bu odadaki zar tohumu (16 hex). Yoksa üretir; son 40 oda saklanır.
// asPlayer: zar atan oyuncu çağırır -> Zar Kontrol "kendi tohumun" kontrolünü yalnız ona gösterir.
export function myDiceSeed(code: string, asPlayer = false): string {
  const key = code.toUpperCase()
  const list = readDiceSeeds()
  const hit = list.find(([c]) => c === key)
  if (hit && /^[0-9a-f]{16}$/.test(hit[1]) && (!asPlayer || hit[2] === 1)) return hit[1]
  let seed = hit && /^[0-9a-f]{16}$/.test(hit[1]) ? hit[1] : ''
  if (!seed) {
    const b = new Uint8Array(8)
    crypto.getRandomValues(b)
    seed = Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('')
  }
  const entry: [string, string, number?] = asPlayer || hit?.[2] === 1 ? [key, seed, 1] : [key, seed]
  try {
    localStorage.setItem(DICE_SEED_KEY, JSON.stringify([...list.filter(([c]) => c !== key), entry].slice(-40)))
  } catch {
    /* depolama yoksa yalnız bu oturum */
  }
  return seed
}

// Bu cihazın OYUNCU olarak kullandığı tohum (Zar Kontrol için); yoksa null — yeni ÜRETMEZ.
export function storedDiceSeed(code: string): string | null {
  const hit = readDiceSeeds().find(([c]) => c === code.toUpperCase())
  return hit && hit[2] === 1 ? hit[1] : null
}

// Bu cihazın bu oda için ürettiği tohum (oyuncu bayrağına bakmadan); yoksa null — yeni ÜRETMEZ.
// Açılış uyarısı (donmuş tohumda kendi parçan) bunu kullanır: poll ile gitmiş tohum da sayılır.
export function peekDiceSeed(code: string): string | null {
  const hit = readDiceSeeds().find(([c]) => c === code.toUpperCase())
  return hit && /^[0-9a-f]{16}$/.test(hit[1]) ? hit[1] : null
}

// Poll: since verilirse degismemisse null doner
export async function showRoom(code: string, since?: number): Promise<RoomView | null> {
  const token = getToken()
  const gate = getGate()
  // token=oda kimligi: sunucu poll edenin VARLIK (presence) damgasini tazeler ->
  // terk (poll'u kesme) tespiti calisir; sira sahibi haksiz AFK'dan korunur.
  const params = new URLSearchParams()
  if (since !== undefined) params.set('since', String(since))
  // Commit bu odada görüldüyse (önceki poll) tohumu ekle; izleyiciyse sunucu yok sayar.
  if (commitSeen.has(code.toUpperCase())) params.set('cs', myDiceSeed(code))
  const res = await fetch(`${API_URL}/rooms/${encodeURIComponent(code)}?${params.toString()}`, {
    headers: {
      Accept: 'application/json',
      'X-Room-Token': playerToken(),
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...(gate ? { 'X-Site-Gate': gate } : {}),
    },
  })
  if (res.status === 204) return null
  if (!res.ok) throw new ApiError(res.status, 'Oda hatası')
  const data = await res.json()
  const room = data.room as RoomView
  // Yalnız henüz zar ATILMAMIŞ odada (gönderim penceresi) commit'i "görüldü" işaretle.
  if (room?.dice_commit && room.dice_client_seed == null) commitSeen.add(code.toUpperCase())
  return room
}

// Maci ACIKCA TERK ET (kullanici "cikis/terk" der) -> terk eden kaybeder, rakip kazanir.
// NOT: refresh'te CAGIRMA — sekme kapanma/yenileme ayirt edilemez; yenileyen oyuncu
// haksiz kaybetmesin diye tab-close forfeit'i SUNUCU presence (60sn) ile ele alinir.
// forTournament=true -> turnuva maçına geçiş: mevcut (turnuva dışı) maç NO-CONTEST kapanır
// (kazanan/kaybeden YOK, puan/coin değişmez). Sunucu oyuncunun gerçekten hazır turnuva maçı
// olduğunu doğrular (yoksa normal ABANDON).
export async function leaveRoom(code: string, forTournament = false): Promise<void> {
  try {
    await req(`/rooms/${encodeURIComponent(code)}/leave`, {
      method: 'POST',
      body: JSON.stringify({ token: playerToken(), tournament: forTournament }),
    })
  } catch {
    // en iyi caba: hata olsa da presence yine forfeit eder
  }
}

export async function updateRoom(
  code: string,
  state: unknown,
  status?: 'playing' | 'finished',
): Promise<{ version: number; status: string; clock?: RoomClock | null }> {
  return req(`/rooms/${encodeURIComponent(code)}`, {
    method: 'PUT',
    body: JSON.stringify({ token: playerToken(), state, status }),
  })
}

// ---- Sunucu-otoriter zar + hamle + küp (para maçı güvenliği Faz 2) ----
// Otoriter maç durumu: skor + küp + Crawford SUNUCUDA. İstemci forge edemez.
export interface ServerMatch {
  target: number
  score: { white: number; black: number }
  gameNo: number
  done: boolean
  winner: 'white' | 'black' | null
  cube: { value: number; owner: 'white' | 'black' | null; pending: 'white' | 'black' | null }
  crawford?: boolean
  crawfordDone?: boolean
  opened?: boolean
  turns?: number // bu oyunda tamamlanan tur sayisi (kup hakki: ilk el oynanmadan kup yok)
  // RAKİP ZAR GÖSTERİMİ: son hamlenin zarı (renk+zar) — alıcı istemci poll/push ara durumu
  // kaçırsa bile rakibin ne attığını sırası açılınca kısa gösterir. v = benzersiz hamle kimliği.
  lastMove?: { color: 'white' | 'black'; dice: number[]; v: number } | null
}

// SUNUCU-OTORİTER BOT turu: botun (siyah) sunucuda oynadığı BİR tam tur. İstemci bunu birebir
// canlandırıp loglar. rollState = zar-atılmış tur-başı tahtası (reconstructOppMove için prev);
// state = hamle sonrası tahta; version/match/winner/match_done otoriter sonuç.
export interface BotTurn {
  rollState: GameState
  dice: number[]
  steps: Step[]
  state: GameState
  version: number
  match: ServerMatch
  winner: 'white' | 'black' | null
  match_done: boolean
}

// bot_status: 'played' (bot oynadı), 'unavailable' (gnubg yok -> insan hamlesi korunur, bekle),
// 'idle' (sıra insanda), 'none' (bot başlatıcı değil).
export type BotStatus = 'played' | 'unavailable' | 'idle' | 'none'

// SUNUCU-OTORİTER BOT MAÇI başlat: sunucu p2=bot ile authoritative oda kurar, açılışı sunucuda atar,
// bot başlatıcıysa ilk turu (bot[]) döndürür. slot daima 'p1' (insan beyaz).
export async function createBotRoom(
  name: string,
  level: number,
  target: number,
  rating?: number,
  avatar?: string,
  timeControl?: string,
  clientSeed?: string,
  classic = false, // Klasik Tavla'da bota karsi (kup yok + mars=2)
): Promise<{ room: RoomView; slot: Slot; bot?: BotTurn[]; bot_status?: BotStatus }> {
  return req('/bot/rooms', {
    method: 'POST',
    body: JSON.stringify({
      token: playerToken(),
      name,
      level,
      target,
      rating: rating ?? null,
      avatar: avatar ?? null,
      time_control: timeControl ?? null,
      client_seed: clientSeed ?? null,
      classic,
    }),
  })
}

// Bot dürtme (kurtarma): sıra botta ama senkron sürüş gnubg yokluğunda duraklamışsa tekrar dener.
export async function botNudge(
  code: string,
): Promise<{ state: GameState; version: number; match: ServerMatch; match_done: boolean; bot?: BotTurn[]; bot_status?: BotStatus }> {
  return req(`/rooms/${encodeURIComponent(code)}/bot`, {
    method: 'POST',
    body: JSON.stringify({ token: playerToken() }),
  })
}

// Otoriter oda komutu (zar/hamle/küp/pes). Gecici hatada (ağ kopması, deploy sırasında
// PHP-FPM reload -> 502/HTML sayfa) AYNI gövdeyle (aynı command_id) 1s/2s/4s geri çekilerek
// tekrar dener. Güvenli: sunucu command_id'yi tekil alır; ilk istek aslında işlendiyse tekrar
// deneme kayıtlı cevabı (ya da 409 "command-replayed" -> istemcinin olağan resync'i) alır,
// komut İKİ KEZ uygulanmaz.
const COMMAND_RETRY_DELAYS_MS = [1000, 2000, 4000]
// Oyun komutu (zar/hamle/kup/pes) zaman asimi: saglikli round-trip <1sn (validator timeout 3sn +
// DB). 8sn'de hâlâ cevap yoksa istek STALL'lu -> abort + ayni command_id ile yeniden dene. Boylece
// asili istek "Gonderiliyor..."i sonsuza kilitleyip saati yakmaz.
const GAME_COMMAND_TIMEOUT_MS = 8000

async function roomCommand<T>(code: string, action: string, fields: Record<string, unknown>): Promise<T> {
  const body = JSON.stringify({ token: playerToken(), command_id: newCommandId(), ...fields })
  for (let i = 0; ; i++) {
    try {
      return await req<T>(`/rooms/${encodeURIComponent(code)}/${action}`, { method: 'POST', body }, GAME_COMMAND_TIMEOUT_MS)
    } catch (e) {
      if (!isTransientError(e) || i >= COMMAND_RETRY_DELAYS_MS.length) throw e
      await new Promise((r) => setTimeout(r, COMMAND_RETRY_DELAYS_MS[i]))
    }
  }
}

// Sıradaki oyuncu bir el zar ister. Zar SUNUCUDA (commit-reveal) üretilir; istemci seçemez.
// RE-ROLL ENGELİ: zar zaten verildiyse aynısı döner (reused=true). Oyunun İLK eli = adil
// AÇILIŞ (opening=true, starter=başlayan renk; iki farklı zar, yüksek başlar).
// bot: bot odasında açılış botu başlatıcı yaptıysa botun turu(ları).
export async function serverRoll(
  code: string,
  clientSeed?: string,
  expectedVersion?: number,
): Promise<{ dice: number[]; commit: string | null; version: number; reused: boolean; opening?: boolean; client_seed?: string | null; starter?: 'white' | 'black'; bot?: BotTurn[]; bot_status?: BotStatus; not_turn?: boolean; state?: GameState; match?: ServerMatch }> {
  // İkinci-ekran sinyali: oyuncunun turu (karar penceresi) başladı → birikmiş blur'u sıfırla.
  turnStarted()
  return roomCommand(code, 'roll', { client_seed: clientSeed ?? null, expected_version: expectedVersion ?? null })
}

// İstemci tam-tur step dizisini gönderir; sunucu (Node validator=TS motoru) yasallığı doğrular.
// Yasal → uygulanmış otoriter state + maç skoru döner; yasadışı → 422, doğrulama servisi yok → 503.
// bot: bot odasında insan hamlesi sonrası botun (siyah) senkron oynadığı tur(lar).
export async function serverMove(
  code: string,
  steps: Step[],
  expectedVersion?: number,
): Promise<{ state: GameState; version: number; winner: string | null; match?: ServerMatch; match_done?: boolean; bot?: BotTurn[]; bot_status?: BotStatus }> {
  // İkinci-ekran sinyali: bu turda (zar-sonrası) pencere gizlendi/odak kaybedildi mi? Sunucu
  // match_moves.blurred'a yazar (CheatScan::focusSignal). Destekleyici — kanıt değil.
  return roomCommand(code, 'move', { steps, expected_version: expectedVersion ?? null, blurred: consumeBlur() })
}

// CANLI hamle önizlemesi (cosmetic): sıradaki oyuncu her adım/geri-almada o anki tam-tur step
// dizisini yollar -> rakip poll'da okuyup adım adım animasyonla görür. Otorite DEĞİL; hata sessiz
// yutulur (görsel katman oyunu bloklamamalı). Boş steps = önizlemeyi temizle (tur bitti/başladı).
export async function postLive(code: string, steps: Step[], turn: Player, seq: number): Promise<void> {
  try {
    await req(`/rooms/${encodeURIComponent(code)}/live`, {
      method: 'POST',
      body: JSON.stringify({ token: playerToken(), steps, turn, seq }),
    })
  } catch {
    /* cosmetic — yut */
  }
}

// Küp teklifi (sıra sahibi, zar atmadan önce). Sunucu kuralları doğrular (sıra/sahiplik/Crawford).
export async function serverCubeOffer(code: string, expectedVersion?: number): Promise<{ match: ServerMatch; version: number }> {
  return roomCommand(code, 'cube/offer', { expected_version: expectedVersion ?? null })
}

// Küp yanıtı: take (×2 + küp bana) veya drop (pes). Sunucu skoru/küpü günceller.
export async function serverCubeRespond(
  code: string,
  action: 'take' | 'drop',
  expectedVersion?: number,
): Promise<{ match: ServerMatch; action: string; version: number; match_done: boolean; winner?: string; bot?: BotTurn[]; bot_status?: BotStatus; not_turn?: boolean; state?: GameState }> {
  return roomCommand(code, 'cube/respond', { action, expected_version: expectedVersion ?? null })
}

// Pes et (resign): rakip mevcut küp değerinde kazanır. Sunucu maç bitişini yönetir.
// resignType: 'single' | 'gammon' | 'backgammon' — sunucu küp × çarpan (1/2/3) uygular (merkezi kural).
export async function serverResign(
  code: string,
  resignType: 'single' | 'gammon' | 'backgammon' = 'single',
  expectedVersion?: number,
): Promise<{ state: GameState; match: ServerMatch; winner: string; version: number; match_done: boolean }> {
  return roomCommand(code, 'resign', { resign_type: resignType, expected_version: expectedVersion ?? null })
}

// ---- Maç kaydı (hamle+zar logu) ----
// Oyun tarayıcıda çalıştığı için TÜM maçlar (pvb/online/local) burada loglanır: istemci KENDİ
// turlarını kendi slot kolonuna yazar (online'da iki oyuncu p1/p2, pvb'de tek istemci hepsi).
// Açık uç (misafir dostu); en iyi çaba — başarısızlıkta oyun akışı ETKİLENMEZ.
export interface GameLogTurn {
  g: number // oyun no (maç içinde)
  s: number // sıra (turnsPlayed anındaki değer — iki istemci arasında ortak)
  p: 'W' | 'B' // renk
  d: string // zar "6-5" / "6-6-6-6"
  m: string // hamle notasyonu "24/18 13/8" / "pas" (kup/bitiş için açıklama)
  o?: number // aynı seq içinde ikincil sıra (kup < hamle < bitiş); varsayılan 0
  k?: 'cube' | 'end' // tür: kup kararı / oyun sonu (yoksa normal hamle)
}
export interface GameLogPayload {
  uid: string
  slot: Slot
  mode: 'pvb' | 'online' | 'local'
  /** Online kayıt yazımında oda koltuğunu doğrulayan guest capability. */
  token?: string
  target: number
  p1_name?: string | null
  p2_name?: string | null
  status?: 'playing' | 'finished'
  winner?: 'white' | 'black' | null
  score?: { white: number; black: number } | null
  events: GameLogTurn[]
}
// ---- Maç kaydı kuyruğu (idempotent retry) ----------------------------------
// Başarısız gönderimler localStorage'da tutulur; mount/online/başarılı-gönderim
// anında yeniden denenir. Backend idempotent (uid firstOrCreate + slot kolonu
// üzerine yaz + winner/score/status yalnız verilirse) -> tekrar göndermek GÜVENLİ.
// Anahtar uid+slot: aynı maç-slot için yalnız EN YENİ payload saklanır (dedup).
const GAMELOG_QUEUE_KEY = 'tavla.gamelog.queue'
const GAMELOG_QUEUE_MAX = 40 // en fazla bu kadar bekleyen (uid+slot) tut

type GameLogQueue = Record<string, GameLogPayload>

function readGameLogQueue(): GameLogQueue {
  try {
    const raw = localStorage.getItem(GAMELOG_QUEUE_KEY)
    return raw ? (JSON.parse(raw) as GameLogQueue) : {}
  } catch {
    return {}
  }
}
function writeGameLogQueue(q: GameLogQueue): void {
  try {
    localStorage.setItem(GAMELOG_QUEUE_KEY, JSON.stringify(q))
  } catch {
    // kota/erişim hatası -> sessiz
  }
}
function enqueueGameLog(payload: GameLogPayload): void {
  const q = readGameLogQueue()
  const key = `${payload.uid}:${payload.slot}`
  delete q[key] // en yeni girdiyi SONA taşı (insertion order = yaşlanma sırası)
  q[key] = payload
  const keys = Object.keys(q)
  if (keys.length > GAMELOG_QUEUE_MAX) {
    for (const k of keys.slice(0, keys.length - GAMELOG_QUEUE_MAX)) delete q[k]
  }
  writeGameLogQueue(q)
}

// Bekleyen tüm kayıtları yeniden dener; başarılı olanları kuyruktan siler.
let gameLogFlushing = false
export async function flushGameLogQueue(): Promise<void> {
  if (gameLogFlushing) return
  gameLogFlushing = true
  try {
    const q = readGameLogQueue()
    const keys = Object.keys(q)
    if (!keys.length) return
    for (const k of keys) {
      try {
        await req('/game-logs', { method: 'POST', body: JSON.stringify(q[k]) })
        delete q[k]
      } catch {
        // hâlâ başarısız -> kuyrukta kalsın, sonraki tetiklemede tekrar denenir
      }
    }
    writeGameLogQueue(q)
  } finally {
    gameLogFlushing = false
  }
}

// KANONİK XG .mat'i sunucudan al (merged game_logs -> MatFromLog). Client "Dışa Aktar"
// önce bunu dener -> AYNI maç DAİMA AYNI çıktı (tek kaynak). Kayıt yoksa 404 -> yerel fallback.
export async function fetchGameLogMat(uid: string): Promise<{ mat: string; filename: string }> {
  return req<{ mat: string; filename: string }>(`/game-logs/${encodeURIComponent(uid)}/mat`, {
    headers: { 'X-Room-Token': playerToken() },
  })
}

// Maç Analizleri "Dışa aktar": bir maçın KANONİK .mat'ini DB maç id'siyle (sahiplik kontrollü)
// çeker. match_results.log -> matText() (gnubg review ile aynı kaynak) -> her maç için tek dosya.
export async function fetchMatchMat(matchId: number): Promise<{ mat: string; filename: string }> {
  return req<{ mat: string; filename: string }>(`/me/matches/${matchId}/mat`)
}

// Maç kaydını gönderir (en iyi çaba). keepalive=true -> sayfa kapanırken/gizlenirken
// tarayıcı isteği unload sonrası bile teslim eder. Başarısızsa idempotent kuyruğa alınır.
export async function submitGameLog(
  payload: GameLogPayload,
  opts: { keepalive?: boolean } = {},
): Promise<void> {
  try {
    const body = payload.mode === 'online' && !payload.token
      ? { ...payload, token: playerToken() }
      : payload
    await req('/game-logs', {
      method: 'POST',
      body: JSON.stringify(body),
      keepalive: opts.keepalive,
    })
    // Ağ geri gelmiş olabilir: başarılı normal gönderimde bekleyen kuyruğu da boşalt.
    if (!opts.keepalive) void flushGameLogQueue()
  } catch {
    // en iyi çaba: yazılamazsa oyun akışını bozma; idempotent kuyruğa al, sonra dene.
    enqueueGameLog(payload)
  }
}

// Sohbet mesaji gonder -> guncel mesaj listesini doner
// Küfür yaptırımı: küfür tespitinde `warning` döner (maskeli mesaj iletilir); konuşma yasaklıysa
// 403 {error:'muted',muted_seconds,level} -> ApiError.data'da. chatMuteFromError ile okunur.
export interface ChatWarning {
  level: number
  label: string // '24h' | '1w' | '1mo' | '1y'
  until: string
  seconds: number
}
export function chatMuteFromError(e: unknown): { seconds: number; level: number } | null {
  if (!(e instanceof ApiError) || e.status !== 403) return null
  const d = e.data as { error?: string; muted_seconds?: number; level?: number } | undefined
  if (d?.error !== 'muted') return null
  return { seconds: d.muted_seconds ?? 0, level: d.level ?? 0 }
}
export async function sendChat(code: string, text: string): Promise<{ messages: ChatMsg[]; warning?: ChatWarning | null }> {
  return req(`/rooms/${encodeURIComponent(code)}/chat`, {
    method: 'POST',
    body: JSON.stringify({ token: playerToken(), text }),
  })
}

// SOHBETI AC/KAPA: oyun menusu "Sohbeti Kapat". off=true kapatir (iki taraf da yazamaz),
// off=false acar (yalniz kapatan slot acabilir). Donus: guncel chat_off_by.
export async function toggleChat(code: string, off: boolean): Promise<{ chat_off_by: Slot | null }> {
  return req(`/rooms/${encodeURIComponent(code)}/chat-toggle`, {
    method: 'POST',
    body: JSON.stringify({ token: playerToken(), off }),
  })
}

// KÜFÜR ŞİKAYETİ: o anki son 10 sohbet satırı (sunucu tarafında çekilir) + taraflar yönetime kaydedilir.
export async function reportChat(code: string): Promise<{ ok: boolean; duplicate?: boolean }> {
  return req(`/rooms/${encodeURIComponent(code)}/report-chat`, {
    method: 'POST',
    body: JSON.stringify({ token: playerToken() }),
  })
}

// Canlı maç İZLEME presence: izleyici. name -> giriş yoksa misafir adı. leave -> kaydı sil (sekme kapanışı).
export interface RoomViewer {
  name: string
  id?: number | null // isim yaninda rol kalkani (RoleBadge) icin; misafir=null
  avatar?: string | null
  frame?: string | null
}
export async function watchRoom(
  code: string,
  name?: string,
  leave = false,
): Promise<{ viewers: RoomViewer[]; count: number }> {
  return req(`/rooms/${encodeURIComponent(code)}/watch`, {
    method: 'POST',
    body: JSON.stringify({ token: playerToken(), name, leave }),
  })
}

// YÖNETİCİ: izlenen canlı maçta bir oyuncuyu HÜKMEN attırır (atılan kaybeder + puan kaybı,
// rakip kazanır). Yalnız admin: backend 'admin' middleware yetkisizse 403 fırlatır.
export async function adminForfeitRoom(
  code: string,
  loserUserId: number,
  reason?: string,
): Promise<{ ok: boolean; winner?: 'white' | 'black'; loser_user_id?: number }> {
  return req(`/rooms/${encodeURIComponent(code)}/admin-forfeit`, {
    method: 'POST',
    body: JSON.stringify({ loser_user_id: loserUserId, reason: reason || undefined }),
  })
}

// ---- Şans Çarkı (Lucky Wheel) ----
// Kazananı DAİMA sunucu belirler (weighted random). Frontend yalnız animasyon gösterir.

export interface WheelReward {
  id: number
  name: string
  description: string | null
  type: string
  amount: number
  icon: string
  sliceColor: string
  textColor: string
  probability: number | null // yalnız admin "yüzdeyi göster" açıksa dolu
}

export interface WheelState {
  enabled: boolean
  ready: boolean
  settings: {
    animationDuration: number
    showProbability: boolean
    freeSpinsPerDay: number
    requireLogin: boolean
    spinCost?: number
  }
  rewards: WheelReward[] // LİSTE sırası (admin sort — SABİT)
  wheelOrder?: number[] // ÇARK dilim dizilişi: reward id sırası ("Çarkı Karıştır"). Yoksa rewards sırası.
  sliceCount: number
  remainingSpins: number
  bonusSpins: number
  nextFreeSpinAt: string | null
  cooldownSeconds: number
  coins: number
  spinCost?: number // ücretsiz/bonus hak bitince coin ile çevirme bedeli (0 = kapalı)
  nextSpinPaid?: boolean
}

export interface WheelSpinReward {
  id: number
  name: string
  type: string
  amount: number
  reference_id: string | null
  icon: string | null
  slice_color: string | null
  text_color: string | null
  description: string | null
}

export interface WheelSpinResult {
  success: boolean
  reward: WheelSpinReward
  winningRewardId: number
  remainingSpins: number
  bonusSpins: number
  nextFreeSpinAt: string | null
  coins: number
  spinCost?: number
  nextSpinPaid?: boolean
  paid?: boolean
  user: ServerUser
}

// Çark durumu (ödüller, kalan hak, ayarlar). Misafir de görebilir (çevirmek giriş ister).
export async function getLuckyWheel(): Promise<WheelState> {
  return req<WheelState>('/lucky-wheel')
}

// Güvenli çevirme: sonuç sunucuda seçilir; dönen winningRewardId'e animasyon yapılır.
export async function spinLuckyWheel(): Promise<WheelSpinResult> {
  return req<WheelSpinResult>('/lucky-wheel/spin', { method: 'POST', body: '{}' })
}

// Hata Bildir: sağ kenar formundan gönderilen kullanıcı hata bildirimi. HALKA AÇIK
// (misafir de gönderebilir); giriş yapmışsa req() Bearer token'ı ekler, sunucu kullanıcıyı
// otomatik ilişkilendirir. Ekran görüntüsü base64 data-URL olarak gönderilir (opsiyonel).
export interface BugReportInput {
  message: string
  page?: string | null
  url?: string | null
  name?: string | null
  email?: string | null
  screenshot?: string | null // data:image/...;base64,...
}
export async function reportBug(input: BugReportInput): Promise<{ ok: boolean; id: number }> {
  return req<{ ok: boolean; id: number }>('/bug-report', {
    method: 'POST',
    body: JSON.stringify(input),
  })
}

// --- Soru Maratonu (anonim skor tabelası) ---
export interface QuizLeaderRow {
  rank: number
  nickname: string
  score: number
  correct_count: number
}

// Ayrı rekor tabloları: pul/küp (Soru Maratonu) + 4 eğitim yarışması (Doğru Hamle mi? / Zamana Karşı / Küp Kararı / Tek Can).
export type QuizMode = 'checker' | 'cube' | 'judge' | 'time' | 'cube3' | 'tekcan'
export async function submitQuizScore(nickname: string, score: number, correct_count: number, mode: QuizMode = 'checker'): Promise<{ rank: number }> {
  return req<{ ok: boolean; rank: number }>('/quiz-marathon/score', {
    method: 'POST',
    body: JSON.stringify({ nickname, score, correct_count, mode }),
  })
}

export async function quizLeaderboard(limit = 20, mode: QuizMode = 'checker'): Promise<QuizLeaderRow[]> {
  const data = await req<{ players: QuizLeaderRow[] }>(`/quiz-marathon/leaderboard?limit=${limit}&mode=${mode}`)
  return data.players ?? []
}
