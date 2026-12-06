import { useEffect, useRef, useState, type PointerEvent } from 'react'
import { createPortal } from 'react-dom'
import './homeCalendar.css'
import { useT } from '../i18n'
import { Icon, type IconName } from './Icon'
import { Coins } from './Coins'
import { liveMatches, leaderboard, rankLeaderboard, prLeaderboard, onlinePlayers, getFriends, seekers, listContents, type LiveMatch, type LeaderRow, type PrLeaderRow, type OnlinePlayer, type Seeker, type PresenceStatus, type Tournament, type Content } from '../api'
import Loading from './Loading'
import PlayerIdentity from './PlayerIdentity'
import TopRankBadge from './TopRankBadge'
import PremiumCrown from './PremiumCrown'
import RoleBadge from './RoleBadge'
import { useTopRank, useTopRankMap } from '../topRanks'
import { CountryFlag } from './Flag'
import { Countdown } from './Countdown'
import { Button } from '@/components/ui/button'
import playerPlayIcon from '../assets/player-play.svg'
import diceSpinIcon from '../assets/dice-spin.gif'
import { MOBILE_UI } from '../appEnv'

// Canli mac tipi: Turnuva | Arkadaslik | Puan Maci (N-puan) | Tek Mac (1 oyun)
type LiveCat = 'single' | 'match' | 'friendly' | 'duel' | 'tournament'
function liveCat(m: LiveMatch): LiveCat {
  if (m.mode === 'tournament') return 'tournament'
  if (m.duel) return 'duel' // Düello (mode=friendly üstüne duel bayrağı) -> "Düello" etiketi
  if (m.mode === 'friendly') return 'friendly'
  return (m.target ?? 1) > 1 ? 'match' : 'single'
}
const LIVE_CAT_KEY: Record<LiveCat, string> = {
  single: 'live.catSingle',
  match: 'live.catPoint',
  friendly: 'live.catFriendly',
  duel: 'live.catDuel',
  tournament: 'live.catTournament',
}

// ---- Ozellik vitrini (yalniz misafirlere): urunun ne sundugunu tanitir ----
// title/desc dogrudan i18n anahtari; 2-6. kartlar info.feat.* ile ORTAK (8 dilde hazir).
const FEATURES: { icon: IconName; t: string; d: string }[] = [
  { icon: 'medal', t: 'menu.tournaments', d: 'home.feat.tourn.d' },
  { icon: 'gift', t: 'info.feat.1.t', d: 'info.feat.1.d' },
  { icon: 'robot', t: 'info.feat.2.t', d: 'info.feat.2.d' },
  { icon: 'users', t: 'info.feat.3.t', d: 'info.feat.3.d' },
  { icon: 'chart', t: 'info.feat.7.t', d: 'info.feat.7.d' },
  { icon: 'shield-check', t: 'info.feat.10.t', d: 'info.feat.10.d' },
]

// ---- Uye panosu (giris yapmis kullaniciya): tek bakista durum + hizli erisim ----
// 3 hizli stat karti: Puan · Coin · Performans (kazanma % buyuk + Mac/Galibiyet)
// Telefonda sayfalı liste içinde PARMAKLA sayfa değiştirme (ok/numaraya basmak yerine).
// Sola kaydır -> sonraki sayfa, sağa -> önceki. draggedRef sürükleme sonrası satır tıklamasını
// bastırır (profil kazara açılmasın). Liste kabına touch-action:pan-y verilir -> dikey scroll serbest.
function useSwipePage(curPage: number, pageCount: number, setPage: (p: number) => void) {
  const dragX = useRef<number | null>(null)
  const dragged = useRef(false)
  const onPointerDown = (e: PointerEvent) => {
    if (pageCount <= 1) return
    dragX.current = e.clientX
    dragged.current = false
  }
  const onPointerMove = (e: PointerEvent) => {
    if (dragX.current == null) return
    if (Math.abs(e.clientX - dragX.current) > 8) dragged.current = true
  }
  const onPointerUp = (e: PointerEvent) => {
    if (dragX.current == null) return
    const dx = e.clientX - dragX.current
    dragX.current = null
    if (Math.abs(dx) >= 45) setPage(dx < 0 ? Math.min(pageCount - 1, curPage + 1) : Math.max(0, curPage - 1))
  }
  const onPointerCancel = () => (dragX.current = null)
  // Satır onClick'inde çağır: sürükleme olduysa true döner -> tıklamayı yut.
  const consumeDrag = () => {
    if (dragged.current) {
      dragged.current = false
      return true
    }
    return false
  }
  return { handlers: { onPointerDown, onPointerMove, onPointerUp, onPointerCancel }, consumeDrag }
}

export function StatCards(p: { rating: number; coins: number; wins: number; games: number }) {
  const { t } = useT()
  const winRate = p.games > 0 ? Math.round((p.wins / p.games) * 100) : 0
  return (
    <div className="dash-stats dash-stats-3">
      <div className="dstat dstat-navy">
        <span className="dstat-icon" aria-hidden="true">
          <Icon name="chart" size={18} />
        </span>
        <span className="dstat-val">{p.rating.toLocaleString()}</span>
        <span className="dstat-label">{t('lb.rating')}</span>
      </div>
      <div className="dstat dstat-orange">
        <span className="dstat-icon" aria-hidden="true">
          <Icon name="coin" size={18} />
        </span>
        <span className="dstat-val">{p.coins.toLocaleString()}</span>
        <span className="dstat-label">{t('home.dash.coins')}</span>
      </div>
      {/* Birlesik performans karti: kazanma yuzdesi buyuk + altta Mac/Galibiyet */}
      <div className="dstat dstat-aqua">
        <span className="dstat-icon" aria-hidden="true">
          <Icon name="trophy" size={18} />
        </span>
        <span className="dstat-val dstat-pct">%{winRate}</span>
        <span className="dstat-label">
          {p.games.toLocaleString()} {t('home.dash.games')} · {p.wins.toLocaleString()}{' '}
          {t('home.dash.wins')}
        </span>
      </div>
    </div>
  )
}

export function HomeDashboard(p: {
  rating: number
  coins: number
  wins: number
  games: number
  daily?: { ready: boolean; countdown: string; onClaim: () => void }
  showStats?: boolean
}) {
  const { t } = useT()
  // İçerik = yalnız StatCards (günlük ödül satırı kaldırıldı; üst bardaki ödül butonu yeterli).
  // showStats=false iken section BOŞ kalıyordu ama margin + flex gap'leriyle "Hemen Oyna" ile
  // altındaki reklam/banner arasında ölü boşluk yaratıyordu -> boşsa hiç render etme.
  if (p.showStats === false) return null
  return (
    <section className="home-dash" aria-label={t('menu.myStats')}>
      <StatCards rating={p.rating} coins={p.coins} wins={p.wins} games={p.games} />
    </section>
  )
}

export function HomeFeatures() {
  const { t } = useT()
  return (
    <section className="home-features" aria-labelledby="home-features-title">
      <header className="home-features-head">
        <span className="hf-kicker">{t('home.feat.kicker')}</span>
        <h2 id="home-features-title" className="hf-title">
          {t('home.feat.title')}
        </h2>
      </header>
      <div className="hf-grid">
        {FEATURES.map((f, i) => (
          <div className="hf-card" key={f.t}>
            <span className={`hf-icon hf-icon-${['navy', 'coral', 'orange'][i % 3]}`} aria-hidden="true">
              <Icon name={f.icon} size={22} />
            </span>
            <h3 className="hf-card-title">{t(f.t)}</h3>
            <p className="hf-card-desc">{t(f.d)}</p>
          </div>
        ))}
      </div>
    </section>
  )
}

function Avatar({ url, name }: { url?: string | null; name: string }) {
  return url ? (
    <img className="lm-avatar" src={url} alt="" />
  ) : (
    <span className="lm-avatar lm-avatar-ph">{name.charAt(0).toUpperCase()}</span>
  )
}

// Tek canlı maç satırı. Liderlik ilk-3'teki (PR veya rating) oyuncu sahadaysa satır "öne
// çıkan" olur: avatarda yükselen parıltı + maç çerçevesi altın glow ile vurgulanır → insanlar
// dikkat edip o maçı izlesin. Top-3 durumu useTopRank'tan (site geneli tek kaynak) okunur.
export function LiveRow({ m, onSpectate }: { m: LiveMatch; onSpectate: (code: string, p1: string, p2: string) => void }) {
  const { t } = useT()
  const p1Top = useTopRank(m.p1_id)
  const p2Top = useTopRank(m.p2_id)
  const p1Feat = !!(p1Top.prRank || p1Top.ratingRank)
  const p2Feat = !!(p2Top.prRank || p2Top.ratingRank)
  const cat = liveCat(m)
  const featured = p1Feat || p2Feat
  // Kırmızı köşe kurdelesi: PR ilk-3 ("PR n.") öncelikli, yoksa puan ilk-3 ("Puan n.").
  const prRank = p1Top.prRank || p2Top.prRank
  const ratingRank = p1Top.ratingRank || p2Top.ratingRank
  const ribbonText = prRank ? `PR ${prRank}.` : ratingRank ? `Puan ${ratingRank}.` : null
  return (
    <button
      className={`live-row${featured ? ' live-row--featured' : ''}`}
      onClick={() => onSpectate(m.code, m.p1_name, m.p2_name)}
    >
      {/* Öne çıkan maç: OYUNUN çerçevesinden (kişinin avatarından değil) yükselen parıltılar —
          maç kutusunun kendisi dikkat çeker. Katman en altta (içeriğin arkasında). */}
      {featured && (
        <span className="lm-rise" aria-hidden="true">
          <i /><i /><i /><i /><i /><i /><i /><i />
        </span>
      )}
      {/* PR ilk-3 maçı: sağ üst köşede kırmızı kurdele (katlanma uçlu). */}
      {ribbonText && (
        <span className="lm-ribbon" aria-hidden="true"><b>{ribbonText}</b></span>
      )}
      {/* İki rozet TEK grid hücresinde (lm-types): aksi halde klasik rozet 6. grid öğesi
          olup 1fr (oyuncu) kolonuna düşüyor + sağ/sol boşluk + göz ikonu alt satıra kaçıyordu. */}
      <span className="lm-types">
        <span className={`lm-type lm-type-${cat}`}>{t(LIVE_CAT_KEY[cat])}</span>
        {m.classic && <span className="lm-type lm-type-classic">{t('classic.badge')}</span>}
        {/* Maç tipi – puanlık – Pot: hepsi SOLDA, tire ile ayrılır. Önce sağa hizalıydı
            (lm-len margin-left:auto) ve sağ üstteki PR/PUAN ribbon'u pot'un üstünü örtüyordu. */}
        <span className="lm-sep" aria-hidden="true">–</span>
        <span className="lm-len">{t('resume.point', { n: m.target ?? 1 })}</span>
        {m.pot != null && m.pot > 0 && (
          <>
            <span className="lm-sep" aria-hidden="true">–</span>
            <span className="lm-pot">Pot: <Coins amount={m.pot} size={12} /></span>
          </>
        )}
      </span>
      <span className="lm-side lm-p1">
        <Avatar url={m.p1_avatar} name={m.p1_name} />
        <RoleBadge userId={m.p1_id} size={17} style={{ marginRight: 3 }} />
        <span className="lm-name">{m.p1_name}</span>
        {m.p1_premium && <PremiumCrown />}
        <TopRankBadge userId={m.p1_id} />
      </span>
      {/* Orta: skor (kaç kaç) vs'nin sol/sağında + hemen ALTINDA minik maç uzunluğu (kaçlık maç). */}
      <span className="lm-mid">
        {m.p1_score != null && m.p2_score != null ? (
          <span className="lm-vs lm-vs-score">
            <span className="lm-score">{m.p1_score}</span>
            <span className="lm-vs-sep">vs</span>
            <span className="lm-score">{m.p2_score}</span>
          </span>
        ) : (
          <span className="lm-vs">vs</span>
        )}
      </span>
      <span className="lm-side lm-p2">
        <TopRankBadge userId={m.p2_id} />
        <RoleBadge userId={m.p2_id} size={17} style={{ marginRight: 3 }} />
        <span className="lm-name">{m.p2_name}</span>
        {m.p2_premium && <PremiumCrown />}
        <Avatar url={m.p2_avatar} name={m.p2_name} />
      </span>
      <Icon name="eye" size={14} className="lm-watch" />
    </button>
  )
}

// Liderlik Tablosu ile AYNI sayfalayici (lb-pager sinifi + < 1..N > oklar). Tum ana
// sayfa panelleri (Siralama · Cevrimici Oyuncular · Canli Maclar) bunu paylasir.
export function Pager({
  page,
  total,
  pageSize = 10,
  maxPages = 10,
  onPage,
}: {
  page: number
  total: number
  pageSize?: number
  maxPages?: number
  onPage: (p: number) => void
}) {
  const { t } = useT()
  const pages = Math.min(maxPages, Math.max(1, Math.ceil(total / pageSize)))
  if (pages <= 1) return null
  return (
    <nav className="lb-pager" aria-label={t('lb.pager')}>
      <button
        type="button"
        className="lb-pg-arrow"
        disabled={page <= 0}
        onClick={() => onPage(Math.max(0, page - 1))}
        aria-label={t('lb.prev')}
      >
        <Icon name="caret-left" size={16} />
      </button>
      {Array.from({ length: pages }).map((_, i) => (
        <button
          key={i}
          type="button"
          className={`lb-pg-num ${i === page ? 'active' : ''}`}
          aria-current={i === page ? 'page' : undefined}
          onClick={() => onPage(i)}
        >
          {i + 1}
        </button>
      ))}
      <button
        type="button"
        className="lb-pg-arrow"
        disabled={page >= pages - 1}
        onClick={() => onPage(Math.min(pages - 1, page + 1))}
        aria-label={t('lb.next')}
      >
        <Icon name="caret-right" size={16} />
      </button>
    </nav>
  )
}

// ---- Canli maclar (izlenebilir) ----
export function LiveMatchesPanel({
  onSpectate,
}: {
  onSpectate: (code: string, p1: string, p2: string) => void
}) {
  const { t } = useT()
  const [matches, setMatches] = useState<LiveMatch[] | null>(null)
  const [tab, setTab] = useState<'all' | LiveCat>('all')
  const [page, setPage] = useState(0) // 0-tabanli; her sayfa 8 mac (mobilde/uygulamada 5)
  const PAGE_SIZE = MOBILE_UI ? 5 : 8
  const MAX_PAGES = 20 // en fazla 160 mac

  useEffect(() => {
    let alive = true
    const load = () =>
      liveMatches()
        .then((m) => alive && setMatches(m))
        .catch(() => alive && setMatches([]))
    load()
    // 10sn: maç bitince listeden hızlı düşsün (eskiden 30sn -> bitmiş maç ~yarım dakika "canlı"
    // görünüp tıklayınca bitmiş maça giriliyordu). Backend 6sn cache'i tekrar sorguyu soğurur.
    const id = window.setInterval(load, 10000)
    return () => {
      alive = false
      window.clearInterval(id)
    }
  }, [])

  // Liderlik ilk-3 (PR/rating) oyuncusunun olduğu maçlar listede EN ÜSTE (öne çıkan maçlar).
  const topMap = useTopRankMap()
  const isFeat = (m: LiveMatch) =>
    (m.p1_id != null && topMap.has(m.p1_id)) || (m.p2_id != null && topMap.has(m.p2_id))
  const shown = matches
    ? matches
        .filter((m) => tab === 'all' || liveCat(m) === tab)
        .slice()
        .sort((a, b) => (isFeat(b) ? 1 : 0) - (isFeat(a) ? 1 : 0)) // kararlı: öne çıkanlar üstte
    : null
  // Sekme degisince ilk sayfaya dön
  useEffect(() => {
    setPage(0)
  }, [tab])

  // Liste kuculunce (mac bitince) mevcut sayfa asilirsa son sayfaya sabitle.
  const pageCount = shown ? Math.min(MAX_PAGES, Math.max(1, Math.ceil(shown.length / PAGE_SIZE))) : 1
  const curPage = Math.min(page, pageCount - 1)
  const swipe = useSwipePage(curPage, pageCount, setPage) // telefonda parmakla sayfa değiştir

  return (
    <div className="home-panel live-panel swiss-panel">
      <div className="home-panel-head">
        <span className="live-dot" />
        <Icon name="live" size={17} /> {t('live.title')}
        {matches && matches.length > 0 && <span className="online-count live-count">{matches.length}</span>}
      </div>
      <div className="rank-tabs">
        <Button type="button" variant={tab === 'all' ? 'default' : 'ghost'} aria-pressed={tab === 'all'} onClick={() => setTab('all')}>
          {t('live.catAll')}
        </Button>
        <Button type="button" variant={tab === 'single' ? 'default' : 'ghost'} aria-pressed={tab === 'single'} onClick={() => setTab('single')}>
          {t('live.catSingle')}
        </Button>
        <Button type="button" variant={tab === 'match' ? 'default' : 'ghost'} aria-pressed={tab === 'match'} onClick={() => setTab('match')}>
          {t('live.catPoint')}
        </Button>
        <Button type="button" variant={tab === 'friendly' ? 'default' : 'ghost'} aria-pressed={tab === 'friendly'} onClick={() => setTab('friendly')}>
          {t('live.catFriendly')}
        </Button>
        <Button type="button" variant={tab === 'tournament' ? 'default' : 'ghost'} aria-pressed={tab === 'tournament'} onClick={() => setTab('tournament')}>
          {t('live.catTournament')}
        </Button>
      </div>
      {shown === null ? (
        <Loading />
      ) : shown.length === 0 ? (
        <div className="home-panel-empty">{t('live.empty')}</div>
      ) : (
        <>
        <div className="live-list" {...swipe.handlers} style={{ touchAction: 'pan-y' }}>
          {shown.slice(curPage * PAGE_SIZE, curPage * PAGE_SIZE + PAGE_SIZE).map((m) => (
            <LiveRow key={m.code} m={m} onSpectate={(c, a, bb) => { if (swipe.consumeDrag()) return; onSpectate(c, a, bb) }} />
          ))}
        </div>
        <Pager page={curPage} total={shown.length} pageSize={PAGE_SIZE} maxPages={MAX_PAGES} onPage={setPage} />
        </>
      )}
    </div>
  )
}

// Oyuncu durumlari: secim sirasi + i18n anahtari (offline = "Cevrimdisi Gorun").
// 'ghost' (Hayalet) YALNIZ yoneticiye gosterilir (admin prop) -> listeden sonra eklenir.
const STATUS_ORDER: PresenceStatus[] = ['available', 'ready', 'busy', 'offline']
const STATUS_KEY: Record<PresenceStatus, string> = {
  available: 'online.st.available',
  ready: 'online.st.ready',
  busy: 'online.st.busy',
  offline: 'online.st.offline',
  ghost: 'online.st.ghost',
}

// Kendi durumunu secen kucuk dropdown (Musait/Hazir/Mesgul/Cevrimdisi). Renkli nokta
// + etiket; tiklayinca acilir, secince kapanir; disari tiklama backdrop ile kapatir.
// compact=true: ust bar (avatar yani) icin — "Durumum" etiketi yok, kompakt pill.
export function StatusPicker({
  value,
  onChange,
  compact = false,
  admin = false,
}: {
  value: PresenceStatus
  onChange: (s: PresenceStatus) => void
  compact?: boolean
  admin?: boolean // yonetici -> "Hayalet" (ghost) secenegi eklenir
}) {
  const { t } = useT()
  const options = admin ? [...STATUS_ORDER, 'ghost' as PresenceStatus] : STATUS_ORDER
  const [open, setOpen] = useState(false)
  // Menu konumu: tetik butonunun ekran koordinati (sag-hizali, altina acilir). Menu
  // body'ye PORTAL edilir -> ust bar/hero stacking-context'inde ALTTA KALMAZ (kirpilmaz).
  const [pos, setPos] = useState<{ top: number; right: number } | null>(null)
  const btnRef = useRef<HTMLButtonElement>(null)

  const openMenu = () => {
    const r = btnRef.current?.getBoundingClientRect()
    if (r) setPos({ top: r.bottom + 4, right: Math.max(8, window.innerWidth - r.right) })
    setOpen(true)
  }

  // Menu acikken sayfa kayar/boyut degisirse kapat (fixed menu tetikten kaymasin).
  useEffect(() => {
    if (!open) return
    const close = () => setOpen(false)
    window.addEventListener('scroll', close, true)
    window.addEventListener('resize', close)
    return () => {
      window.removeEventListener('scroll', close, true)
      window.removeEventListener('resize', close)
    }
  }, [open])

  return (
    <div className={`status-picker ${compact ? 'status-picker--compact' : ''}`}>
      {!compact && <span className="status-picker-lbl">{t('online.myStatus')}</span>}
      <div className="status-drop">
        <button
          ref={btnRef}
          type="button"
          className="status-cur"
          aria-haspopup="listbox"
          aria-expanded={open}
          onClick={() => (open ? setOpen(false) : openMenu())}
        >
          <span className={`status-dot status-dot--${value}`} />
          <span className="status-cur-txt">{t(STATUS_KEY[value])}</span>
          <Icon name="chevron" size={14} />
        </button>
        {open &&
          pos &&
          createPortal(
            <>
              <button type="button" className="status-backdrop" aria-label="" onClick={() => setOpen(false)} />
              <ul className="status-menu status-menu--fixed" role="listbox" style={{ top: pos.top, right: pos.right }}>
                {options.map((s) => (
                  <li key={s}>
                    <button
                      type="button"
                      role="option"
                      aria-selected={s === value}
                      className={`status-opt ${s === value ? 'active' : ''}`}
                      onClick={() => {
                        onChange(s)
                        setOpen(false)
                      }}
                    >
                      <span className={`status-dot status-dot--${s}`} />
                      {t(STATUS_KEY[s])}
                    </button>
                  </li>
                ))}
              </ul>
            </>,
            document.body,
          )}
      </div>
    </div>
  )
}

// ---- Cevrimici oyuncular ----
export function OnlinePlayersPanel({
  currentName,
  currentId,
  onProfile,
  onInvite,
  onDuel,
  duelTeamOnly,
}: {
  currentName?: string
  currentId?: number // giris yapan kullanici -> listede en uste sabitlenir (kendini gor)
  onProfile: (id: number) => void
  onInvite?: (p: { id: number; name: string; avatar?: string | null; rating?: number | null }) => void // maca davet et (giris yapmis kullanici)
  // Düello daveti: Play'in yanında IconSwords -> düello KURULUM sayfası (/yeni-oyun benzeri) açılır
  // (uzunluk orada seçilir; inline picker YOK).
  onDuel?: (p: { id: number; name: string; avatar?: string | null; rating?: number | null }) => void
  // /duello sayfası: YALNIZ takımı olan oyuncuları listele (düello takımlılar arası).
  duelTeamOnly?: boolean
}) {
  const { t } = useT()
  const [players, setPlayers] = useState<OnlinePlayer[] | null>(null)
  const [page, setPage] = useState(0) // 0-tabanli; her sayfa 10 kisi (mobil dahil, kullanıcı direktifi)
  const PAGE_SIZE = 10
  const MAX_PAGES = 10 // en fazla 100 kisi
  // Çevrimiçi / Arkadaşlar sekmesi: Arkadaşlar sekmesi online listeyi arkadaş id'leriyle FİLTRELER
  // (backend değişmez; offline arkadaşlar zaten online listesinde gelmez -> online arkadaş = kesişim).
  // Sekmeler yalnız giriş yapınca görünür (arkadaşlık + getFriends auth ister).
  const [tab, setTab] = useState<'all' | 'friends'>('all')
  const [friendIds, setFriendIds] = useState<Set<number> | null>(null)
  const [query, setQuery] = useState('') // üstteki arama kutusu: isme göre canlı filtre

  useEffect(() => {
    let alive = true
    const load = () =>
      onlinePlayers()
        .then((p) => alive && setPlayers(p))
        .catch(() => alive && setPlayers([]))
    load()
    const id = window.setInterval(load, 15000)
    return () => {
      alive = false
      window.clearInterval(id)
    }
  }, [])

  // Arkadaş id'leri (Arkadaşlar sekmesi filtresi): giriş yapınca çek. Arkadaşlık nadiren değişir ->
  // online listesi (15sn) kadar sık tazelemeye gerek yok; mount'ta bir kez yeter.
  useEffect(() => {
    if (currentId == null) {
      setFriendIds(null)
      return
    }
    let alive = true
    getFriends()
      .then((r) => alive && setFriendIds(new Set((r.friends ?? []).map((f) => f.id))))
      .catch(() => alive && setFriendIds(new Set()))
    return () => {
      alive = false
    }
  }, [currentId])

  // Sekme / arama değişince ilk sayfaya dön.
  useEffect(() => setPage(0), [tab, query])

  // Aktif sekmenin listesi: Arkadaşlar -> online oyuncuları arkadaş id'leriyle filtrele (kesişim).
  const baseAll = players ? (tab === 'friends' && friendIds ? players.filter((p) => friendIds.has(p.id)) : players) : null
  // /duello sayfası: yalnız takımı olan oyuncular (düello takımlılar arası).
  const baseTeam = baseAll && duelTeamOnly ? baseAll.filter((p) => p.has_team) : baseAll
  // Üstteki arama kutusu: isme göre canlı filtre (Türkçe küçük harf).
  const q = query.trim().toLocaleLowerCase('tr')
  const base = q && baseTeam ? baseTeam.filter((p) => p.name.toLocaleLowerCase('tr').includes(q)) : baseTeam
  // Kendini HER ZAMAN gor: liste rating'e gore siralanir (Cevrimdisi Gorun degilsen
  // listedesin) ama dusuk rating'de 2. sayfaya dusersin -> kendini en uste SABITLE.
  // (Arkadaşlar sekmesinde kendin arkadaşın olmadığından base'de yoksun -> sabitlenmez, dogru.)
  const ordered = base
    ? currentId != null && base.some((p) => p.id === currentId)
      ? [base.find((p) => p.id === currentId)!, ...base.filter((p) => p.id !== currentId)]
      : base
    : null

  // Liste kucuudubunde (oyuncu cikinca) mevcut sayfa asilirsa son sayfaya sabitle.
  const pageCount = ordered ? Math.min(MAX_PAGES, Math.max(1, Math.ceil(ordered.length / PAGE_SIZE))) : 1
  const curPage = Math.min(page, pageCount - 1)
  const swipe = useSwipePage(curPage, pageCount, setPage) // telefonda parmakla sayfa değiştir

  return (
    <div className="home-panel online-panel swiss-panel">
      <div className="home-panel-head">
        <span className="online-dot" />
        <Icon name="users" size={17} /> {t('online.title')}
        {ordered && ordered.length > 0 && <span className="online-count">{ordered.length}</span>}
      </div>
      {players && players.length > 0 && (
        <input
          type="search"
          className="online-search"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder={t('online.search')}
          aria-label={t('online.search')}
        />
      )}
      {currentId != null && (
        <div className="rank-tabs">
          <Button type="button" variant={tab === 'all' ? 'default' : 'ghost'} aria-pressed={tab === 'all'} onClick={() => setTab('all')}>
            {t('live.catAll')}
          </Button>
          <Button type="button" variant={tab === 'friends' ? 'default' : 'ghost'} aria-pressed={tab === 'friends'} onClick={() => setTab('friends')}>
            {t('menu.friends')}
          </Button>
        </div>
      )}
      {ordered === null ? (
        <Loading />
      ) : ordered.length === 0 ? (
        <div className="home-panel-empty">{t(tab === 'friends' ? 'online.friendsEmpty' : 'online.empty')}</div>
      ) : (
        <>
          <div className="rank-list" {...swipe.handlers} style={{ touchAction: 'pan-y' }}>
            {ordered.slice(curPage * PAGE_SIZE, curPage * PAGE_SIZE + PAGE_SIZE).map((p) => {
              const self = (currentId != null && p.id === currentId) || (!!currentName && p.name === currentName)
              return (
                // SATIRIN TAMAMI profil acar: eskiden yalniz isim butonu tiklanabiliyordu, ama satir
                // hover'da butunuyle vurgulaniyor ve isim sutunu isim kadar dar (max-content) ->
                // kisa isimlilerde satirin cogu olu alandi ("bazen acilmiyor, ikinci tiklamada aciliyor").
                // Aksiyon alani (Oyna / oyunda) haric. Isim butonu klavye erisimi icin kalir: Enter/Space
                // click'i satira kabarir -> ayni isleyici.
                <div
                  key={p.id}
                  className={`rank-row online-row ${self ? 'mine' : ''}`}
                  onClick={(e) => {
                    if (swipe.consumeDrag()) return
                    if ((e.target as HTMLElement).closest('.online-actions')) return
                    onProfile(p.id)
                  }}
                >
                  <button
                    type="button"
                    className="online-id"
                    title={t(STATUS_KEY[p.status ?? 'available'])}
                  >
                    <PlayerIdentity userId={p.id} name={p.name} rating={p.rating} avatar={p.avatar} frame={p.frame} size={30} rankSize="md" premium={p.premium} admin={p.is_admin} support={p.is_support} animated statusDot={p.status ?? 'available'} hideTeam />
                  </button>
                  <span className="rank-flag">
                    <CountryFlag code={p.country} size={22} />
                  </span>
                  <span className="rank-val">{p.rating}</span>
                  {/* AKTİF MAÇTA (YZ/normal) -> "Oyna" yerine dönen zar ikonu (oyunda göstergesi).
                      "Oyun Kabul Etmiyor" (busy) -> hiçbir şey (davet edilemez). Müsait/hazır -> Oyna. */}
                  {!self && p.in_game ? (
                    <span className="online-actions">
                      <span className="online-ingame" title={t('online.inGame')} aria-label={t('online.inGame')}>
                        <img className="online-ingame-icon" src={diceSpinIcon} alt="" aria-hidden="true" />
                      </span>
                    </span>
                  ) : !self && onInvite && p.status !== 'busy' ? (
                    <span className="online-actions">
                      {/* Düello: IconSwords -> düello KURULUM sayfası açılır (uzunluk orada). YALNIZ
                          takımı olan oyuncuya (düello takımlılar arası; takımsızla yapılamaz). */}
                      {onDuel && p.has_team && (
                        <Button
                          variant="secondary"
                          size="icon"
                          className="online-act online-duel-btn"
                          title={t('online.duel')}
                          aria-label={t('online.duel')}
                          onClick={() => onDuel({ id: p.id, name: p.name, avatar: p.avatar, rating: p.rating })}
                        >
                          <Icon name="swords" size={18} />
                        </Button>
                      )}
                      <Button
                        variant="default"
                        size="icon"
                        className="online-act"
                        title={t('online.invite')}
                        aria-label={t('online.invite')}
                        onClick={() => onInvite({ id: p.id, name: p.name, avatar: p.avatar, rating: p.rating })}
                      >
                        <img className="online-act-icon" src={playerPlayIcon} alt="" aria-hidden="true" />
                      </Button>
                    </span>
                  ) : !self && p.status === 'busy' ? (
                    // Oyun kabul etmiyor -> davet edilemez; "Oyna" butonu yerine kırmızı nokta.
                    <span className="online-actions">
                      <span className="online-busy" title={t('online.st.busy')} aria-label={t('online.st.busy')}>
                        <Icon name="warning-circle" size={28} weight="fill" />
                      </span>
                    </span>
                  ) : null}
                </div>
              )
            })}
          </div>
          <Pager page={curPage} total={ordered.length} pageSize={PAGE_SIZE} maxPages={MAX_PAGES} onPage={setPage} />
        </>
      )}
    </div>
  )
}

// Oyun Arayanlar: tempo (saat modu) rozet etiketi. Backend time_control: casual|normal|speed.
const SEEK_TC_KEY: Record<string, string> = {
  casual: 'setup.clockCasual',
  normal: 'setup.clockNormal',
  speed: 'setup.clockSpeed',
}

// ---- Oyun Arayanlar / Oynamaya Müsait ----
// İki tür satır: kind='seeking' (mm_waiting havuzunda aktif arayan — kriteriyle "eşleş") ve
// kind='available' (çevrimiçi + müsait — "davet et"). Satır -> profil. BOŞKEN DE gösterilir
// (ufak "kimse yok" notu); site genişliğinde (.seek-panel). Çevrimiçi Oyuncular ile aynı dil.
// 'seeking' satırı seçilmiş kriteri taşır (mod/uzunluk/para/tempo) -> rozetlerle gösterilir;
// 'available' satırı yalnız "Oyuna Hazır" durum bayrağıdır (kriter yok; mod davet anında seçilir).
export function SeekersPanel({
  currentId,
  onProfile,
  onJoin,
  onInvite,
  mySeek,
  onCancelSeek,
  myCoins,
  myRating,
}: {
  currentId?: number
  onProfile: (id: number) => void
  onJoin?: (s: Seeker) => void // seeking: eslesme havuzuna AYNI kriterle gir -> backend aninda eslestirir
  onInvite?: (p: { id: number; name: string; avatar?: string | null; rating?: number | null }) => void // available: davet et
  mySeek?: Seeker | null // kendi aktif havuz aramam (backend self'i hariç tutar) -> en üstte "Rakip Bekleniyor…" + İptal
  onCancelSeek?: () => void // kendi aramamı iptal et (ana sayfada kal)
  myCoins?: number // giriş yapan kullanıcının coin bakiyesi (%-bahiste riske edilen tutarı hesaplamak için)
  myRating?: number // Rakip Seviyesi uygunluğu: bakanın puanı arayanın aralığında mı (Oyna gating)
}) {
  const { t } = useT()
  const [rows, setRows] = useState<Seeker[] | null>(null)
  const [page, setPage] = useState(0)
  const PAGE_SIZE = 10
  const MAX_PAGES = 10

  useEffect(() => {
    let alive = true
    const load = () =>
      seekers()
        .then((s) => alive && setRows(s))
        .catch(() => alive && setRows([]))
    load()
    const id = window.setInterval(load, 3000) // Oyun Arayanlar: 3sn (eşleşen oyuncu daha hızlı düşsün)
    return () => {
      alive = false
      window.clearInterval(id)
    }
  }, [])

  // Kendi aramam (mySeek) listenin EN ÜSTÜNDE; rows yüklenmemişken bile görünür.
  const list = mySeek ? [mySeek, ...(rows ?? [])] : rows
  const pageCount = list ? Math.min(MAX_PAGES, Math.max(1, Math.ceil(list.length / PAGE_SIZE))) : 1
  const curPage = Math.min(page, pageCount - 1)
  const swipe = useSwipePage(curPage, pageCount, setPage) // telefonda parmakla sayfa değiştir

  return (
    <div className="home-panel seek-panel swiss-panel">
      <div className="home-panel-head">
        <span className="online-dot" />
        <Icon name="dice" size={18} /> {t('seekers.title')}
        {list && list.length > 0 && <span className="online-count">{list.length}</span>}
      </div>
      {list === null ? (
        <Loading />
      ) : list.length === 0 ? (
        <div className="seek-empty">{t('seekers.empty')}</div>
      ) : (
        <>
          <div className="rank-list" {...swipe.handlers} style={{ touchAction: 'pan-y' }}>
            {list.slice(curPage * PAGE_SIZE, curPage * PAGE_SIZE + PAGE_SIZE).map((s) => {
              const self = currentId != null && s.id === currentId
              const stakeList = s.stakes && s.stakes.length > 0 ? s.stakes : [s.stake]
              const maxStake = Math.max(0, ...stakeList)
              // %-bahis POT: kendi satırım -> kendi riskim (floor(coins·pct)). Başkası arıyorsa
              // gerçek pot = min(arayan riski, kendi riskim) -> küçük bakiye limiti (settle ile aynı).
              const myRisk = myCoins != null ? Math.floor((myCoins * s.bet_pct) / 100) : null
              const potAmount = myRisk == null ? null : self ? myRisk : Math.min(s.risk ?? myRisk, myRisk)
              const tgList = s.targets && s.targets.length > 0 ? s.targets : [1]
              const lengths = tgList.join('·')
              const maxTarget = Math.max(1, ...tgList)
              const tcKey = SEEK_TC_KEY[s.time_control ?? 'normal']
              // Rakip Seviyesi: arayanın kabul ettiği rating aralığı + bakanın uygunluğu.
              const loR = s.min_opp_rating ?? null
              const hiR = s.max_opp_rating ?? null
              const hasRange = loR != null || hiR != null
              const eligible =
                myRating == null ? true : (loR == null || myRating >= loR) && (hiR == null || myRating <= hiR)
              // Aradığı puan aralığı — RAKAMLA (direkt): "1400–1649", açık üst "1400+", açık alt "≤1649".
              const rangeLabel =
                loR != null && hiR != null ? `${loR}–${hiR}` : loR != null ? `${loR}+` : hiR != null ? `≤${hiR}` : ''
              return (
                <div
                  key={`${s.kind}-${s.id}`}
                  className={`rank-row online-row ${self ? 'mine' : ''}`}
                  onClick={(e) => {
                    if (swipe.consumeDrag()) return
                    if ((e.target as HTMLElement).closest('.online-actions')) return
                    onProfile(s.id)
                  }}
                >
                  <button type="button" className="online-id">
                    <PlayerIdentity userId={s.id} name={s.name} rating={s.rating ?? undefined} avatar={s.avatar} frame={s.frame} size={30} rankSize="md" premium={s.premium} animated />
                  </button>
                  <span className="rank-flag">
                    <CountryFlag code={s.country} size={22} />
                  </span>
                  {/* Puan (rating) her satırda; altında: seeking -> mod+uzunluk+para+tempo rozetleri,
                      available -> "Oyuna Hazır" (seçilmiş kriter yok). */}
                  <span className="seek-meta">
                    <span className="seek-rating">{s.rating ?? '—'}</span>
                    {s.kind === 'seeking' ? (
                      <span className="seek-chips">
                        {self && <span className="seek-chip seek-waiting">{s.waitFor ? t('seekers.waitingFor', { name: s.waitFor }) : t('mp.waiting')}</span>}
                        {s.classic && <span className="seek-chip seek-classic">{t('classic.badge')}</span>}
                        <span className="seek-chip seek-chip-mode">
                          {maxTarget > 1 ? `${lengths} ${t('seekers.pt')}` : t('live.catSingle')}
                        </span>
                        {s.bet_pct > 0 ? (
                          <>
                            <span className="seek-chip seek-chip-money">%{s.bet_pct}</span>
                            {myCoins != null &&
                              (myCoins < 1 ? (
                                <span className="seek-chip seek-chip-low" title={t('seekers.riskLowHint')}>
                                  {t('seekers.riskLow')}
                                </span>
                              ) : (
                                <span className="seek-chip seek-chip-risk" title={t('seekers.riskHint')}>
                                  {t('seekers.risk')} <Coins amount={potAmount ?? 0} size={12} />
                                </span>
                              ))}
                          </>
                        ) : maxStake > 0 ? (
                          <span className="seek-chip seek-chip-money"><Coins amount={maxStake} size={12} /></span>
                        ) : (
                          <span className="seek-chip seek-chip-free">{t('tourn.free')}</span>
                        )}
                        {tcKey && <span className="seek-chip seek-chip-tc">{t(tcKey)}</span>}
                        {/* Havuz eşleşmeleri her zaman puanlı (RoomController::matchmaking mode='ranked').
                            Bilgi amaçlı rozet: bu maç rating'i etkiler. */}
                        <span className="seek-chip seek-chip-rated">{t('seekers.rated')}</span>
                        {hasRange && rangeLabel && (
                          <span className="seek-chip seek-chip-level" title={t('seekers.seeksRange')}>
                            {t('seekers.seeksRange')}: {rangeLabel}
                          </span>
                        )}
                      </span>
                    ) : (
                      <span className="seek-avail">{t('online.st.ready')}</span>
                    )}
                  </span>
                  {/* Kendi aramam -> İptal. Başkası seeking -> kuyruğa katıl (eşleş); available -> davet et. */}
                  {self && s.kind === 'seeking' && onCancelSeek ? (
                    <span className="online-actions">
                      <Button variant="outline" size="default" className="online-act seek-cancel" title={t('mp.cancel')} onClick={onCancelSeek}>
                        {t('mp.cancel')}
                      </Button>
                    </span>
                  ) : !self && s.kind === 'seeking' && onJoin ? (
                    <span className="online-actions">
                      {eligible ? (
                        <Button variant="default" size="default" className="online-act seek-act-text" title={t('seekers.join')} onClick={() => onJoin(s)}>
                          {t('seekers.playNow')}
                        </Button>
                      ) : (
                        <Button variant="outline" size="default" className="online-act seek-act-text" disabled title={t('level.outOfRange')}>
                          {t('level.outOfRange')}
                        </Button>
                      )}
                    </span>
                  ) : !self && s.kind === 'available' && onInvite ? (
                    <span className="online-actions">
                      <Button variant="default" size="default" className="online-act seek-act-text" title={t('online.invite')} onClick={() => onInvite({ id: s.id, name: s.name, avatar: s.avatar, rating: s.rating })}>
                        {t('seekers.createGame')}
                      </Button>
                    </span>
                  ) : null}
                </div>
              )
            })}
          </div>
          <Pager page={curPage} total={list.length} pageSize={PAGE_SIZE} maxPages={MAX_PAGES} onPage={setPage} />
        </>
      )}
    </div>
  )
}

// ---- Siralama (rating / coin) ----
export function RankingPanel({
  currentName,
  onProfile,
  onOpen,
}: {
  currentName?: string
  onProfile: (id: number) => void
  onOpen?: () => void // baslik -> Liderlik Tablosu sayfasi (/lider-tablosu)
}) {
  const { t } = useT()
  const [by, setBy] = useState<'rank' | 'rating' | 'pr'>('rank')
  const [rows, setRows] = useState<LeaderRow[] | null>(null)
  const [prRows, setPrRows] = useState<PrLeaderRow[] | null>(null)
  const [page, setPage] = useState(0) // 0-tabanli; her sayfa 10 kisi (en fazla 100 = 10 sayfa)

  const PAGE_SIZE = 10
  const MAX_PAGES = 10 // en fazla 100 kisi
  // Telefonda parmakla sayfa değiştir (aktif sekmenin satır sayısına göre sayfa adedi).
  const activeTotal = by === 'pr' ? (prRows?.length ?? 0) : (rows?.length ?? 0)
  const rankPageCount = Math.min(MAX_PAGES, Math.max(1, Math.ceil(activeTotal / PAGE_SIZE)))
  const swipe = useSwipePage(page, rankPageCount, setPage)

  useEffect(() => {
    let alive = true
    setPage(0) // sekme degisince ilk sayfaya dön
    // NOT: setRows(null) YOK -> tab degisince liste cokup sayfa kisalmaz (scroll yukari
    // atlamasin). Eski satirlar yeni veri gelene kadar durur; ilk yuklemede zaten null.
    if (by === 'pr') {
      prLeaderboard(100) // ilk 100 (10'ar sayfalanir)
        .then((r) => alive && setPrRows(r.players))
        .catch(() => alive && setPrRows([]))
    } else if (by === 'rank') {
      // Ünvan sekmesi: efektif rütbeye göre sıralı (modal Liderlik ile aynı endpoint).
      rankLeaderboard(100)
        .then((r) => alive && setRows(r))
        .catch(() => alive && setRows([]))
    } else {
      leaderboard(100, 'rating') // ilk 100 (10'ar sayfalanir)
        .then((r) => alive && setRows(r))
        .catch(() => alive && setRows([]))
    }
    return () => {
      alive = false
    }
  }, [by])

  // Tab'a basinca veriyi HEMEN temizle -> spinner ANINDA cikar (modal Liderlik ile ayni).
  // Eskiden setRows(null) YOKTU (eski liste duruyordu) -> tab gecisinde loader gorunmuyordu.
  // Panel yuksekligi .rank-loading min-height ile sabit -> liste cokup scroll atlamaz.
  const changeTab = (next: typeof by) => {
    if (next === by) return
    setRows(null)
    setPrRows(null)
    setPage(0)
    setBy(next)
  }

  // Modal Liderlik Tablosu ile AYNI pager (paylasilan Pager: lb-pager sinifi + oklar).
  const renderPager = (total: number) => (
    <Pager page={page} total={total} pageSize={PAGE_SIZE} maxPages={MAX_PAGES} onPage={setPage} />
  )

  return (
    <div className="home-panel rank-panel swiss-panel">
      {onOpen ? (
        <button type="button" className="home-panel-head hph-link" onClick={onOpen} title={t('lb.title')}>
          <Icon name="trophy" size={17} /> {t('lb.title')}
        </button>
      ) : (
        <div className="home-panel-head">
          <Icon name="trophy" size={17} /> {t('lb.title')}
        </div>
      )}
      <div className="rank-tabs">
        <Button type="button" variant={by === 'rank' ? 'default' : 'ghost'} aria-pressed={by === 'rank'} onClick={() => changeTab('rank')}>
          {t('lb.byRank')}
        </Button>
        <Button type="button" variant={by === 'rating' ? 'default' : 'ghost'} aria-pressed={by === 'rating'} onClick={() => changeTab('rating')}>
          {t('lb.rating')}
        </Button>
        <Button type="button" variant={by === 'pr' ? 'default' : 'ghost'} aria-pressed={by === 'pr'} onClick={() => changeTab('pr')}>
          {t('lb.byPr')}
        </Button>
      </div>
      {by === 'pr' ? (
        prRows === null ? (
          <div className="rank-loading"><Loading /></div>
        ) : prRows.length === 0 ? (
          <div className="home-panel-empty">{t('lb.prEmpty')}</div>
        ) : (
          <>
          <div className="rank-list" {...swipe.handlers} style={{ touchAction: 'pan-y' }}>
            {prRows.slice(page * PAGE_SIZE, page * PAGE_SIZE + PAGE_SIZE).map((r) => (
              <button
                key={r.rank}
                className={`rank-row ${currentName && r.name === currentName ? 'mine' : ''}`}
                onClick={() => { if (swipe.consumeDrag()) return; if (r.id) onProfile(r.id) }}
              >
                <span className={`rank-no${r.rank <= 3 ? ' rank-medal rank-medal-' + r.rank : ''}`}>{r.rank}</span>
                <span className="rank-name">
                  {/* Rutbe site genelinde TEK kaynaktan: rating (PR sekmesinde de). */}
                  <PlayerIdentity userId={r.id} name={r.name} rating={r.rating} avatar={r.avatar} frame={r.frame} size={30} rankSize="md" premium={r.premium} animated />
                </span>
                <span className="rank-flag">
                  <CountryFlag code={r.country} size={22} />
                </span>
                <span className="rank-val lb-pr-val">{r.career_pr.toFixed(2)}</span>
              </button>
            ))}
          </div>
          {renderPager(prRows.length)}
          </>
        )
      ) : rows === null ? (
        <div className="rank-loading"><Loading /></div>
      ) : rows.length === 0 ? (
        <div className="home-panel-empty">{t('lb.empty')}</div>
      ) : (
        <>
        <div className="rank-list" {...swipe.handlers} style={{ touchAction: 'pan-y' }}>
          {rows.slice(page * PAGE_SIZE, page * PAGE_SIZE + PAGE_SIZE).map((r) => (
            <button
              key={r.rank}
              className={`rank-row ${currentName && r.name === currentName ? 'mine' : ''}`}
              onClick={() => { if (swipe.consumeDrag()) return; if (r.id) onProfile(r.id) }}
            >
              <span className={`rank-no${r.rank <= 3 ? ' rank-medal rank-medal-' + r.rank : ''}`}>
                {r.rank}
              </span>
              <span className="rank-name">
                <PlayerIdentity userId={r.id} name={r.name} rating={r.rating} avatar={r.avatar} frame={r.frame} size={30} rankSize="md" premium={r.premium} animated />
              </span>
              <span className="rank-flag">
                <CountryFlag code={r.country} size={22} />
              </span>
              {by === 'rank' ? (
                // Ünvan sekmesi: rating + PR birlikte (ünvan isim altında zaten gösterilir).
                <span className="rank-val rank-combo">
                  <span className="rank-combo-rating">{r.rating}</span>
                  <span className="lb-pr-val">{r.career_pr != null ? r.career_pr.toFixed(2) : '–'}</span>
                </span>
              ) : (
                <span className="rank-val">{r.rating}</span>
              )}
            </button>
          ))}
        </div>
        {renderPager(rows.length)}
        </>
      )}
    </div>
  )
}

// ---- Turnuvalar (tam genislik panel; icinde cok turnuva) ----
export function TournamentsPanel({
  tourns,
  onOpen,
  loggedIn = false,
  onJoin,
  onLeave,
  onLogin,
  onRefresh,
}: {
  tourns: Tournament[]
  onOpen: () => void
  loggedIn?: boolean
  onJoin?: (id: number) => Promise<void> | void
  onLeave?: (id: number) => Promise<void> | void
  onLogin?: () => void
  /** Listeyi sunucudan yeniden çek (geri sayım bitince durum open -> running yansısın). */
  onRefresh?: () => void
}) {
  const { t, lang } = useT()
  const [busy, setBusy] = useState<number | null>(null)
  const [idx, setIdx] = useState(0) // kayan slider SAYFA konumu (0-tabanlı; her sayfa `per` turnuva)
  // Aynı anda kaç turnuva görünsün: masaüstü 3, dar ekran 1 (kartlar ezilmesin).
  const [per, setPer] = useState(3)
  useEffect(() => {
    const mq = window.matchMedia('(max-width: 640px)')
    const apply = () => setPer(mq.matches ? 1 : 3)
    apply()
    mq.addEventListener('change', apply)
    return () => mq.removeEventListener('change', apply)
  }, [])
  // Başlama zamanı EN YAKIN olan ilk sırada (starts_at artan); tarihsizler sona.
  const ordered = [...tourns].sort(
    (a, b) =>
      (a.starts_at ? new Date(a.starts_at).getTime() : Infinity) -
      (b.starts_at ? new Date(b.starts_at).getTime() : Infinity),
  )
  const pages = Math.max(1, Math.ceil(ordered.length / per))
  const cur = Math.min(idx, pages - 1) // liste/per değişince taşmayı önle
  // Parmakla yatay kaydırma (BannerSlider ile AYNI Pointer Events deseni): eşiği aşan sürükleme
  // bir sonraki/önceki sayfaya geçer; draggedRef sürükleme sonrası kart/KATIL tıklamasını bastırır
  // (kaydırırken kart kazara açılmasın). Dikey sürükleme .tourn-carousel'in touch-action:pan-y'si
  // ile sayfayı kaydırmaya devam eder. Döngülü: sondan ileri -> başa (ok/nokta ile aynı mantık).
  const dragX = useRef<number | null>(null)
  const draggedRef = useRef(false)
  const SWIPE_MIN = 40
  const onPointerDown = (e: PointerEvent) => {
    if (pages <= 1) return
    dragX.current = e.clientX
    draggedRef.current = false
  }
  const onPointerMove = (e: PointerEvent) => {
    if (dragX.current == null) return
    if (Math.abs(e.clientX - dragX.current) > 8) draggedRef.current = true
  }
  const onPointerUp = (e: PointerEvent) => {
    if (dragX.current == null) return
    const dx = e.clientX - dragX.current
    dragX.current = null
    if (Math.abs(dx) >= SWIPE_MIN) setIdx(dx < 0 ? (cur + 1) % pages : (cur - 1 + pages) % pages)
  }
  const act = async (id: number, fn?: (id: number) => Promise<void> | void) => {
    if (!fn || busy) return
    setBusy(id)
    try {
      await fn(id)
    } finally {
      setBusy(null)
    }
  }
  // Boş olsa bile kutuyu GÖSTER (owner isteği): başlık + "aktif turnuva yok" notu.
  return (
    <div className="home-panel tourn-panel swiss-panel">
      <button type="button" className="home-panel-head hph-link" onClick={onOpen} title={t('menu.tournaments')}>
        <Icon name="trophy" size={18} /> {t('menu.tournaments')}
        {tourns.length > 0 && <span className="panel-count">{tourns.length}</span>}
      </button>
      {tourns.length === 0 ? (
        <div className="tourn-empty">{t('tourn.empty')}</div>
      ) : (
      <div
        className="tourn-carousel"
        onPointerDown={onPointerDown}
        onPointerMove={onPointerMove}
        onPointerUp={onPointerUp}
        onPointerCancel={() => (dragX.current = null)}
      >
      <div className="tourn-viewport">
      <div className="tourn-track" style={{ transform: `translateX(-${cur * 100}%)` }}>
        {ordered.map((tr) => {
          // size 0 = sinirsiz kontenjan -> ASLA dolu degil (yoksa count>=0 hep dolu gorunur).
          const full = tr.size > 0 && tr.count >= tr.size
          // Odul tablosu: prizes varsa ilk 3 sira (1./2./3.), yoksa eski prize_coins
          const prizeList =
            tr.prizes && tr.prizes.length > 0
              ? tr.prizes.slice(0, 3)
              : tr.prize_coins
                ? [{ coins: tr.prize_coins }]
                : []
          const moreP = (tr.prizes?.length ?? 0) - prizeList.length
          // Tarih: baslama zamani (yoksa gizli). Dile gore biciml.
          const dateText = tr.starts_at
            ? new Date(tr.starts_at).toLocaleString(lang === 'tr' ? 'tr-TR' : lang, {
                day: 'numeric',
                month: 'long',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
              })
            : null
          // Belirgin başlama saati: "Bugün 12:00" / "Yarın 17:00" / "8 Ara 20:00" (geri sayımdan saat okunmuyordu)
          const loc = lang === 'tr' ? 'tr-TR' : lang
          let startAt: string | null = null
          if (tr.starts_at) {
            const d = new Date(tr.starts_at)
            const days = Math.round(
              (new Date(d).setHours(0, 0, 0, 0) - new Date().setHours(0, 0, 0, 0)) / 86400000,
            )
            const hm = d.toLocaleTimeString(loc, { hour: '2-digit', minute: '2-digit' })
            const day =
              days === 0 || days === 1
                ? new Intl.RelativeTimeFormat(loc, { numeric: 'auto' }).format(days, 'day')
                : d.toLocaleDateString(loc, { day: 'numeric', month: 'short' })
            startAt = `${day.charAt(0).toLocaleUpperCase(loc)}${day.slice(1)} ${hm}`
          }
          return (
            <div className="tourn-slide" key={tr.id} style={{ flex: `0 0 ${100 / per}%` }}>
            <div
              className="tourn-row"
              role="button"
              tabIndex={0}
              onClick={() => {
                if (draggedRef.current) {
                  draggedRef.current = false
                  return // sürükleme oldu -> tıklamayı yut (kart kazara açılmasın)
                }
                onOpen()
              }}
              onKeyDown={(e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                  e.preventDefault()
                  onOpen()
                }
              }}
            >
              {/* HERO: canlı geri sayım EN ÜSTTE — tek baskın tipografik eleman (yalnız kayıt açık) */}
              {tr.status === 'open' && tr.starts_at && (
                <div className="tr-clock">
                  {startAt && <span className="tr-clock-at">{startAt}</span>}
                  <span className="tr-clock-lbl">{t('tourn.startsIn')}</span>
                  <Countdown
                    target={tr.starts_at}
                    className="tr-cd"
                    // Süre dolunca sunucu (autoStartDue) turnuvayı başlatır -> birkaç sn sonra listeyi
                    // tazele; yoksa kart 30sn'lik poll'a kadar "Başlıyor…/Kayıt açık"ta asılı kalıyordu.
                    onExpire={onRefresh ? () => setTimeout(onRefresh, 4000) : undefined}
                  />
                </div>
              )}
              {/* Durum işareti (flush-left kicker) */}
              <span className={`tr-status tr-status-${tr.status}`}>
                <span className="tr-dot" aria-hidden="true" />
                {t(`tourn.status.${tr.status}`)}
              </span>
              {/* Editöryal başlık */}
              <span className="tr-name">{tr.name}</span>
              {/* Sessiz veri şeridi: tarih · katılımcı (hairline ayraç) */}
              <div className="tr-stats">
                {dateText && <span className="tr-stat tr-date">{dateText}</span>}
                <span className="tr-stat tr-ppl" data-full={full || undefined}>
                  <b>{tr.count}</b>
                  {tr.size > 0 && <span className="tr-count-sep">/{tr.size}</span>} {t('tourn.players')}
                </span>
              </div>
              {/* Erişim (Premium / Herkese açık) + giriş ücreti (0 -> Ücretsiz) */}
              <div className="tr-tags">
                {tr.premium_only ? (
                  <span className="tourn-access tourn-access-premium">
                    <PremiumCrown size={13} /> {t('tourn.premiumOnly')}
                  </span>
                ) : (
                  <span className="tourn-access tourn-access-all">
                    <Icon name="users" size={13} /> {t('tourn.public')}
                  </span>
                )}
                <span className={`tr-fee${(tr.entry_fee_try ?? 0) > 0 || tr.entry_fee ? '' : ' tr-fee-free'}`}>
                  <Icon name="ticket" size={13} />
                  {(tr.entry_fee_try ?? 0) > 0 ? (
                    `${(tr.entry_fee_try! / 100).toLocaleString('tr-TR', { maximumFractionDigits: 2 })} ₺`
                  ) : tr.entry_fee ? (
                    <Coins amount={tr.entry_fee} size={13} />
                  ) : (
                    t('tourn.free')
                  )}
                </span>
              </div>
              {/* Footer: ödül (sol) + KATIL (sağ), hairline üzerinde */}
              {(prizeList.length > 0 || tr.status === 'open') && (
                <div className="tr-foot">
                  {prizeList.length > 0 ? (
                    <span className="tr-prizes" title={t('tourn.prizePool')}>
                      <Icon name="trophy" size={13} />
                      {prizeList.map((p, i) => (
                        <span key={i} className="tr-prize-item">
                          {p.coins.toLocaleString('tr-TR')}
                        </span>
                      ))}
                      {moreP > 0 && <span className="tr-prize-more">+{moreP}</span>}
                    </span>
                  ) : (
                    <span />
                  )}
                  {tr.status === 'open' && (
                    <button
                      type="button"
                      className={`tr-act${tr.joined ? ' tr-act-leave' : ''}`}
                      disabled={busy === tr.id || (!tr.joined && full)}
                      onClick={(e) => {
                        e.stopPropagation()
                        if (draggedRef.current) {
                          draggedRef.current = false
                          return // sürükleme sonrası kazara katıl/ayrıl tetiklenmesin
                        }
                        if (!loggedIn) {
                          onLogin?.()
                        } else if (tr.joined) {
                          act(tr.id, onLeave)
                        } else {
                          act(tr.id, onJoin)
                        }
                      }}
                    >
                      {busy === tr.id
                        ? '…'
                        : tr.joined
                          ? t('tourn.leave')
                          : !full
                            ? t('tourn.join')
                            : t('tourn.full')}
                      {busy !== tr.id && !tr.joined && !full && (
                        <Icon name="arrow-right" size={14} className="tr-act-arrow" />
                      )}
                    </button>
                  )}
                </div>
              )}
            </div>
            </div>
          )
        })}
      </div>
      </div>
      {pages > 1 && (
        <div className="tourn-cnav">
          {/* Döngülü: başta/sonda kilitlenmez; sondan ileri -> en başa, baştan geri -> en sona. */}
          <button
            type="button"
            className="tourn-cnav-arrow"
            onClick={() => setIdx((cur - 1 + pages) % pages)}
            aria-label={t('lb.prev')}
          >
            <Icon name="caret-left" size={16} />
          </button>
          <span className="tourn-dots">
            {Array.from({ length: pages }).map((_, i) => (
              <button
                key={i}
                type="button"
                className={`tourn-dot ${i === cur ? 'active' : ''}`}
                aria-current={i === cur ? 'true' : undefined}
                aria-label={`${i + 1}`}
                onClick={() => setIdx(i)}
              />
            ))}
          </span>
          <button
            type="button"
            className="tourn-cnav-arrow"
            onClick={() => setIdx((cur + 1) % pages)}
            aria-label={t('lb.next')}
          >
            <Icon name="caret-right" size={16} />
          </button>
        </div>
      )}
      </div>
      )}
    </div>
  )
}

// Medya yolu: mutlak/kok-baslangicli ise oldugu gibi, degilse /uploads/ oneki (ContentView ile ayni).
const calMediaSrc = (img?: string | null): string | undefined => {
  if (!img) return undefined
  return /^(https?:|\/)/.test(img) ? img : '/uploads/' + img
}

// Baslik -> URL slug (ContentView.slugify ile ayni kural; haber detayini acmak icin).
const TR_SLUG: Record<string, string> = {
  ç: 'c', ğ: 'g', ı: 'i', ö: 'o', ş: 's', ü: 'u', İ: 'i', Ç: 'c', Ğ: 'g', Ö: 'o', Ş: 's', Ü: 'u',
}
const newsSlug = (s: string): string =>
  s
    .replace(/[çğıöşüİÇĞÖŞÜ]/g, (c) => TR_SLUG[c] ?? c)
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')

// ---- Haberler (ana sayfa yan kutusu; Online Turnuvalar boyutunda) ----
// En son 3 haber: solda ufak kapak resmi + baslik + yayin tarihi. Satir -> haber detayi.
export function NewsPanel({ onOpen, onOpenNews }: { onOpen: () => void; onOpenNews: (slug: string) => void }) {
  const { t, lang } = useT()
  const [items, setItems] = useState<Content[] | null>(null)
  useEffect(() => {
    let alive = true
    listContents('news')
      .then((n) => alive && setItems(n.slice(0, 3)))
      .catch(() => alive && setItems([]))
    return () => {
      alive = false
    }
  }, [])
  const locale = lang === 'tr' ? 'tr-TR' : lang
  const fmtDate = (c: Content): string | null => {
    const d = c.event_at ?? c.created_at
    if (!d) return null
    const dt = new Date(d)
    return Number.isNaN(dt.getTime())
      ? null
      : dt.toLocaleDateString(locale, { day: 'numeric', month: 'long', year: 'numeric' })
  }
  return (
    <div className="home-panel news-panel swiss-panel">
      <button type="button" className="home-panel-head hph-link" onClick={onOpen} title={t('home.news.title')}>
        <Icon name="chat" size={18} /> {t('home.news.title')}
        {items && items.length > 0 && <span className="panel-count">{items.length}</span>}
      </button>
      {items === null ? (
        <Loading />
      ) : items.length === 0 ? (
        <div className="home-panel-empty">{t('home.news.empty')}</div>
      ) : (
        <>
          <div className="news-list">
            {items.map((n) => {
              const cover = calMediaSrc(n.image)
              const date = fmtDate(n)
              return (
                <button key={n.id} className="news-row" onClick={() => onOpenNews(newsSlug(n.title))}>
                  {cover ? (
                    <img className="news-thumb" src={cover} alt={n.title} loading="lazy" />
                  ) : (
                    <span className="news-thumb news-thumb-ph" aria-hidden="true">
                      <Icon name="chat" size={16} />
                    </span>
                  )}
                  <span className="news-main">
                    <span className="news-title">{n.title}</span>
                    {date && (
                      <span className="news-date">
                        <Icon name="calendar" size={12} /> {date}
                      </span>
                    )}
                  </span>
                  <Icon name="arrow-right" size={15} className="news-go" />
                </button>
              )
            })}
          </div>
          {/* Alt link: tum haberler sayfasina gecer */}
          <button type="button" className="news-all" onClick={onOpen}>
            {t('home.news.all')} <Icon name="arrow-right" size={14} />
          </button>
        </>
      )}
    </div>
  )
}
// Takvim balonundaki tek satir: {isim, varsa yuvarlak kurum logosu}.
type CalItem = { name: string; logo?: string }

// Ana sayfa mini takvim (slider altinda, canli maclar boyutunda). Turnuva baslama
// gunleri isaretli; bugun vurgulu. Panel/gun tiklayinca Turnuva Takvimi'ni acar.
export function CalendarPanel({ tourns, onOpen, title }: { tourns: Tournament[]; onOpen: () => void; title: string }) {
  const { lang } = useT()
  const today = new Date()
  const [view, setView] = useState(() => ({ y: today.getFullYear(), m: today.getMonth() }))
  // Hover balonu (native title yerine): sabit konumlu, gun uzerine gelince isim(ler)i gosterir.
  const [tip, setTip] = useState<{ x: number; y: number; arrow: number; below: boolean; day: number; tourn: CalItem[]; event: CalItem[] } | null>(null)
  // Turnuva Takvimi etkinlikleri (dis aktivite/turnuva) -> kiremit. Bizim site turnuvalari (tourns) -> yesil.
  const [events, setEvents] = useState<Content[]>([])
  // Kurum adi -> yuvarlak logo (etkinlik satirinin basina konur). organizer adi = kurum basligi.
  const [kurumLogos, setKurumLogos] = useState<Record<string, string>>({})
  useEffect(() => {
    let alive = true
    listContents('event')
      .then((e) => alive && setEvents(e))
      .catch(() => {})
    listContents('kurum')
      .then((ks) => {
        if (!alive) return
        const map: Record<string, string> = {}
        for (const k of ks) if (k.title && k.image) map[k.title] = k.image
        setKurumLogos(map)
      })
      .catch(() => {})
    return () => {
      alive = false
    }
  }, [])
  const locale = lang === 'tr' ? 'tr-TR' : lang
  const first = new Date(view.y, view.m, 1)
  const daysInMonth = new Date(view.y, view.m + 1, 0).getDate()
  const startOffset = (first.getDay() + 6) % 7 // Pazartesi-basli
  // gun -> ogeler (ayri: bizim turnuvalar / dis etkinlikler); her oge {isim, varsa logo}.
  const tournMap = new Map<number, CalItem[]>() // yesil
  const eventMap = new Map<number, CalItem[]>() // kiremit
  const mark = (map: Map<number, CalItem[]>, day: number, item: CalItem) => {
    const arr = map.get(day) ?? []
    arr.push(item)
    map.set(day, arr)
  }
  // Bizim turnuvalar: tek gun (starts_at). Logo = duzenleyen kurumun logosu (varsa).
  for (const tr of tourns) {
    if (!tr.starts_at) continue
    const d = new Date(tr.starts_at)
    if (d.getFullYear() === view.y && d.getMonth() === view.m)
      mark(tournMap, d.getDate(), { name: tr.name, logo: calMediaSrc(tr.organizer?.logo) })
  }
  // Dis etkinlikler: yapisal bitis tarihi YOK -> aciklamadaki "18-19-20 Eylul" gibi
  // gun araligini ayristirip TUM gunleri isaretle (cok gunlu turnuvalar).
  const TR_MONTHS = 'ocak|şubat|subat|mart|nisan|mayıs|mayis|haziran|temmuz|ağustos|agustos|eylül|eylul|ekim|kasım|kasim|aralık|aralik'
  const rangeRe = new RegExp(`(\\d{1,2}(?:\\s*[-–]\\s*\\d{1,2})+)\\s*(?:${TR_MONTHS})`, 'i')
  for (const ev of events) {
    if (!ev.event_at) continue
    const base = new Date(ev.event_at)
    // Etkinlik satirinin basina konacak yuvarlak logo: duzenleyen kurumun logosu (varsa).
    const evItem: CalItem = { name: ev.title, logo: calMediaSrc(kurumLogos[ev.organizer ?? '']) }
    // 1) YAPISAL bitis tarihi (event_end) varsa: baslangic..bitis TUM gunler (en dogru).
    if (ev.event_end) {
      const end = new Date(ev.event_end)
      // gun-gun ilerle; yalniz goruntulenen aya dusenleri isaretle.
      const cur = new Date(base.getFullYear(), base.getMonth(), base.getDate())
      const last = new Date(end.getFullYear(), end.getMonth(), end.getDate())
      let guard = 0
      while (cur <= last && guard++ < 40) {
        if (cur.getFullYear() === view.y && cur.getMonth() === view.m) mark(eventMap, cur.getDate(), evItem)
        cur.setDate(cur.getDate() + 1)
      }
      continue
    }
    // 2) Bitis yoksa: aciklamadaki "18-19-20 Eylul" araligini ayristir (fallback).
    if (base.getFullYear() !== view.y || base.getMonth() !== view.m) continue
    let days = [base.getDate()]
    const m = (ev.body ?? '').match(rangeRe)
    if (m) {
      const nums = m[1].split(/[-–]/).map((x) => parseInt(x.trim(), 10)).filter((n) => n >= 1 && n <= 31)
      if (nums.length >= 2) {
        const lo = Math.min(...nums), hi = Math.max(...nums)
        days = []
        for (let d = lo; d <= hi; d++) days.push(d)
      }
    }
    for (const day of days) mark(eventMap, day, evItem)
  }
  const monthLabel = first.toLocaleDateString(locale, { month: 'long', year: 'numeric' })
  const wd: string[] = []
  for (let i = 0; i < 7; i++) {
    wd.push(new Date(2024, 0, 1 + i).toLocaleDateString(locale, { weekday: 'short' })) // 2024-01-01 = Pazartesi
  }
  const cells: (number | null)[] = []
  for (let i = 0; i < startOffset; i++) cells.push(null)
  for (let d = 1; d <= daysInMonth; d++) cells.push(d)
  const isToday = (d: number) =>
    today.getFullYear() === view.y && today.getMonth() === view.m && today.getDate() === d
  const prev = () => setView((v) => (v.m === 0 ? { y: v.y - 1, m: 11 } : { y: v.y, m: v.m - 1 }))
  const next = () => setView((v) => (v.m === 11 ? { y: v.y + 1, m: 0 } : { y: v.y, m: v.m + 1 }))

  return (
    <div className="home-panel cal-panel swiss-panel">
      <div className="home-panel-head cal-head">
        <span className="cal-title">
          <Icon name="calendar-dots" size={18} /> {title}
        </span>
        <div className="cal-nav">
          <button type="button" onClick={prev} aria-label="prev">‹</button>
          <span className="cal-month">{monthLabel}</span>
          <button type="button" onClick={next} aria-label="next">›</button>
        </div>
      </div>
      <div className="cal-grid cal-wd">
        {wd.map((w, i) => (
          <span key={i} className="cal-wd-cell">{w}</span>
        ))}
      </div>
      <div className="cal-grid cal-days">
        {cells.map((d, i) => {
          if (d === null) return <span key={i} className="cal-cell empty" />
          const tn = tournMap.get(d) // yesil (bizim turnuvalar)
          const en = eventMap.get(d) // kiremit (dis etkinlikler)
          const title = [...(tn ?? []), ...(en ?? [])].map((it) => it.name).join(' · ')
          // Gun numarasi rengi: turnuva varsa yesil, yoksa etkinlik varsa kiremit.
          const kind = tn ? 'tourn' : en ? 'event' : ''
          const marked = !!(tn || en)
          return (
            <button
              key={i}
              type="button"
              className={`cal-cell ${isToday(d) ? 'today' : ''} ${kind ? 'has-ev cal-' + kind : ''}`}
              onClick={onOpen}
              aria-label={title || String(d)}
              onMouseEnter={(e) => {
                if (!marked) return
                const cell = e.currentTarget as HTMLElement
                const r = cell.getBoundingClientRect()
                // Ilk (ve ikinci) satirdaki gunlerde balon yukari acilirsa ay basligini/
                // gun adlarini orter -> bu satirlarda hucrenin ALTINA ac (deterministik).
                const row = Math.floor(i / 7)
                const below = row <= 1
                // Balon body'ye portal edildigi icin viewport'a gore konumlanir; balonu
                // viewport icinde tut (sag/sol kenardan tasmasin). Balon merkezi gunden
                // kaydiginda ok (arrow) gercek gune dogru kayar.
                const cx = r.left + r.width / 2
                const halfW = 130 // max-width 260 / 2
                const margin = 10
                const vw = window.innerWidth
                const lo = margin + halfW
                const hi = vw - margin - halfW
                const x = lo <= hi ? Math.max(lo, Math.min(hi, cx)) : cx
                setTip({
                  x,
                  y: below ? r.bottom : r.top,
                  arrow: cx - x, // ok, balon merkezine gore bu kadar kayar
                  below,
                  day: d,
                  tourn: tn ?? [],
                  event: en ?? [],
                })
              }}
              onMouseLeave={() => setTip((cur) => (cur && cur.day === d ? null : cur))}
            >
              <span className="cal-daynum">{d}</span>
              {tn && (
                <span className="cal-evname ev-tourn">
                  {tn[0].name}
                  {tn.length > 1 ? ` +${tn.length - 1}` : ''}
                </span>
              )}
              {en && (
                <span className="cal-evname ev-event">
                  {en[0].name}
                  {en.length > 1 ? ` +${en.length - 1}` : ''}
                </span>
              )}
            </button>
          )
        })}
      </div>
      <div className="cal-foot">
        <Button variant="outline" className="w-full" onClick={onOpen}>
          <Icon name="calendar-dots" size={16} /> {title}
        </Button>
      </div>
      {tip &&
        (tip.tourn.length > 0 || tip.event.length > 0) &&
        // Portal document.body'ye: takvim, transform'lu/overflow'lu bir kabuk (scroll-away
        // lobi) icinde oldugundan position:fixed balon o kabuga gore konumlanip KIRPILIYORDU
        // ("okunmuyor"). Portal ile balon viewport'a gore dogru yerde ve kirpilmadan cikar.
        createPortal(
          <div
            className={`cal-balloon ${tip.below ? 'below' : ''}`}
            style={{ left: tip.x, top: tip.y, ['--arrow' as string]: `${tip.arrow}px` }}
            role="tooltip"
          >
            {tip.tourn.map((it, k) => (
              <div key={'t' + k} className="calb-row calb-tourn">
                {it.logo ? (
                  <img className="calb-logo" src={it.logo} alt="" loading="lazy" />
                ) : (
                  <span className="calb-dot" />
                )}{' '}
                {it.name}
              </div>
            ))}
            {tip.event.map((it, k) => (
              <div key={'e' + k} className="calb-row calb-event">
                {it.logo ? (
                  <img className="calb-logo" src={it.logo} alt="" loading="lazy" />
                ) : (
                  <span className="calb-dot" />
                )}{' '}
                {it.name}
              </div>
            ))}
          </div>,
          document.body,
        )}
    </div>
  )
}
