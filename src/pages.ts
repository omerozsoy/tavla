import type { IconName } from './ui/Icon'

/**
 * MERKEZI SAYFA KAYDI — tek kaynak. Menu ogeleri, URL slug'lari, aktif vurgu ve
 * derin-link parse'i HEP buradan turetilir. Yeni menu sayfasi eklemek: buraya bir
 * giris + App'te ilgili state binding'i (open/isOpen) — slug/menu/vurgu otomatik.
 *
 * NOT: Oyun akisi (home/setup/online/game) BURAYA GIRMEZ — onlar sayfa degil, oyun durumu.
 */

export type MenuGroup = 'play' | 'klassik' | 'league' | 'compete' | 'fun' | 'lessons' | 'content' | 'tools' | 'account' | 'info'

export interface PageDef {
  key: string // aktif-vurgu + binding anahtari
  slug: string // URL yolu (/slug)
  labelKey: string // i18n anahtari (menu etiketi)
  icon: IconName
  group: MenuGroup
  gate?: 'user' | 'premium' // menude gorunurluk kosulu (yoksa herkese)
  hideInGame?: boolean // oyun ekraninda menude gizle
  inMenu?: boolean // false ise sol menude gorunmez (yalnizca routable). Varsayilan true.
}

// Sira = menude gorunum sirasi. Ardisik ayni-grup ogeleri tek blok olur; her blogun
// ustune MENU_GROUP_LABELS'tan gorunur baslik cizilir (SideMenu). Grup sirasi = OYNA,
// YARISMA, EGLENCE, KESFET, ARACLAR, HESAP, Bilgi.
export const PAGES: PageDef[] = [
  // --- OYNA: oyun baslatma ---
  { key: 'solo', slug: 'tek-oyun', labelKey: 'menu.solo', icon: 'coins', group: 'play', hideInGame: true },
  { key: 'match', slug: 'yeni-oyun', labelKey: 'menu.match', icon: 'chart-bar-popular', group: 'play', hideInGame: true },
  { key: 'aiGame', slug: 'yz-ile-oyna', labelKey: 'menu.aiGame', icon: 'robot-face', group: 'play', hideInGame: true },
  { key: 'playFriend', slug: 'arkadasinla-oyna', labelKey: 'menu.playFriend', icon: 'users', group: 'play', hideInGame: true },
  // Bireysel Düello: çevrimiçi oyuncuyu puansız 1/3/5 düelloya davet et + 3 sekmeli sıralama.
  { key: 'duel', slug: 'duello', labelKey: 'menu.duel', icon: 'sword', group: 'play', hideInGame: true },

  // --- KLASIK TAVLA OYNA: ayrı ana dal (Modern Tavla Oyna'nın ALTINDA). Küp yok + mars=2.
  // İKİ öğe: Arkadaşınla Oyna (klasik davet/oda) + Yapay Zeka ile Oyna (klasik bot).
  { key: 'klassikFriend', slug: 'klasik-arkadasinla-oyna', labelKey: 'menu.playFriend', icon: 'users', group: 'klassik', hideInGame: true },
  { key: 'klassikAi', slug: 'klasik-yapay-zeka', labelKey: 'menu.aiGame', icon: 'robot-face', group: 'klassik', hideInGame: true },

  // --- TURNUVALAR: rekabet + sosyal (Takımlar + Tavla Ligi bu grupta — ayrı başlıklar kaldırıldı) ---
  { key: 'tournaments', slug: 'online-turnuvalar', labelKey: 'menu.tournaments', icon: 'trophy', group: 'compete' },
  // Türkiye Online Tavla Ligi: canli "Turnuvalar" grubu = info (admin tournaments+leaderboard'i
  // oraya tasimis; compete grubu DB'de visible=false=gizli). Online Turnuvalar'in HEMEN ALTINDA
  // olmasi icin DB'de league satiri var (group=info, sort=8 -> tournaments ile esit, PAGES'te league
  // tournaments'in hemen ardinda oldugundan stabil siralama onu ardina koyar). Buradaki group=info
  // yalniz DB satiri silinirse gizli gruba dusmesin diye guvenli fallback.
  { key: 'league', slug: 'tavlatv-super-lig', labelKey: 'league.menu', icon: 'laurel-wreath', group: 'info' },
  { key: 'leaderboard', slug: 'lider-tablosu', labelKey: 'menu.leaderboard', icon: 'crown', group: 'compete' },
  // Canlı Turnuva Sistemi: Turnuvalar (canli=info grubu) menüsünün EN ALTINDA. group='info' ->
  // league/leaderboard ile aynı görünür grup; DB override yokken PAGES-index fallback sort'u
  // leaderboard'dan büyük olduğu için en alta oturur. İçerik sonra doldurulacak (iskelet sayfa).
  { key: 'liveTournSystem', slug: 'canli-turnuva-sistemi', labelKey: 'menu.liveTournSystem', icon: 'trophy', group: 'info' },
  // Organizatör Paneli: YALNIZ organizatör atanmış kullanıcıya görünür (handler App'te isOrganizer
  // ile koşullu -> başkasına menüde çıkmaz). Dışarda/salon Swiss: katılımcı ekle + sonuç gir.
  { key: 'organizerPanel', slug: 'turnuva-yonetimi', labelKey: 'menu.organizerPanel', icon: 'settings', group: 'account', gate: 'user' },
  { key: 'friends', slug: 'arkadaslar', labelKey: 'menu.friends', icon: 'users', group: 'compete', gate: 'user' },
  // Mesajlar (Sohbet): sol menude gorunur + sag ust barda da chat ikonu var. /mesajlar'a gider.
  { key: 'messages', slug: 'mesajlar', labelKey: 'dm.title', icon: 'chat', group: 'compete', gate: 'user' },
  // Takımlar: info grubunda (ayri; kullanici istegi uzerine lig compete'e tasindi).
  { key: 'teams', slug: 'takimlar-ligi', labelKey: 'teams.menu', icon: 'users-group', group: 'info' },

  // --- EGLENCE: sans/ekonomi oyunlari. Sol menude EĞLENCE grubunda GORUNUR (kullanici istegi);
  // ayrica SAG UST bar ikonlari + /sans-carki + /zar-slotu URL'leri de calisir (ikisi birden). ---
  { key: 'luckywheel', slug: 'sans-carki', labelKey: 'lw.menu', icon: 'spinner-ball', group: 'fun', hideInGame: true },
  { key: 'diceslot', slug: 'zar-slotu', labelKey: 'ds.menu', icon: 'slot', group: 'fun', hideInGame: true },
  // Bahane Makinesi: salt eğlence (coin/ödül yok, giriş gerekmez). Sol menüde GÖRÜNÜR
  // (bu sayede "EĞLENCE" grup başlığı çizilir); /bahane-makinesi derin-link + tam-ekran modal.
  { key: 'excuses', slug: 'bahane-makinesi', labelKey: 'exc.menu', icon: 'megaphone', group: 'fun', hideInGame: true },
  // Kız Tavlası: klasik tavladan AYRI kural motorlu oyun sayfası (yerel: iki kişi + YZ).
  // inMenu:false -> sol menüde admin'in eklediği ÖZEL öğe (Hedef: /kiz-tavlasi) gösterir;
  // burada yalnız route + deep-link + aktif-vurgu tanımlı (menüde ÇİFT görünmesin).
  { key: 'kiz', slug: 'kiz-tavlasi', labelKey: 'kiz.menu', icon: 'heart', group: 'fun', hideInGame: true },

  // --- DERSLER VE EĞİTİM: interaktif tavla eğitimi (herkese açık, giriş gerekmez) ---
  // Tavla Eğitimi: zar atılır, oyuncu hamlesini oynar; en iyi hamleye (sinir ağı) yakınsa geçer,
  // değilse doğru hamle tahtada oklarla gösterilir.
  { key: 'training', slug: 'tavla-egitimi', labelKey: 'menu.training', icon: 'graduation', group: 'lessons', hideInGame: true },
  // Soru Maratonu: zorluk-bazlı puanlı quiz + anonim tabela. "Açılış Maratonu" modu buranın İÇİNDE
  // (band seç -> 84k DB havuzundan lazy). Eski ayrı /acilis-pratigi sayfası TAMAMEN kaldırıldı.
  { key: 'dailyPuzzle', slug: 'soru-maratonu', labelKey: 'menu.dailyPuzzle', icon: 'calendar-dots', group: 'lessons', hideInGame: true },
  // Eğitim Yarışmaları: 4 canlı mod (kalp/süre + ayrı rekor tablosu). ArenaGame config-sürücülü.
  { key: 'arenaJudge', slug: 'dogru-hamle-mi', labelKey: 'menu.arenaJudge', icon: 'target', group: 'lessons', hideInGame: true },
  { key: 'arenaTime', slug: 'zamana-karsi', labelKey: 'menu.arenaTime', icon: 'clock', group: 'lessons', hideInGame: true },
  { key: 'arenaCube', slug: 'kup-karari', labelKey: 'menu.arenaCube', icon: 'dice', group: 'lessons', hideInGame: true },
  { key: 'arenaTekcan', slug: 'tek-can', labelKey: 'menu.arenaTekcan', icon: 'heart', group: 'lessons', hideInGame: true },
  // Tavlada PR Nedir?: PR kavramını anlatan infografik (Dersler ve Eğitim grubunda).
  { key: 'info-pr', slug: 'bilgi/pr-nedir', labelKey: 'prinfo.title', icon: 'target', group: 'lessons', hideInGame: true },

  // --- KESFET: bilgi / icerik (herkese acik) ---
  { key: 'makale', slug: 'makaleler', labelKey: 'menu.makale', icon: 'article', group: 'content', hideInGame: true },
  { key: 'calendar', slug: 'turnuva-takvimi', labelKey: 'menu.calendar', icon: 'calendar-dots', group: 'content', hideInGame: true },
  { key: 'clubs', slug: 'kulupler', labelKey: 'menu.clubs', icon: 'building-community', group: 'content', hideInGame: true },
  { key: 'news', slug: 'haberler', labelKey: 'menu.news', icon: 'newspaper', group: 'content', hideInGame: true },
  { key: 'magazine', slug: 'tavla-magazin', labelKey: 'menu.magazine', icon: 'monitor-play', group: 'content', hideInGame: true },
  // Ürünler sol menüde DEĞİL (Mağaza'nın "Ürünler" sekmesine taşındı); /urunler derin-link çalışır.
  { key: 'products', slug: 'urunler', labelKey: 'menu.products', icon: 'package', group: 'content', hideInGame: true, inMenu: false },

  // --- ARACLAR: analiz araclari ---
  // Fotograftan Analiz: tahta fotografi cek/sec -> sunucu tanima + gnubg -> en iyi hamle. Araclar'in 1.si.
  { key: 'photoAnalysis', slug: 'foto-analiz', labelKey: 'photo.title', icon: 'camera', group: 'tools', gate: 'user' },
  // Video Analiz: maç videosu yükle -> geometri oturt -> .mat + gnubg (TrackGammon tarzı). Araçlar grubu.
  { key: 'videoAnaliz', slug: 'video-analiz', labelKey: 'video.title', icon: 'camera', group: 'tools', gate: 'user' },
  // Admin foto düzeltme (/foto-duzelt/<id>): Filament listesinden açılır; sol menüde GIZLI (inMenu:false).
  { key: 'fotoDuzelt', slug: 'foto-duzelt', labelKey: 'photo.title', icon: 'pencil', group: 'tools', gate: 'user', inMenu: false },
  { key: 'analyzer', slug: 'pozisyon-analizi', labelKey: 'pa.title', icon: 'search', group: 'tools' },
  // Mat Analiz: kullanici .mat maci yukler, motor tam analiz eder (ozet: PR/blunder/hata/kesinsizlik).
  { key: 'matAnalyzer', slug: 'mat-analiz', labelKey: 'ma.title', icon: 'file-magnifying-glass', group: 'tools' },
  { key: 'achievements', slug: 'basarimlar', labelKey: 'ach.title', icon: 'medal', group: 'tools', inMenu: false },
  { key: 'blunders', slug: 'hata-gunlugu', labelKey: 'menu.blunders', icon: 'warning-circle', group: 'tools' },
  { key: 'matchHistory', slug: 'mac-analizleri', labelKey: 'menu.matchHistory', icon: 'chart-line', group: 'tools' },

  // --- HESAP ---
  { key: 'membership', slug: 'uyelik', labelKey: 'mem.menu', icon: 'crown', group: 'account' },
  // Mağaza: coin + fiziksel ürünler + tahta/çerçeve tek sayfada (Shop bileşeni, Ürünler sekmesi).
  // Sol menüde HESAP grubunda HERKESE GÖRÜNÜR (misafir dahil; gate YOK — mağazayı gezmek serbest,
  // satın alma tıklanınca giriş istenir). ÇİFT yerleşim: sağ üst storefront ikonu da kalır.
  // /magaza tam sayfa (deep-link + SEO başlığı + Shop overlay). Admin "Sol Menü"den gizlenebilir.
  { key: 'shop', slug: 'magaza', labelKey: 'shop.title', icon: 'shop', group: 'account' },
  // Pul Tasarımları: ücretli dijital checker materyalleri (coin ile). Sol menüde GIZLI (inMenu:false);
  // PROFIL sekmesi olarak açılır (/profil/pul-tasarimlari). Standalone /pul-tasarimlari URL'i de çalışır.
  { key: 'checkers', slug: 'pul-tasarimlari', labelKey: 'menu.checkers', icon: 'palette', group: 'account', gate: 'user', inMenu: false },
  // Siparişlerim sol menüde DEĞİL; profil sayfasından açılır (inMenu:false -> /siparislerim yine çalışır).
  { key: 'myOrders', slug: 'siparislerim', labelKey: 'menu.myOrders', icon: 'package', group: 'account', gate: 'user', inMenu: false },

  // --- BİLGİ: sabit 6 alt sayfa (icerik admin-duzenlenebilir; /bilgi/<slug> derin-link).
  // Tek "Bilgi" ogesi yerine sayfalar TEK TEK "Bilgi" basligi altinda listelenir.
  // 'info' anahtari menude gizli (inMenu:false) ama /bilgi bare + onInfo handler icin kalir.
  { key: 'info', slug: 'bilgi', labelKey: 'menu.info', icon: 'info', group: 'info', inMenu: false },
  { key: 'info-about', slug: 'bilgi/hakkinda', labelKey: 'info.tab.about', icon: 'info', group: 'info', hideInGame: true },
  { key: 'info-services', slug: 'bilgi/hizmetler', labelKey: 'menu.services', icon: 'briefcase', group: 'info', hideInGame: true },
  { key: 'info-glossary', slug: 'bilgi/sozluk', labelKey: 'info.tab.glossary', icon: 'books', group: 'info', hideInGame: true },
  { key: 'info-ranks', slug: 'bilgi/rutbeler', labelKey: 'menu.ranks', icon: 'ranking', group: 'info', hideInGame: true },
  { key: 'info-scoring', slug: 'bilgi/puanlama', labelKey: 'info.tab.scoring', icon: 'chart-line', group: 'info', hideInGame: true },
  { key: 'info-badges', slug: 'bilgi/basarilarim', labelKey: 'ach.title', icon: 'medal', group: 'info', hideInGame: true },
  { key: 'info-fair', slug: 'bilgi/adil-zar', labelKey: 'fair.title', icon: 'dice', group: 'info', hideInGame: true },
  // Destek: içeriği /iletisim ile birebir aynı (ServiceLanding 'destek' slug'ı). Bilgi grubunda.
  { key: 'destek', slug: 'destek', labelKey: 'menu.destek', icon: 'chat', group: 'info', hideInGame: true },
]

export const PAGE_BY_KEY: Record<string, PageDef> = Object.fromEntries(PAGES.map((p) => [p.key, p]))
export const PAGE_BY_SLUG: Record<string, PageDef> = Object.fromEntries(PAGES.map((p) => [p.slug, p]))
export const MENU_GROUP_ORDER: MenuGroup[] = ['play', 'klassik', 'league', 'compete', 'lessons', 'fun', 'content', 'tools', 'account', 'info']

// Grup basligi i18n anahtari (sol menude gorunur, silik buyuk-harf). null -> baslik cizilmez.
// NOT: bunlar VARSAYILAN; admin "Sol Menu" panelinden grup/ad/sira override edilebilir.
export const MENU_GROUP_LABELS: Record<MenuGroup, string | null> = {
  play: 'menu.group.play', // "Modern Tavla Oyna" (eski "Tavla Oyna")
  klassik: 'menu.group.klassik', // "Klasik Tavla Oyna" ana dalı
  league: null, // "Tavla Ligi" grup başlığı kaldırıldı (öğe başlıksız görünür — kullanıcı isteği)
  compete: 'menu.group.compete',
  fun: 'menu.group.fun',
  lessons: 'menu.group.lessons', // "Dersler ve Eğitim"
  content: 'menu.group.content',
  tools: 'menu.group.tools',
  account: 'menu.group.account',
  info: 'menu.info', // "Bilgi" basligi (altinda 6 alt sayfa)
}
