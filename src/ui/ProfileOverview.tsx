import { useEffect, useState, type CSSProperties, type ReactNode } from 'react'
import { myChatReports, type MyChatReport } from '../api'
import { Icon } from './Icon'
import { useEscape } from './useEscape'
import { useT } from '../i18n'
import ProfileStats from './ProfileStats'
import Achievements from './Achievements'
import AvatarFrame from './AvatarFrame'
import PremiumCrown from './PremiumCrown'
import RoleBadge from './RoleBadge'
import { DivisionChip } from './Badges'
import { Coins } from './Coins'
import './profileShopLink.css'
import { CountryFlag } from './Flag'
import SetupBoard from './SetupBoard'
import { useBoardDir } from './boardDirection'
import { useSwapStones } from './pieceColors'
import BoardPicker, { type BoardThemeOpt } from './BoardPicker'
import MembershipCard from './MembershipCard'
import AddressBook from './AddressBook'
import { Button } from '@/components/ui/button'
import { countryName } from '../countries'
import { type AvatarFrameDef } from './avatarFrames'
import type { ServerUser } from '../api'

// Sahip olunan tahta/cerceve icin gevsek tip (App'ten gelir)
interface BoardOpt {
  id: string
  name: string
  panel?: string
  a: string
  b: string
  checker?: string
  light?: string
  price?: number
  rarity?: string
  pointStyle?: 'sharp' | 'rounded'
  surface?: 'plain' | 'gradient' | 'felt' | 'wood'
  checkerStyle?: 'flat' | 'gloss' | 'ice' | 'ring' | 'neon'
  pointImgA?: string
  pointImgB?: string
  pointFitA?: import('../boardThemes').PointFit
  pointFitB?: import('../boardThemes').PointFit
  pointImgs?: Record<number, string>
  pointFits?: Record<number, import('../boardThemes').PointFit>
  surfaceImgLeft?: string
  surfaceImgRight?: string
  surfaceOpacity?: number
  pointTexts?: Record<number, string>
}

interface Props {
  user: ServerUser
  avatar?: string | null
  boardTheme: string
  ownedBoards: BoardOpt[]
  ownedFrames: AvatarFrameDef[]
  ownedCheckers: number // sahip olunan pul tasarimi sayisi (sekme rozeti)
  onEdit: () => void
  onLogout?: () => void
  onSelectBoard?: (id: string) => void // profilden tahta rengi değiştir
  onSelectFrame?: (id: string | null) => void // profilden avatar çerçevesi değiştir
  onClose: () => void
  // Uyelik karti (baslikin altinda). Bildirimler artik Mesajlar'da (birlesti).
  onRenew?: () => void
  onToggleAutoRenew?: (enabled: boolean) => void
  // E-posta dogrulama uyarisi uyelik kartinda gosterilir (profil formundan tasindi).
  emailUnverified?: boolean
  resendState?: 'idle' | 'sending' | 'sent'
  onResendVerification?: () => void
  onUserUpdate?: (u: ServerUser) => void // telefon OTP dogrulaninca global user guncelle
  onOpenMatchHistory?: (matchId?: number) => void // Mac Analizleri sayfasi (id verilirse o mac acilir)
  onOpenAchievements?: () => void // Basarimlar (rozet galerisi)
  onOpenShop?: (tab: 'frame' | 'board') => void // (kullanılmıyor; geriye dönük)
  onOpenOrders?: () => void // Siparişlerim (sol menüden kaldırıldı -> profilden açılır)
  // "Tümü" bölümleri: profil Tahta/Avatar sekmelerinin altında TÜM tasarımlar + satın al
  allBoards?: BoardThemeOpt[] // tüm tahtalar (owned + kilitli)
  coins?: number
  onBuyItem?: (shopId: string) => void // 'theme.<id>' / 'frame.<id>' satın al
  framesSlot?: ReactNode // FrameShop: tüm çerçeveler + satın al/kuşan
  checkersSlot?: ReactNode // CheckerShop (embedded): pul tasarımları + satın al/seç
  // Kontrollu sekme (URL'e yansisin diye App'ten gelir; verilmezse ic state ile calisir)
  tab?: ProfTab
  onTabChange?: (tab: ProfTab) => void
}

type ProfTab = 'frames' | 'boards' | 'checkers' | 'stats' | 'badges' | 'addresses' | 'reports'

function ageFrom(birth?: string | null): number | null {
  if (!birth) return null
  const d = new Date(birth)
  if (isNaN(d.getTime())) return null
  const now = new Date()
  let a = now.getFullYear() - d.getFullYear()
  const m = now.getMonth() - d.getMonth()
  if (m < 0 || (m === 0 && now.getDate() < d.getDate())) a--
  return a >= 0 && a < 130 ? a : null
}

export default function ProfileOverview({
  user,
  avatar,
  boardTheme,
  ownedBoards,
  ownedFrames,
  ownedCheckers,
  onEdit,
  onLogout,
  onSelectBoard,
  onClose,
  onRenew,
  onToggleAutoRenew,
  emailUnverified,
  resendState,
  onResendVerification,
  onUserUpdate,
  onOpenMatchHistory,
  onOpenAchievements,
  onOpenOrders,
  allBoards,
  coins,
  onBuyItem,
  framesSlot,
  checkersSlot,
  tab: tabProp,
  onTabChange,
}: Props) {
  const { t, lang } = useT()
  // Oyun yönü + pul renkleri: kalıcı ayar (localStorage) profilden değişir, oyun senkron.
  const [boardDir, setBoardDir] = useBoardDir()
  const [swapStones, setSwapStones] = useSwapStones()
  // Profil açılışında İstatistikler sekmesi varsayılan seçili. Kontrollu (App'ten tab)
  // veya kontrolsuz (ic state) — her iki durumda setTab hem ici hem App'i gunceller.
  const [tabState, setTabState] = useState<ProfTab>('stats')
  const tab = tabProp ?? tabState
  const setTab = (v: ProfTab) => {
    setTabState(v)
    onTabChange?.(v)
  }
  useEscape(onClose)

  const fullName = `${user.first_name ?? ''} ${user.last_name ?? ''}`.trim() || user.nickname
  const premium = user.plan_active !== 'free' // süresi geçerli ücretli plan -> avatar üstünde taç
  const age = ageFrom(user.birth_date)
  const cc = (user.country || '').toLowerCase()
  const country = user.country ? countryName(user.country, lang) : ''

  const equipped = ownedBoards.find((b) => b.id === boardTheme) ?? ownedBoards[0]
  const equippedFrame = ownedFrames.find((f) => f.id === user.avatar_frame)

  const boardVars = (b: BoardOpt): CSSProperties =>
    ({
      ['--panel']: b.panel ?? b.b,
      ['--tri-a']: b.a,
      ['--tri-b']: b.b,
      ['--navy']: b.checker ?? b.b,
      ['--cream']: b.light ?? '#f4efe6',
    }) as CSSProperties

  return (
    <div className="register-overlay modal page" role="dialog" aria-modal="true">
      <div className="register-card prof-ov-card" onClick={(e) => e.stopPropagation()}>
        <Button variant="ghost" size="icon" className="modal-close" onClick={onClose} aria-label={t('common.close')}>
          <Icon name="x" size={16} />
        </Button>

        {/* --- Kimlik + kusanili tahta --- */}
        <div className="prof-ov-top">
          <div className="prof-ov-id">
            <AvatarFrame src={avatar} frame={user.avatar_frame} size={96} name={fullName} animated />
            <div className="prof-ov-id-text">
              <div className="prof-ov-name">
                <RoleBadge userId={user.id} size={20} style={{ marginRight: 5 }} />
                {fullName}
                {premium && <PremiumCrown style={{ marginLeft: 8, verticalAlign: 'middle' }} />}
              </div>
              {/* Adın hemen altında: Rating (yıldız) + rütbe rozeti (rank_key otoriter, yoksa rating'e düşer). */}
              <div className="prof-ov-rankline">
                <span className="prof-ov-rating">
                  <Icon name="star" size={15} />
                  {Math.round(user.rating ?? 1500).toLocaleString(lang === 'tr' ? 'tr-TR' : 'en-US')}
                </span>
                <DivisionChip rating={user.rating ?? 1500} rankKey={user.rank_key} size="sm" />
              </div>
              <div className="prof-ov-meta">
                {cc && <CountryFlag code={cc} size={26} />}
                {country && <span>{country}</span>}
                {age != null && (
                  <>
                    <span className="prof-ov-dot" />
                    <span>{t('prof.age', { n: age })}</span>
                  </>
                )}
              </div>
              <div className="prof-ov-actions">
                <Button variant="ghost" className="prof-ov-edit" onClick={onEdit}>
                  <Icon name="settings" size={16} /> {t('prof.editBtn')}
                </Button>
                {onOpenOrders && (
                  <Button variant="ghost" className="prof-ov-orders" onClick={onOpenOrders}>
                    <Icon name="package" size={16} /> {t('menu.myOrders')}
                  </Button>
                )}
                {/* Adreslerim: sekme yerine kimlik kartı aksiyon satırında (AddressBook'u açar) */}
                <Button
                  variant="ghost"
                  className={`prof-ov-addr ${tab === 'addresses' ? 'is-active' : ''}`}
                  onClick={() => setTab('addresses')}
                >
                  <Icon name="pin" size={16} /> {t('prof.addresses')}
                </Button>
                {onLogout && (
                  <Button variant="ghost" className="prof-ov-logout" onClick={onLogout}>
                    <Icon name="logout" size={16} /> {t('auth.logout')}
                  </Button>
                )}
              </div>
            </div>
          </div>
          {/* Premium karti: kimlik ile ayni ust satirda */}
          <MembershipCard
            user={user}
            onRenew={onRenew}
            onToggleAutoRenew={onToggleAutoRenew}
            emailUnverified={emailUnverified}
            resendState={resendState}
            onResendVerification={onResendVerification}
            onUserUpdate={onUserUpdate}
          />
        </div>

        {/* --- Alt satir: Tavla Tasarımları + Avatar Çerçevesi kutuları --- */}
        <div className="prof-ov-row2">
          {equipped && (
            <div className="prof-ov-board">
              {/* Sol: canlı önizleme + tema adı; tıklayınca Tavla Tasarımları sekmesine geçer. */}
              <button
                type="button"
                className="prof-ov-board-open"
                onClick={() => setTab('boards')}
                title={t('prof.changeBoard')}
              >
                {/* Önizleme oyun yönü (flip) + pul rengi (takas) ayarlarını CANLI ve
                    ANIMASYONLU yansıtır: yön -> yatay flip geçişi, renk -> pul/zar fill geçişi. */}
                <div
                  className={`prof-ov-board-prev${boardDir === 'left' ? ' flip' : ''}${swapStones ? ' swap' : ''}`}
                  style={boardVars(equipped)}
                >
                  <SetupBoard
                    panel={equipped.panel ?? equipped.b}
                    a={equipped.a}
                    b={equipped.b}
                    checker={swapStones ? (equipped.light ?? '#f4efe6') : (equipped.checker ?? equipped.b)}
                    cream={swapStones ? (equipped.checker ?? equipped.b) : equipped.light}
                    pointStyle={equipped.pointStyle}
                    surface={equipped.surface}
                    checkerStyle={equipped.checkerStyle}
                    pointImgA={equipped.pointImgA}
                    pointImgB={equipped.pointImgB}
                    pointFitA={equipped.pointFitA}
                    pointFitB={equipped.pointFitB}
                    pointImgs={equipped.pointImgs}
                    pointFits={equipped.pointFits}
                    surfaceImgLeft={equipped.surfaceImgLeft}
                    surfaceImgRight={equipped.surfaceImgRight}
                    surfaceOpacity={equipped.surfaceOpacity}
                    pointTexts={equipped.pointTexts}
                    themeId={equipped.id}
                  />
                </div>
                <div className="prof-ov-board-name">
                  <span className="prof-ov-board-lbl">{t('menu.board')}</span>
                  {equipped.name}
                  <span className="prof-ov-board-change">
                    <Icon name="settings" size={13} /> {t('prof.changeBoard')}
                  </span>
                </div>
              </button>

              {/* Sağ: oyunu etkileyen kalıcı ayarlar (eskiden oyun menüsündeydi). */}
              <div className="prof-ov-board-opts">
                <button
                  type="button"
                  className="prof-ov-opt"
                  onClick={() => setBoardDir(boardDir === 'left' ? 'right' : 'left')}
                >
                  <span className="prof-ov-opt-lbl">{t('gm.boardDir')}</span>
                  <span className="prof-ov-opt-ctl">
                    <span className="gm-hint">
                      {t(boardDir === 'right' ? 'dir.rightShort' : 'dir.leftShort')}
                    </span>
                    <span className={`gm-switch ${boardDir === 'right' ? 'on' : 'off'}`} aria-hidden="true">
                      <span className="gm-knob" />
                    </span>
                  </span>
                </button>
                <button
                  type="button"
                  className="prof-ov-opt"
                  onClick={() => setSwapStones(!swapStones)}
                >
                  <span className="prof-ov-opt-lbl">{t('gm.pieceColors')}</span>
                  <span className="prof-ov-opt-ctl">
                    <span className="gm-hint">{t(swapStones ? 'player.black' : 'player.white')}</span>
                    <span className={`gm-switch ${swapStones ? 'on' : 'off'}`} aria-hidden="true">
                      <span className="gm-knob" />
                    </span>
                  </span>
                </button>
              </div>
            </div>
          )}

          {/* Avatar Çerçevesi kutusu -> tıklayınca Avatarlar sekmesi */}
          <button
            type="button"
            className="prof-ov-frame"
            onClick={() => setTab('frames')}
            title={t('prof.changeFrame')}
          >
            <div className="prof-ov-frame-prev">
              <AvatarFrame src={avatar} frame={user.avatar_frame} size={84} name={fullName} animated />
            </div>
            <div className="prof-ov-board-name">
              <span className="prof-ov-board-lbl">{t('settings.tabFrame')}</span>
              {equippedFrame?.name ?? t('prof.frameDefault')}
              <span className="prof-ov-board-change">
                <Icon name="settings" size={13} /> {t('prof.changeFrame')}
              </span>
            </div>
          </button>
        </div>

        {/* --- Sekmeler: İstatistikler · Avatarlar · Tahta Tasarımı · Başarılar ---
           (Adreslerim aktifken şerit gizlenir, yerine alt başlık gösterilir) --- */}
        <div className="prof-ov-tabs" role="tablist" hidden={tab === 'addresses'}>
          <button
            type="button"
            role="tab"
            aria-selected={tab === 'stats'}
            className={tab === 'stats' ? 'active' : ''}
            onClick={() => setTab('stats')}
          >
            {t('stats.title')}
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={tab === 'boards'}
            className={tab === 'boards' ? 'active' : ''}
            onClick={() => setTab('boards')}
          >
            {t('menu.board')} <span className="prof-ov-count">{ownedBoards.length}</span>
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={tab === 'checkers'}
            className={tab === 'checkers' ? 'active' : ''}
            onClick={() => setTab('checkers')}
          >
            {t('menu.checkers')} <span className="prof-ov-count">{ownedCheckers}</span>
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={tab === 'frames'}
            className={tab === 'frames' ? 'active' : ''}
            onClick={() => setTab('frames')}
          >
            {t('prof.avatars')} <span className="prof-ov-count">{ownedFrames.length}</span>
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={tab === 'badges'}
            className={tab === 'badges' ? 'active' : ''}
            onClick={() => setTab('badges')}
          >
            {t('ach.title')}
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={tab === 'reports'}
            className={tab === 'reports' ? 'active' : ''}
            onClick={() => setTab('reports')}
          >
            {t('prof.reports')}
          </button>
          {/* Adreslerim sekmesi kaldırıldı -> kimlik kartı aksiyon satırına taşındı */}
          {/* Bakiye: kozmetik sekmelerde (Tahta / Pul / Avatar) sekme şeridinin SAĞ ÜST köşesinde,
              büyük ve net. Her üç ekranda tek yerden (içerikte tekrar gösterilmez). */}
          {(tab === 'boards' || tab === 'checkers' || tab === 'frames') && (
            <span className="prof-ov-balance" title="Bakiye">
              <span className="prof-ov-balance-lbl">Bakiye</span>
              <Coins amount={coins ?? 0} size={20} />
            </span>
          )}
        </div>

        {/* Adreslerim aktifken: sekme şeridi yerine geri dönüşlü başlık göster */}
        {tab === 'addresses' && (
          <div className="prof-ov-subhead">
            <button type="button" className="prof-ov-subback" onClick={() => setTab('stats')}>
              <Icon name="arrow-right" size={15} /> {t('prof.tabInfo')}
            </button>
            <span className="prof-ov-subtitle">
              <Icon name="pin" size={16} /> {t('prof.addresses')}
            </span>
          </div>
        )}

        {tab === 'frames' && (
          <section className="prof-ov-col">
            {/* TEK birleşik ekran: FrameShop (filtreler + durum rozetleri) hepsini gösterir.
                Ayrı "Koleksiyonum" grid'i kaldırıldı -> "Sahip Olduklarım" filtresi aynısını yapar. */}
            {framesSlot ?? <p className="prof-ov-empty">{t('prof.noAvatars')}</p>}
          </section>
        )}

        {tab === 'boards' && (
          <section className="prof-ov-col">
            {/* TEK birleşik ekran: filtreli (Tümü / Sahip Olduklarım / Alınabilir) tasarım listesi.
                Eski "Koleksiyonum" + "Tüm tasarımlar" ikiye bölünmesi (aynı tahtaları iki kez
                listeliyordu) kaldırıldı -> BoardPicker filtre + durum rozetleriyle hepsini gösterir. */}
            {allBoards && allBoards.length > 0 && onSelectBoard ? (
              <BoardPicker
                boardTheme={boardTheme}
                setBoardTheme={onSelectBoard}
                boardThemes={allBoards}
                coins={coins ?? 0}
                onBuy={onBuyItem}
              />
            ) : (
              <p className="prof-ov-empty">Tasarım bulunamadı.</p>
            )}
          </section>
        )}

        {tab === 'checkers' && (
          <section className="prof-ov-col">
            {checkersSlot}
          </section>
        )}

        {tab === 'badges' && (
          <section className="prof-ov-col">
            {/* "Rozetler" showcase artik Achievements icinde EN USTTE ve SADECE öne çıkarılan
                (featured) rozetleri gosterir (eski otomatik BadgeList kaldirildi). */}
            <Achievements embed loggedIn />
          </section>
        )}

        {tab === 'reports' && (
          <section className="prof-ov-col">
            <MyReports />
          </section>
        )}

        {tab === 'stats' && (
          <div className="prof-ov-stats-tab">
            <ProfileStats
              embed
              avatar={avatar ?? undefined}
              frame={user.avatar_frame}
              name={fullName}
              onClose={() => {}}
              onOpenMatchHistory={onOpenMatchHistory}
              onOpenAchievements={onOpenAchievements}
            />
          </div>
        )}

        {tab === 'addresses' && <AddressBook />}
      </div>
    </div>
  )
}

// "Şikayetlerim": oyuncunun gönderdiği küfür şikayetleri + yönetim sonucu (durum). Her kart: tarih,
// şikayet edilen oyuncu, durum rozeti ve şikayet anındaki son 10 sohbet satırı (şikayet edilen KIRMIZI).
const REPORT_STATUS: Record<MyChatReport['status'], { label: string }> = {
  new: { label: 'Alındı' },
  in_progress: { label: 'İnceleniyor' },
  resolved: { label: 'Sonuçlandı' },
}

function MyReports() {
  const [reports, setReports] = useState<MyChatReport[] | null>(null)
  const [err, setErr] = useState(false)
  useEffect(() => {
    let alive = true
    myChatReports()
      .then((r) => alive && setReports(r))
      .catch(() => alive && setErr(true))
    return () => {
      alive = false
    }
  }, [])

  if (err) return <p className="prof-ov-empty">Şikayetler yüklenemedi.</p>
  if (reports === null) return <p className="prof-ov-empty">Yükleniyor…</p>
  if (reports.length === 0)
    return <p className="prof-ov-empty">Henüz bir küfür şikayetinde bulunmadın.</p>

  return (
    <div className="prof-reports">
      {reports.map((r) => {
        const st = REPORT_STATUS[r.status] ?? REPORT_STATUS.new
        const when = r.created_at ? new Date(r.created_at).toLocaleString('tr-TR') : ''
        return (
          <div key={r.id} className="prof-report-card">
            <div className="prof-report-head">
              <div className="prof-report-who">
                <strong>{r.reported_name || 'Oyuncu'}</strong> hakkında şikayet
                <span className="prof-report-meta">
                  {when} · Maç {r.room_code}
                </span>
              </div>
              <span className={`prof-report-status st-${r.status}`}>{st.label}</span>
            </div>
            <div className="prof-report-log">
              {r.messages.length === 0 ? (
                <em className="prof-report-empty-line">Sohbet satırı yok.</em>
              ) : (
                r.messages.map((m, i) =>
                  m.slot === 'sys' ? (
                    <div key={i} className="prof-report-sys">
                      ⚠️ {m.text}
                    </div>
                  ) : (
                    <div key={i} className="prof-report-line">
                      <span
                        className={
                          r.reported_name && m.name === r.reported_name
                            ? 'prof-report-name reported'
                            : 'prof-report-name'
                        }
                      >
                        {m.name}
                        {r.reported_name && m.name === r.reported_name ? ' (şikayet edilen)' : ''}:
                      </span>{' '}
                      {m.text}
                    </div>
                  ),
                )
              )}
            </div>
          </div>
        )
      })}
    </div>
  )
}
