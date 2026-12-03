import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import './fonts.css' // self-hosted Google Fonts (Spectral+Outfit); 3. taraf fonts.gstatic yok
import './index.css'
import App from './App.tsx'
import DevVideoReview from './ui/DevVideoReview.tsx' // DEV: ?dev=vr ile VideoReview harness
import LocalVideoReview from './ui/LocalVideoReview.tsx' // DEV: ?local=vr ile LOKAL video düzelt (label_server 8750)
// shadcn/ui + Tailwind katmani App.css'ten SONRA yuklenir (utility'ler oncelikli olsun)
import './shadcn.css'
import { LangProvider } from './i18n.tsx'
import { ErrorBoundary } from './ui/ErrorBoundary.tsx'
import { ToastProvider } from './ui/Toast.tsx'
import { TopRanksProvider } from './topRanks.tsx'
import { RolesProvider } from './roles.tsx'
import { RanksProvider } from './rankProvider.tsx'
import { TeamTagsProvider } from './teamTags.tsx'
import { PresenceProvider } from './presence.tsx'
import GatePrompt from './ui/GatePrompt.tsx'
import PullToRefresh from './ui/PullToRefresh.tsx'
import UpdateBanner from './ui/UpdateBanner.tsx'
import InstallPrompt from './ui/InstallPrompt.tsx'
import OfflineBanner from './ui/LoadError.tsx'
import { applyCachedRankThresholds, initRankThresholds } from './rankConfig.ts'
import { installAutoUpdate } from './autoUpdate.ts'
import { installScrollRestore } from './scrollRestore.ts'
import { BRAND } from './brand.ts'

// Çoklu-domain: ana sayfa statik servis edildiğinden (DirectoryIndex) server-side marka
// enjeksiyonu '/' için garanti değil. İstemci marka düzeltmesi: dil, PWA manifest, apple başlık,
// og:site_name — ziyaret edilen domaine göre. tavlatv.com'da no-op (statik değerler zaten doğru).
try {
  document.documentElement.lang = BRAND.locale
  document.querySelector('link[rel="manifest"]')?.setAttribute('href', BRAND.manifest)
  document.querySelector('meta[name="apple-mobile-web-app-title"]')?.setAttribute('content', BRAND.name)
  document.querySelector('meta[property="og:site_name"]')?.setAttribute('content', BRAND.name)
} catch {
  /* yok */
}

// Rutbe esikleri (admin: Ayarlar > Rating Ayar) onbellekten SENKRON uygulanir -> ilk boyamada
// dogru rutbe gorunur, esik degisiminde "yanlis rozet" flash'i olmaz.
applyCachedRankThresholds()

// Sayfa yenilemede kaldığın kaydırma konumuna dön (içerik geç yüklense bile).
installScrollRestore()

// Kurulu PWA (standalone) isareti: CSS'te `.is-standalone` ile yalniz uygulamada gorunen ogeler
// (orn. sayfa basi "Geri"). display-mode medya sorgusu eski iOS'ta yok -> navigator.standalone da.
try {
  if (
    window.matchMedia?.('(display-mode: standalone)').matches ||
    (navigator as unknown as { standalone?: boolean }).standalone === true
  ) {
    document.documentElement.classList.add('is-standalone')
  }
} catch {
  /* yok */
}

// APK beyaz-ekran tanisi: React 19 kok hata kancalari. Kok SESSIZCE unmount olunca (hicbir
// ErrorBoundary yakalamazsa React tum agaci söker -> #root cocuk=0, window.onerror bazen
// tetiklenmez) gercek hata/stack'i index.html'deki tani ekranina yaz -> fotograflanip teshis
// edilebilsin. Web'de __tavlaDiag no-op (yalniz Capacitor WebView'de gorunur).
const __diag = (window as unknown as { __tavlaDiag?: (s: string) => void }).__tavlaDiag
function reportRootError(label: string, error: unknown, info?: { componentStack?: string }) {
  const e = error as { stack?: string; message?: string } | null
  __diag?.(label + ': ' + ((e && (e.stack || e.message)) || String(error)) + (info?.componentStack ? '\n' + info.componentStack : ''))
}

const __devVR = import.meta.env.DEV && new URLSearchParams(location.search).get('dev') === 'vr'
const __localVR = import.meta.env.DEV && new URLSearchParams(location.search).get('local') === 'vr'

createRoot(document.getElementById('root')!, {
  onUncaughtError: (error, info) => reportRootError('REACT UNCAUGHT', error, info),
  onCaughtError: (error, info) => reportRootError('REACT CAUGHT', error, info),
}).render(
  __localVR ? (
    <StrictMode>
      <LangProvider>
        <LocalVideoReview />
      </LangProvider>
    </StrictMode>
  ) : __devVR ? (
    <StrictMode>
      <LangProvider>
        <DevVideoReview />
      </LangProvider>
    </StrictMode>
  ) : (
  <StrictMode>
    <ErrorBoundary>
      <LangProvider>
        <ToastProvider>
          <TopRanksProvider>
           <RolesProvider>
            <TeamTagsProvider>
            <PresenceProvider>
            <RanksProvider>
              <App />
              {/* Kapali test sifre kapisi: normalde gorunmez, /api 401 {gate} gelince acilir */}
              <GatePrompt />
              {/* Mobil "aşağı çek-yenile" (native PTR sabit-kabukta çalışmaz) */}
              <PullToRefresh />
              {/* Güncelleme istemi: OTOMATİK değil — admin panelden "Güncelleme Bildir"e basınca
                  (update_nonce artınca) görünür. Kendiliğinden reload YOK; kullanıcı "Güncelle"ye basar. */}
              <UpdateBanner />
              {/* "TavlaTv'yi yükle" (PWA): standalone/maç/yakın-zamanda-kapatıldıysa görünmez */}
              <InstallPrompt />
              {/* Bağlantı koptuğunda üstte ince "Çevrimdışısın" şeridi (geri gelince kısa bildirim) */}
              <OfflineBanner />
            </RanksProvider>
            </PresenceProvider>
            </TeamTagsProvider>
           </RolesProvider>
          </TopRanksProvider>
        </ToastProvider>
      </LangProvider>
    </ErrorBoundary>
  </StrictMode>
  )
)

// BAYAT BUNDLE ÇÖZÜMÜ: yeni deploy'u algıla; kendiliğinden YENİLEME -> güvenli anda UpdateBanner
// ile "yeni sürüm var, güncelleyin" de. Reload yalnız kullanıcı "Güncelle"ye basınca olur.
installAutoUpdate()

// Not: Google Ads etiketi (AW-18472158080) artik index.html <head>'de SABIT (cerez-onayindan
// bagimsiz, Google Ads algilayabilsin). Eski panel-dinamik initGoogleTag() kaldirildi (cift-yukleme).

// Rutbe esiklerini sunucudan tazele (degisirse acik ekranlar yeniden render olur).
void initRankThresholds()

// PWA: service worker'i kaydet (yuklenebilir + cevrimdisi). Sadece prod'da.
if ('serviceWorker' in navigator && import.meta.env.PROD) {
  window.addEventListener('load', () => {
    // /service-worker.js = Laravel route (no-store header; bkz web.php). Static /sw.js nginx'te
    // Cloudflare tarafından 4sa cache'leniyordu -> yeni SW geç ulaşıyordu. No-store ile anında güncel.
    navigator.serviceWorker.register('/service-worker.js').catch(() => {
      /* SW kaydi basarisiz -> uygulama normal calisir */
    })
  })
}
