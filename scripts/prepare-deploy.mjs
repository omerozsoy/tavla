// React'i derleyip Laravel'in public/ klasorune kopyalar (tek-domain deploy).
// Laravel'in index.php ve .htaccess dosyalarina DOKUNMAZ.
// Kullanim: node scripts/prepare-deploy.mjs
import { cpSync, existsSync, rmSync, readdirSync, statSync, readFileSync, writeFileSync } from 'node:fs'
import { execSync } from 'node:child_process'

// rolldown-vite .vite cache'i bazen DEGISEN kaynak modulu stale servis ediyor -> commit'lenen
// dist eski kod iceriyor, CI kaynaktan temiz derledigi icin YAKALAMAZ, canliya sessizce stale
// gider (2026-11-16: acilis dagitim degisikligi stale chunk'la deploy edildi). Build ONCESI cache'i
// temizle -> deploy her zaman guncel kaynagi yansitir. ponytail: ucuz, deploy-butunlugu icin sart.
console.log('0) vite cache temizleniyor (stale-modul deploy tuzagi onleme)…')
rmSync('node_modules/.vite', { recursive: true, force: true })
rmSync('node_modules/.vite-temp', { recursive: true, force: true })

console.log('1) React derleniyor…')
// Vite/rolldown büyük bundle'da V8 varsayılan heap'ini (~2-4GB) aşıp OOM (exit 134) veriyordu.
// ponytail: sabit 8GB heap, build daha da büyürse artır.
execSync('npm run build', {
  stdio: 'inherit',
  env: { ...process.env, NODE_OPTIONS: `${process.env.NODE_OPTIONS ?? ''} --max-old-space-size=8192`.trim() },
})

const dest = 'backend/public'
console.log('2) dist -> backend/public kopyalaniyor (ADDITIVE)…')

// ADDITIVE DEPLOY: eski hash'li asset'ler (assets/*, models/*) SILINMEZ. cpSync varsayilan
// force:true ile ayni isimdekileri (index.html vb.) uzerine yazar, YENI hash'li chunk'lari
// ekler, ESKI hash'li chunk'lari KORUR. Neden: deploy sonrasi sekmesi acik kullanicinin
// tarayicisi hala eski chunk'i (lazy import) ister; dosya dururse ChunkLoadError OLMAZ, "bir
// seyler ters gitti" flash + otomatik reload gerekmez. (Bkz ErrorBoundary chunk fix + memory
// ters-gitti-chunk-flash.) Bedeli: backend/public/assets zamanla buyur -> gerekince ELLE
// budanabilir (cok eski, artik referans edilmeyen hash'ler). rmSync KASITLI kaldirildi.

// Sadece frontend ciktilarini kopyala (.htaccess ve index.php haric); index.html DAIMA
// ustune yazilir (en guncel giris) — cpSync force:true.
for (const item of [
  'index.html',
  'favicon.svg',
  'icons.svg',
  'robots.txt',
  'sitemap.xml',
  'og-image.png', // sosyal paylasim karti (OG/Twitter)
  'manifest.webmanifest',
  'turkiye.svg', // kulüp rehberi haritası (statik)
  'sw.js',
  'icon-192.png',
  'icon-512.png',
  'apple-touch-icon.png', // iOS ana ekran ikonu (180x180)
  'tavlatv-logo.png', // marka logosu — acik tema (gri harf)
  'tavlatv-logo-dishi2.png', // marka logosu — koyu tema disi (beyaz harf, acik logoyla esit boyut)
  'takimlar-ligi-logo.png', // Takimlar Ligi sezon rozeti (TeamsView SeasonBanner)
  'super-lig-logo.png', // TavlaTV Super Lig sezon rozeti (LeagueView sezon basligi)
  'iyzico-band.svg', // footer "iyzico ile Öde" kabul-kartı bandı
  'iyzico-band.png', // ^ raster yedek
  'pay-visa-mastercard.png', // footer ödeme rozeti: Visa + Mastercard
  'assets',
  'models',
  'fonts', // self-hosted Google Fonts woff2 (Spectral+Outfit); src/fonts.css -> /fonts/*.woff2
  'flags', // ulke bayraklari (circle-flags, CountryFlag -> /flags/xx.svg)
  'checker-demo.html', // animasyon demo (gecici)
  'dice-demo.html', // animasyon demo (gecici)
]) {
  const src = `dist/${item}`
  if (existsSync(src)) cpSync(src, `${dest}/${item}`, { recursive: true })
}

// 3) RETENTION: additive deploy orphan'lari sinirsiz birikiyordu (577 eski index-*.js, ~1.3GB
// git'e commit'li -> clone/CI sisiyordu). dist/assets = BU build'in TAM seti (emptyOutDir ile temiz).
// backend/public'te olup dist'te OLMAYAN = orphan. KRITIK: content-hash + additive'de degismeyen
// bir chunk HALA referansli olabilir -> ONLY dist'te-yok olani aday al (dist'tekine ASLA dokunma).
// Yas sinyali = ORPHAN DAMGASI (manifest). Bir chunk bu build'in current setinden ILK kez
// cikinca "o an" damgalanir; budama DAMGA yasina gore = "current'tan cikistan 7 gun" (= sekmenin
// o chunk'a referans vermeyi birakmasindan sonraki gercek pencere). Eski yontem git-author zamaniydi:
// o "ILK deploy'dan 7 gun" demekti -> uzun sure stabil kalip sonra degisen bir chunk, onu yeni
// yuklemis sekmeye ~0 grace biraktirabiliyordu. (Backstop yine ErrorBoundary chunk self-heal reload;
// grace yalniz flash SIKLIGINI dusurur.) mtime guvenilmez (cpSync/git-checkout sifirlar), committer
// -time rebase'de resetlenir -> kalici manifest tek dogru sinyal.
// Manifest backend/public icinde -> mevcut `git add backend/public` ile commit'lenir, sonraki deploy
// (baska makine/CI) ayni damgalari gorur. Icerik = {"assets/Foo-hash.js": orphanUnixSec}; zararsiz
// (dosya adlari zaten public). Prune dongusu yalniz assets/+models/ tarar -> manifest'in kendisi
// (ust-dizin dotfile) taranmaz. ILK CALISMADA manifest yok -> tum mevcut orphan'lar SIMDI damgalanir
// (hicbiri bu deploy'da silinmez; taze 7-gun kirasi) = guvenli gecis.
const GRACE_DAYS = 7
const nowSec = Math.floor(Date.now() / 1000)
const cutoffSec = nowSec - GRACE_DAYS * 86_400
const MANIFEST = `${dest}/.deploy-orphans.json`
console.log(`3) orphan asset'ler budaniyor (dist'te yok + orphan-damgasi >${GRACE_DAYS}gun)…`)
let orphanAt = {}
try { orphanAt = JSON.parse(readFileSync(MANIFEST, 'utf8')) } catch { /* ilk kez / bozuk -> bos */ }
const nextOrphanAt = {} // yalniz HALA-orphan (silinmeyen) girdiler tasinir -> manifest sinirsiz buyumez
for (const dir of ['assets', 'models']) {
  const liveDir = `${dest}/${dir}`
  if (!existsSync(liveDir)) continue
  const current = existsSync(`dist/${dir}`) ? new Set(readdirSync(`dist/${dir}`)) : new Set()
  let pruned = 0
  let bytes = 0
  for (const name of readdirSync(liveDir)) {
    if (current.has(name)) continue // bu build'in cikti seti -> KORU + damgayi dusur (orphan degil)
    const rel = `${dir}/${name}`
    const p = `${liveDir}/${name}`
    const st = statSync(p)
    if (!st.isFile()) continue
    const since = orphanAt[rel] ?? nowSec // ilk kez orphan goruldu -> SIMDI damgala (bu deploy'da SILME)
    if (since < cutoffSec) { // damga >7gun once -> gercekten bayat, SIL
      bytes += st.size
      rmSync(p, { force: true })
      pruned++
    } else {
      nextOrphanAt[rel] = since // hala grace icinde -> damgayi koru
    }
  }
  if (pruned) console.log(`   budandi ${dir}/: ${pruned} orphan, ${(bytes / 1_048_576).toFixed(0)}MB geri kazanildi`)
}
writeFileSync(MANIFEST, JSON.stringify(nextOrphanAt))

console.log('✓ Hazir. backend/ klasorunu Plesk\'e yukleyip document root = backend/public yap.')

// SIK HATA: derlenmis cikti backend/public'e kopyalanir ama COMMIT edilmezse canli
// site sessizce eski kalir (deploy.sh frontend build ETMEZ). Degisiklikleri goster +
// commit hatirlat ki bu tuzak fark edilsin.
try {
  const changed = execSync('git status --short backend/public', { encoding: 'utf8' }).trim()
  if (changed) {
    console.log('\n⚠ backend/public altinda commit BEKLEYEN degisiklikler var:')
    console.log(changed)
    console.log('\n→ Canliya almak icin: git add backend/public && git commit && git push')
    console.log('  (Plesk git pull + deploy.sh calisacak. Commit unutulursa site DEGISMEZ.)')
  } else {
    console.log('\nℹ backend/public degismedi (yeni derleme oncekiyle ayni ya da zaten commit\'li).')
  }
} catch {
  // git yoksa/uygun degilse sessiz gec — kopyalama zaten tamamlandi.
}
