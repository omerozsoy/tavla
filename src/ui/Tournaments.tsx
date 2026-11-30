import { LoadError } from './LoadError'
import { useOnReconnect } from './useOnReconnect'
import { useEffect, useRef, useState } from 'react'
import { useT } from '../i18n'
import Breadcrumb, { homeCrumb } from './Breadcrumb'
import { Icon } from './Icon'
import { RawHtml } from './RawHtml'
import { Coins } from './Coins'
import { useEscape } from './useEscape'
import { Countdown } from './Countdown'
import Loading from './Loading'
import PlayerIdentity from './PlayerIdentity'
import PremiumCrown from './PremiumCrown'
import { TavlaTvLogo } from './TavlaTvLogo'
import {
  listTournaments,
  showTournament,
  pollTournament,
  tournamentViewers,
  joinTournament,
  payTournamentEntry,
  leaveTournament,
  disqualifyTournament,
  announceTournament,
  updateTournamentAnnounce,
  deleteTournamentAnnounce,
  tournamentRoundMinutes,
  tournamentRoundTarget,
  isSwissType,
  isOutdoorType,
  type Tournament,
  type TMatch,
  ApiError,
} from '../api'
import { Button } from '@/components/ui/button'
import ConfirmModal from './ConfirmModal'
import { Sound } from '../sound'
import { tournamentPlayerStatus } from '../tournamentStatus'

// SEO-dostu URL: /online-turnuvalar/{isim-slug}-{id}. Id sonda kalir -> derin link cozumu
// (applyFromPath son '-' parcasini id olarak alir). Eski /turnuvalar/... de calisir.
function slugify(s: string): string {
  return s
    .toLowerCase()
    .replace(/ı/g, 'i').replace(/ğ/g, 'g').replace(/ü/g, 'u')
    .replace(/ş/g, 's').replace(/ö/g, 'o').replace(/ç/g, 'c')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 80)
}
export function tournUrlSlug(t: { id: number; name: string }): string {
  const s = slugify(t.name || '')
  return s ? `${s}-${t.id}` : String(t.id)
}

// Lobi duyuru satiri. Standart metinler (bracket/swiss) 3000 karaktere dek uzun olabilir ->
// lobiyi sisirmesin: ~3 satira clamp'lenir, chevron ile ac/kapa (akordion). Kisa duyuru oldugu gibi.
function TournAnnounceItem({ a, flash, admin, busy, onSave, onDelete }: {
  a: { id: number; message: string; at: string | null }
  flash?: boolean
  admin?: boolean
  busy?: boolean
  onSave?: (id: number, msg: string) => void
  onDelete?: (id: number) => void
}) {
  const { t } = useT()
  const [open, setOpen] = useState(false)
  const [editing, setEditing] = useState(false)
  const [draft, setDraft] = useState(a.message)
  // TipTap/RTE ile yazılmış duyuru HTML içerir (kalın/italik/RENK) -> güvenli-render (RawHtml, admin-authored,
  // makale/haber ile aynı model). Düz metin eski duyurular olduğu gibi. Uzunluk/clamp etiketsiz metinden.
  const html = /<[a-z][\s\S]*>/i.test(a.message)
  const plain = html ? a.message.replace(/<[^>]*>/g, ' ') : a.message
  const long = plain.length > 200 || (plain.match(/\n/g)?.length ?? 0) >= 3
  if (editing) {
    return (
      <li className="tourn-announce-item is-editing">
        <Icon name="pencil" size={15} className="tourn-announce-ic" />
        <div className="tourn-announce-edit">
          <textarea className="tourn-announce-input" value={draft} rows={3} maxLength={3000}
            onChange={(e) => setDraft(e.target.value)} />
          <div className="tourn-announce-edit-btns">
            <Button variant="default" className="tourn-announce-savebtn" disabled={busy || !draft.trim()}
              onClick={() => { onSave?.(a.id, draft.trim()); setEditing(false) }}>
              <Icon name="check" size={14} /> {t('common.save')}
            </Button>
            <Button variant="ghost" className="tourn-announce-savebtn" disabled={busy}
              onClick={() => { setDraft(a.message); setEditing(false) }}>
              {t('common.cancel')}
            </Button>
          </div>
        </div>
      </li>
    )
  }
  return (
    <li className={`tourn-announce-item${flash ? ' is-flash' : ''}`}>
      <Icon name="bell" size={15} className="tourn-announce-ic" />
      <div
        className={`tourn-announce-body${long ? ' is-toggle' : ''}`}
        {...(long && {
          role: 'button',
          tabIndex: 0,
          'aria-expanded': open,
          'aria-label': 'Duyuru metnini aç/kapat',
          onClick: () => setOpen((v) => !v),
          onKeyDown: (e: React.KeyboardEvent) => {
            if (e.key === 'Enter' || e.key === ' ') {
              e.preventDefault()
              setOpen((v) => !v)
            }
          },
        })}
      >
        {html ? (
          <RawHtml
            as="div"
            className={`tourn-announce-msg rich${long && !open ? ' is-clamped' : ''}`}
            html={a.message}
          />
        ) : (
          <span className={`tourn-announce-msg${long && !open ? ' is-clamped' : ''}`}>{a.message}</span>
        )}
        {long && (
          <span className={`tourn-announce-toggle${open ? ' is-open' : ''}`} aria-hidden="true">
            <Icon name="chevron" size={16} />
          </span>
        )}
      </div>
      {a.at && (
        <time className="tourn-announce-at">
          {new Date(a.at).toLocaleString('tr-TR', {
            day: '2-digit',
            month: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
          })}
        </time>
      )}
      {admin && (
        <span className="tourn-announce-actions">
          <Button variant="ghost" size="icon" className="tourn-announce-act" title={t('common.edit')}
            disabled={busy} onClick={() => { setDraft(a.message); setEditing(true) }}>
            <Icon name="pencil" size={14} />
          </Button>
          <Button variant="ghost" size="icon" className="tourn-announce-act del" title={t('common.delete')}
            disabled={busy} onClick={() => { if (confirm(t('tourn.announceDeleteConfirm'))) onDelete?.(a.id) }}>
            <Icon name="trash" size={14} />
          </Button>
        </span>
      )}
    </li>
  )
}

// Bracket'ten nihai sıralama (oyuncu id'leri, 1.den sonuncuya) — backend standingsFromBracket ile
// AYNI mantık: 1.=final kazananı; sonra son turdan ilk tura her turun KAYBEDENLERI (rating azalan).
// Backend standingsFromBracket ile AYNI: 1=şampiyon, 2=final kaybedeni, 3/4=ÜÇÜNCÜLÜK MAÇI sonucu
// (varsa+bittiyse; yoksa yarı final kaybedenleri rating'e göre), 5+=alt turlar rating'e göre.
function tournStandings(bracket?: TMatch[][] | null): number[] {
  if (!bracket || bracket.length === 0) return []
  const lastRi = bracket.length - 1
  const final = bracket[lastRi]?.[0]
  const out: number[] = []
  if (final?.winner) out.push(final.winner) // 1.
  if (final?.winner && final.p1?.id && final.p2?.id) {
    const ru = final.p1.id === final.winner ? final.p2 : final.p1 // 2.
    if (ru?.id) out.push(ru.id)
  }
  const tp = bracket[lastRi]?.[1] // 3.'lük maçı (final round index 1)
  let startRi = lastRi - 1
  if (tp?.third_place && tp.winner && tp.p1?.id && tp.p2?.id) {
    out.push(tp.winner) // 3.
    out.push(tp.p1.id === tp.winner ? tp.p2.id : tp.p1.id) // 4.
    startRi = lastRi - 2
  }
  for (let ri = startRi; ri >= 0; ri--) {
    const losers: { id: number; rating: number }[] = []
    for (const m of bracket[ri]) {
      if (m.third_place || !m.winner || !m.p1?.id || !m.p2?.id) continue
      const loser = m.p1.id === m.winner ? m.p2 : m.p1
      if (loser?.id) losers.push({ id: loser.id, rating: loser.rating ?? 0 })
    }
    losers.sort((a, b) => b.rating - a.rating)
    for (const l of losers) out.push(l.id)
  }
  return Array.from(new Set(out))
}
// Ödül Dağıtımı: havuz modelini (sıra payları %) + toplanan + %10 komisyon + kişi başı tutarı
// modal tablo olarak gösterir. Satır-içi uzun yazı yerine "Ödül Dağıtımı" düğmesi (lobide solda).
// Eşit paylı ardışık sıralar gruplanır (ör. iki yarı finalist, Swiss 4.-5. / 6.-8.).
function groupPcts(pcts: number[]): { from: number; to: number; pct: number }[] {
  const out: { from: number; to: number; pct: number }[] = []
  pcts.forEach((raw, i) => {
    const pct = raw || 0
    const last = out[out.length - 1]
    if (last && last.pct === pct && last.to === i - 1) last.to = i
    else out.push({ from: i, to: i, pct })
  })
  return out
}

function prizeRankLabel(from: number, to: number): string {
  if (from === to) return `${from + 1}.`
  // Aralığı tek tek yaz, sonuncudan önce "ve": "4. ve 5." / "6., 7. ve 8."
  const nums: string[] = []
  for (let i = from; i <= to; i++) nums.push(`${i + 1}.`)
  const last = nums.pop()
  return `${nums.join(', ')} ve ${last}`
}


// Havuzlu turnuva ödül dağıtımı kartı — LOBİDE satır-içi (modal değil, kullanıcı isteği):
// hero (toplanan havuz) + derece/pay/kişi-başı tablosu + komisyon/toplam + sabit şampiyon bonusu.
// Yalnız pool_enabled turnuvada gösterilir.
function PrizeBreakdown({ tr }: { tr: Tournament }) {
  const pcts = (tr.pool_pcts && tr.pool_pcts.length ? tr.pool_pcts : []).map((p) => p || 0)
  const collected = tr.pool_collected ?? 0
  const commission = Math.floor((collected * 10) / 100)
  const net = collected - commission
  const totalPct = pcts.reduce((a, b) => a + b, 0) || 1
  // Kişi başı pay = net'in (pct/Σpct) oranı; yuvarlama artığı şampiyona (backend shares ile aynı).
  const shares = pcts.map((p) => Math.floor((net * p) / totalPct))
  if (shares.length) shares[0] += net - shares.reduce((a, b) => a + b, 0)
  const groups = groupPcts(pcts)
  const bonus = tr.prize_coins ?? 0
  const tl = (n: number) => n.toLocaleString('tr-TR')
  return (
    <div className="prize-card prize-card-inline">
      <div className="prize-hero">
        <span className="prize-hero-badge"><Icon name="medal" size={22} /></span>
        <div className="prize-hero-txt">
          <h3>Ödül Dağıtımı</h3>
          <span className="prize-hero-sub">Giriş ücretlerinden toplanan havuz</span>
        </div>
        <span className="prize-hero-amt"><Coins amount={collected} pill size={18} /></span>
      </div>
      <table className="prize-table">
        <thead>
          <tr>
            <th>Derece</th>
            <th className="pt-num">Pay</th>
            <th className="pt-num">Kişi başı</th>
          </tr>
        </thead>
        <tbody>
          {groups.map((g) => (
            <tr key={g.from} className={g.from < 3 ? 'pt-rank-' + (g.from + 1) : ''}>
              <td>
                <span className="pt-rank-cell">
                  <span className="pt-medal" aria-hidden="true" />
                  {prizeRankLabel(g.from, g.to)}
                </span>
              </td>
              <td className="pt-num pt-pct">%{g.pct}</td>
              <td className="pt-num">
                <Coins amount={shares[g.from] ?? 0} gain size={16} />
              </td>
            </tr>
          ))}
          <tr className="pt-fee">
            <td>TavlaTV komisyonu</td>
            <td className="pt-num pt-pct">%10</td>
            <td className="pt-num">−{tl(commission)}</td>
          </tr>
          <tr className="pt-total">
            <td>Toplam havuz</td>
            <td className="pt-num pt-pct">%100</td>
            <td className="pt-num">{tl(collected)}</td>
          </tr>
        </tbody>
      </table>
      {bonus > 0 && (
        <div className="prize-bonus">
          <Icon name="crown" size={16} />
          <span>Sabit şampiyon ödülü</span>
          <Coins amount={bonus} gain size={16} />
          <small>1.’liğe eklenir</small>
        </div>
      )}
      <div className="prize-note">
        Oyunculara toplam {tl(net)} coin dağıtılır{bonus > 0 ? ` (+ ${tl(bonus)} sabit ödül)` : ''}.
      </div>
    </div>
  )
}

// Bir sıranın (0-based) kazandığı coin — backend payPrizes ile AYNI: prizes[i].coins + (i===0 ? havuz : 0);
// prizes yoksa yalnız şampiyona havuz.
function rankPrizeCoins(t: Tournament, rank: number): number {
  const prizes = t.prizes ?? []
  if (prizes.length > 0) {
    return (prizes[rank]?.coins ?? 0) + (rank === 0 ? (t.prize_coins ?? 0) : 0)
  }
  return rank === 0 ? (t.prize_coins ?? 0) : 0
}

// Takvim (turnuva-takvimi) ile ayni tarih rozeti: bordo kare, GUN + altinda AY.
const monthUpper = (d: Date) =>
  d.toLocaleDateString('tr-TR', { month: 'long' }).toLocaleUpperCase('tr-TR')
// Kurum logosu ciplak yol olabilir -> /uploads/ oneki (mutlak/kok ise dokunma).
const orgLogoSrc = (logo?: string | null): string | null =>
  logo ? (/^(https?:|\/)/.test(logo) ? logo : '/uploads/' + logo) : null

interface Props {
  myId: number | null
  /** Yonetici mi? (oyuncu diskalifiye butonu yalniz yoneticide gorunur). */
  isAdmin?: boolean
  onPlayMatch: (tid: number, m: TMatch, oppId: number) => void
  onClose: () => void
  /** Acik turnuva detayi (URL: /online-turnuvalar/{id}). null -> liste. Ust bilesen (App) kontrol eder. */
  detailId?: number | null
  /** Detay ac/kapat -> App URL'i gunceller. slug verilirse SEO-dostu URL (/online-turnuvalar/isim-{id}). */
  onOpenDetail?: (id: number | null, slug?: string) => void
  /** Kullanici Premium mu? (premium_only turnuvaya katilim) */
  premium?: boolean
  /** Misafir "Katil"a basti -> giris/kayit ekrani. */
  onRequireLogin?: () => void
  /** Normal uye Premium'a ozel turnuvaya "Katil"a basti -> uyelik ekrani. */
  onRequirePremium?: () => void
  /** Suren bir turnuva macini izle (goz butonu) -> App'in izleme ekrani. */
  onSpectate?: (code: string, p1: string, p2: string) => void
  /** Bracket/Swiss'te oyuncu adina tiklayinca profilini ac (standart oyuncu bilgisi). */
  onProfile?: (userId: number) => void
  // admin "Sayfa Metni" baslik override'i (bos -> i18n varsayilani)
  titleOverride?: string
  /** TL'li turnuva katilim odemesi -> PayTR iframe sayfasina yonlendir (url). */
  onCardCheckout?: (d: { amount: number; paymentId: number }) => void
}


export default function Tournaments({ myId, isAdmin = false, onPlayMatch, onClose, detailId, onOpenDetail, premium = false, onRequireLogin, onRequirePremium, onSpectate, onProfile, titleOverride, onCardCheckout }: Props) {
  const { t, lang } = useT()
  useEscape(onClose)
  // Mac uzunlugu etiketi: 1 -> "Tek oyun", n -> "n puan"
  const lenLabel = (n: number) => (n <= 1 ? t('friend.single') : t('invite.points', { n }))
  const [list, setList] = useState<Tournament[]>([])
  const [active, setActive] = useState<Tournament | null>(null)
  const [loading, setLoading] = useState(true)
  // Ag hatasi BOS LISTEDEN AYRI: eskiden hata yutulup list=[] kaliyor ve "Su an aktif turnuva yok"
  // yaziyordu (cevrimdisiyken yanlis bilgi; baglanti donunce de duzelmiyordu).
  const [listError, setListError] = useState(false)
  const [detailError, setDetailError] = useState(false)
  const [detailReload, setDetailReload] = useState(0)
  const [busy, setBusy] = useState(false)
  const [confirm, setConfirm] = useState<null | 'join' | 'leave'>(null) // katıl/çık onay dialogu
  const [joinPw, setJoinPw] = useState('') // şifreli turnuvada katılım şifresi (dialog)
  const [pwError, setPwError] = useState(false) // son denemede şifre hatalıydı
  const [dqTarget, setDqTarget] = useState<null | { id: number; userId: number; name: string }>(null) // diskalifiye onayı
  const [annText, setAnnText] = useState('') // admin duyuru yazma kutusu
  const [flashAnnId, setFlashAnnId] = useState<number | null>(null) // yeni gelen duyuru -> yanıp söner
  // Canli yenileme kalkani: katil/cik/sonuc istegi surerken (busy) veya poll ucusta iken bir
  // mutasyon olduysa (mutSeq degisti) gelen poll yaniti ESKI olabilir -> uygulanmaz.
  const busyRef = useRef(false)
  busyRef.current = busy
  const revRef = useRef<string | undefined>(undefined) // acik detayin sunucu surumu (poll 204 anahtari)
  revRef.current = active?.rev
  const mutSeq = useRef(0)

  async function refreshList() {
    try {
      setList(await listTournaments())
      setListError(false)
    } catch {
      // Liste daha once yuklendiyse (arka plan poll'u) eski veriyi koru; ilk yuklemede hata goster.
      setListError(true)
    } finally {
      setLoading(false)
    }
  }
  useEffect(() => {
    refreshList()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  // Detay App/URL tarafindan KONTROL edilir: detailId degisince o turnuvayi getir
  // (null -> liste). Boylece /online-turnuvalar/{id} derin linki + geri/ileri tusu calisir.
  useEffect(() => {
    if (detailId == null) {
      setActive(null)
      return
    }
    let ok = true
    setDetailError(false)
    showTournament(detailId)
      .then((tt) => ok && setActive(tt))
      .catch(() => {
        if (ok) setDetailError(true)
      })
    return () => {
      ok = false
    }
  }, [detailId, detailReload])
  // Baglanti geri gelince hata durumundaki liste/detay kendiliginden yenilensin.
  useOnReconnect(() => {
    if (listError) refreshList()
    if (detailError) setDetailReload((k) => k + 1)
  })

  // CANLI GUNCELLEME: acik detay 8sn'de bir sunucuya elindeki rev'i sorar; yalniz degistiyse tam
  // veri gelir (aksi 204). rev kayit acikken katilimcilara, turnuva BASLADIKTAN SONRA yalniz mac
  // sonuclarina bagli -> baslamis turnuvada sayfa yalniz bir mac bitince guncellenir. Liste (kart
  // sayaclari, ~1KB) 15sn'de bir. Sekme gizliyken durur, one gelince hemen tazeler. Biten turnuva
  // artik degismez -> detay poll'u kapanir.
  useEffect(() => {
    if (detailId == null || active?.status === 'finished') return
    let alive = true
    const tick = () => {
      if (document.visibilityState !== 'visible' || busyRef.current) return
      const seq = mutSeq.current
      pollTournament(detailId, revRef.current)
        .then((tt) => {
          if (tt && alive && seq === mutSeq.current && !busyRef.current) setActive(tt)
        })
        .catch(() => {
          /* gecici ag hatasi: sonraki tick dener */
        })
    }
    const id = window.setInterval(tick, 8000)
    const onVis = () => {
      if (document.visibilityState === 'visible') tick()
    }
    document.addEventListener('visibilitychange', onVis)
    return () => {
      alive = false
      window.clearInterval(id)
      document.removeEventListener('visibilitychange', onVis)
    }
  }, [detailId, active?.status])
  useEffect(() => {
    if (detailId != null) return // detay acikken liste gorunmez
    const tick = () => {
      if (document.visibilityState === 'visible') refreshList()
    }
    const id = window.setInterval(tick, 15000)
    document.addEventListener('visibilitychange', tick)
    return () => {
      window.clearInterval(id)
      document.removeEventListener('visibilitychange', tick)
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [detailId])

  // IZLEYICI SAYILARI (goz ikonunun yaninda): suren turnuvada, izlenebilir oda varken 8sn'de bir
  // hafif uctan cekilir. Detay poll'u (rev) izleyici degisiminde tetiklenmez -> ayri dongu.
  const [viewerCounts, setViewerCounts] = useState<Record<string, number>>({})
  // CANLI SKOR (oda icine girmeden bracket'te): ODA_KODU -> { userId: kazanilan oyun }. Izleyici
  // poll'uyla AYNI uctan (tournamentViewers) gelir -> ekstra istek yok.
  const [liveScores, setLiveScores] = useState<Record<string, Record<string, number>>>({})
  // BRACKET yatay kaydirma: cok genis bracket'te ALTTA scrollbar var; AYNISINI USTE de koy (senkron)
  // -> kullanici yukaridan da kaydirabilir. Ust cubuk yalniz scrollWidth > clientWidth iken gorunur.
  const bracketRef = useRef<HTMLDivElement>(null)
  const topScrollRef = useRef<HTMLDivElement>(null)
  const [bracketW, setBracketW] = useState(0)
  const [bracketClientW, setBracketClientW] = useState(0)
  useEffect(() => {
    const measure = () => {
      const el = bracketRef.current
      if (el) {
        setBracketW(el.scrollWidth)
        setBracketClientW(el.clientWidth)
      }
    }
    measure()
    const el = bracketRef.current
    let ro: ResizeObserver | undefined
    if (el && 'ResizeObserver' in window) {
      ro = new ResizeObserver(measure)
      ro.observe(el)
      for (const c of Array.from(el.children)) ro.observe(c)
    }
    window.addEventListener('resize', measure)
    return () => {
      ro?.disconnect()
      window.removeEventListener('resize', measure)
    }
  }, [active])
  // Cift yonlu senkron (!== guard -> echo jitter yok).
  const syncTopToBracket = () => {
    const b = bracketRef.current
    const tsp = topScrollRef.current
    if (b && tsp && tsp.scrollLeft !== b.scrollLeft) tsp.scrollLeft = b.scrollLeft
  }
  const syncBracketToTop = () => {
    const b = bracketRef.current
    const tsp = topScrollRef.current
    if (b && tsp && b.scrollLeft !== tsp.scrollLeft) b.scrollLeft = tsp.scrollLeft
  }
  const hasRooms = !!active?.bracket?.some((r) => r.some((m) => m.room && !m.winner))
  // FINAL gate geri sayımı için saniyelik tik (3.'lük bitince final opens_at'e kadar sayar).
  const [nowTick, setNowTick] = useState(() => Date.now())
  // Swiss eşleşme görüntüleyici: seçili tur (null = en son tur). Kullanıcı seçimi poll'lerde korunur.
  const [swissRoundSel, setSwissRoundSel] = useState<number | null>(null)
  useEffect(() => {
    if (detailId == null || active?.status !== 'running') return
    const id = window.setInterval(() => setNowTick(Date.now()), 1000)
    return () => window.clearInterval(id)
  }, [detailId, active?.status])
  useEffect(() => {
    if (detailId == null || active?.status !== 'running' || !hasRooms) {
      setViewerCounts({})
      setLiveScores({})
      return
    }
    let alive = true
    const tick = () => {
      if (document.visibilityState !== 'visible') return
      tournamentViewers(detailId)
        .then((c) => {
          if (!alive) return
          setViewerCounts(c.counts)
          setLiveScores(c.scores)
        })
        .catch(() => {
          /* gecici hata: sonraki tick dener */
        })
    }
    tick()
    const id = window.setInterval(tick, 8000)
    document.addEventListener('visibilitychange', tick)
    return () => {
      alive = false
      window.clearInterval(id)
      document.removeEventListener('visibilitychange', tick)
    }
  }, [detailId, active?.status, hasRooms])

  // Detay yuklendiginde URL'i SEO-dostu slug'a yukselt (banner/eski-id ile acildiysa da).
  useEffect(() => {
    if (active) onOpenDetail?.(active.id, tournUrlSlug(active))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [active?.id])

  // Yeni turnuva duyurusu geldiginde ZIL cal. Ilk yuklemede (veya baska turnuvaya gecince)
  // yalniz taban cizgisini kaydeder, ses yok; sonraki poll'da daha yuksek id gorulurse calar.
  const annSeenRef = useRef<{ tid: number; maxId: number } | null>(null)
  useEffect(() => {
    if (!active) return
    const ids = active.announcements?.map((a) => a.id) ?? []
    const maxId = ids.length ? Math.max(...ids) : 0
    const seen = annSeenRef.current
    if (!seen || seen.tid !== active.id) {
      annSeenRef.current = { tid: active.id, maxId }
      return
    }
    if (maxId > seen.maxId) {
      annSeenRef.current = { tid: active.id, maxId }
      Sound.bell()
      setFlashAnnId(maxId) // en yeni duyuru ~6sn yanıp söner
    }
  }, [active])

  // Yanıp sönen duyuruyu 6sn sonra durdur.
  useEffect(() => {
    if (flashAnnId == null) return
    const h = setTimeout(() => setFlashAnnId(null), 6000)
    return () => clearTimeout(h)
  }, [flashAnnId])



  async function join(id: number, password?: string) {
    mutSeq.current++
    setBusy(true)
    try {
      setActive(await joinTournament(id, password))
      refreshList()
      setConfirm(null)
      setJoinPw('')
      setPwError(false)
    } catch (e) {
      // Yanlis/eksik turnuva sifresi: dialogda kal, hatayi goster (tekrar dene).
      if (e instanceof ApiError && e.status === 403 && (e.data as { code?: string } | undefined)?.code === 'password_required') {
        setPwError(true)
      } else if (e instanceof ApiError && e.status === 403) {
        // Sunucu kapisi (premium_only): plan bu arada dustuyse vb. -> uyelik ekrani.
        onRequirePremium?.()
        setConfirm(null)
      } else {
        if (e instanceof ApiError && e.status === 401) onRequireLogin?.()
        setConfirm(null)
      }
    } finally {
      setBusy(false)
    }
  }

  // TL'li turnuva: coinle/join ile KATILIM YOK -> kart ödemesi başlat. Başarılı ödeme callback'inde
  // sunucu oyuncuyu kaydeder. Şifreli turnuvada password önce doğrulanır (join ile aynı kapı).
  async function payTl(id: number, password?: string) {
    setBusy(true)
    try {
      const r = await payTournamentEntry(id, password)
      setConfirm(null)
      setJoinPw('')
      setPwError(false)
      onCardCheckout?.({ amount: r.amount, paymentId: r.payment_id })
    } catch (e) {
      if (e instanceof ApiError && e.status === 403 && (e.data as { code?: string } | undefined)?.code === 'password_required') {
        setPwError(true)
      } else if (e instanceof ApiError && e.status === 403) {
        onRequirePremium?.()
        setConfirm(null)
      } else {
        if (e instanceof ApiError && e.status === 401) onRequireLogin?.()
        setConfirm(null)
      }
    } finally {
      setBusy(false)
    }
  }

  async function leave(id: number) {
    mutSeq.current++
    setBusy(true)
    try {
      setActive(await leaveTournament(id))
      refreshList()
    } finally {
      setBusy(false)
      setConfirm(null)
    }
  }

  // Diskalifiye (yonetici): oyuncuyu turnuvadan cikar. Onay uygulama-ici modal (dqTarget).
  function disqualify(id: number, userId: number, name: string) {
    setDqTarget({ id, userId, name })
  }
  async function runDisqualify(id: number, userId: number) {
    mutSeq.current++
    setBusy(true)
    try {
      setActive(await disqualifyTournament(id, userId))
      refreshList()
    } finally {
      setBusy(false)
    }
  }

  // Yonetici lobi duyurusu ekler (turnuva detay sayfasindan). Basarida kutuyu temizler;
  // yeni duyuru en yuksek id olur -> annSeenRef efekti onu yakalayip yanip-sonmeyi tetikler.
  async function submitAnnounce(id: number) {
    const msg = annText.trim()
    if (!msg || busy) return
    mutSeq.current++
    setBusy(true)
    try {
      setActive(await announceTournament(id, msg))
      setAnnText('')
    } finally {
      setBusy(false)
    }
  }
  async function saveAnnounce(id: number, annId: number, msg: string) {
    if (!msg || busy) return
    mutSeq.current++
    setBusy(true)
    try {
      setActive(await updateTournamentAnnounce(id, annId, msg))
    } finally {
      setBusy(false)
    }
  }
  async function removeAnnounce(id: number, annId: number) {
    if (busy) return
    mutSeq.current++
    setBusy(true)
    try {
      setActive(await deleteTournamentAnnounce(id, annId))
    } finally {
      setBusy(false)
    }
  }

  // ---- Detay/bracket gorunumu ----
  if (active) {
    const champ = active.champion_id
      ? active.players?.find((p) => p.id === active.champion_id)
      : null
    const myPlayer = myId != null ? active.players?.find((p) => p.id === myId) ?? null : null
    const joined = !!myPlayer
    // "Katil" misafire ve Premium olmayan uyeye de GORUNUR; basinca giris/uyelik ekranina yonlenir.
    const canJoin = active.status === 'open' && !joined
    const premiumLocked = !!active.premium_only && !premium
    // TL'li turnuva: entry_fee_try (KURUS) > 0. Katilim kartla/3D (coin yok). fmtTL: kurus -> "250,00 ₺".
    const isTl = (active.entry_fee_try ?? 0) > 0
    const fmtTL = (kurus: number) => `${(kurus / 100).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ₺`
    const onJoinClick = () =>
      myId == null ? onRequireLogin?.() : premiumLocked ? onRequirePremium?.() : setConfirm('join')
    // Hero ozet: toplam odul havuzu + katilim doluluk yuzdesi
    const totalPrize = active.prizes && active.prizes.length
      ? active.prizes.reduce((s, pr) => s + (pr.coins || 0), 0) + (active.prize_coins || 0)
      : (active.prize_coins || 0)
    const fillPct = active.size ? Math.min(100, Math.round((active.count / active.size) * 100)) : 0
    // Online/offline (son 90sn last_seen) + onceki tur PR'lari (bitmis maclar). Backend: online_ids, match_prs.
    const onlineSet = new Set(active.online_ids ?? [])
    const prFor = (room: string | null | undefined, uid: number | null | undefined) =>
      room && uid != null ? active.match_prs?.[room.toUpperCase()]?.[String(uid)] : undefined
    // KATILIMCI DURUMU (elendi / su an oynuyor+canli skor) bracket'ten turetilir -> tournamentStatus.ts.
    const pStatus = tournamentPlayerStatus(active.bracket, active.players, liveScores)
    // 3 Haklı Swiss'te elenme bracket'ten DEĞİL otoriter swiss standing'den turetilir: tek maç kaybı
    // eleme değildir, oyuncu hakları (lives) bitene kadar elenmez. swiss_triple'da bracket "out"u YOK SAY.
    const swissOut = isSwissType(active.type) && active.swiss
      ? new Set(active.swiss.standings.filter((s) => s.status === 'eliminated' || s.lives <= 0).map((s) => s.id))
      : null
    const isOut = (id: number) =>
      isSwissType(active.type) ? !!swissOut?.has(id) : !!pStatus.get(id)?.out
    // Bracket oyuncu adi: online noktasi + ad + (varsa) onceki tur PR'i.
    // hidePr: hukmen (walkover) maclarda PR yazilmaz -> isim tam gorunsun (kullanici istegi).
    // PR'i tm-name DISINA ayri kardes olarak dondururuz (flex:none) -> uzun adda tm-name
    // ellipsize olur ama "· Pr: X.XX" HER ZAMAN gorunur (eskiden PR de ad ile birlikte kesiliyordu).
    const tmName = (
      p: { id?: number; name?: string } | null | undefined,
      room?: string | null,
      hidePr = false,
    ) => {
      const online = p?.id != null && onlineSet.has(p.id)
      const pr = hidePr ? null : prFor(room, p?.id)
      // Ad: oyuncunun id'si + onProfile varsa TIKLANABILIR (profilini/standart bilgisini acar).
      const clickable = p?.id != null && !!onProfile
      // KENDI ismim KIRMIZI + kalin (uzun bracket'te kendimi kolay bulayim - kullanici istegi).
      const isMe = p?.id != null && p.id === myId
      return (
        <>
          <span
            className={`tm-name${clickable ? ' tm-name-link' : ''}${isMe ? ' tm-name-mine' : ''}`}
            {...(clickable && {
              role: 'button',
              tabIndex: 0,
              title: p!.name,
              onClick: (e: React.MouseEvent) => { e.stopPropagation(); onProfile!(p!.id!) },
              onKeyDown: (e: React.KeyboardEvent) => {
                if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onProfile!(p!.id!) }
              },
            })}
          >
            <span className={`tm-dot ${online ? 'on' : 'off'}`} aria-hidden="true" />
            {p?.name ?? '—'}
          </span>
          {pr != null && <span className="tm-pr">· Pr: {pr.toFixed(2)}</span>}
        </>
      )
    }
    // Duyuru penceresi: liste (en yeni yanıp söner) + YALNIZ yönetici yazma kutusu. Swiss'te
    // "Tur Eşleşmeleri" varken onun üstünde, aksi halde lobi başında gösterilir (tek yerde).
    const swissPairingsShown = isSwissType(active.type) && !!active.swiss && (active.bracket?.length ?? 0) > 0
    const hasAnn = !!active.announcements && active.announcements.length > 0
    const announceBox = (hasAnn || isAdmin) && (
      <div className="tourn-announce">
        <h3>
          <Icon name="megaphone" size={16} /> {t('tourn.announcements')}
        </h3>
        {isAdmin && (
          <div className="tourn-announce-compose">
            <textarea
              className="tourn-announce-input"
              value={annText}
              onChange={(e) => setAnnText(e.target.value)}
              placeholder={t('tourn.announcePlaceholder')}
              rows={2}
              maxLength={3000}
            />
            <Button variant="default" className="tourn-announce-send" disabled={busy || !annText.trim()}
              onClick={() => submitAnnounce(active.id)}>
              <Icon name="paper-plane-right" size={16} /> {t('tourn.announceSend')}
            </Button>
          </div>
        )}
        {hasAnn && (
          <ul className="tourn-announce-list">
            {active.announcements!.map((a) => (
              <TournAnnounceItem key={a.id} a={a} flash={a.id === flashAnnId}
                admin={isAdmin} busy={busy}
                onSave={(annId, msg) => saveAnnounce(active.id, annId, msg)}
                onDelete={(annId) => removeAnnounce(active.id, annId)} />
            ))}
          </ul>
        )}
      </div>
    )
    return (
      <div className="register-overlay modal page" role="dialog" aria-modal="true">
        <div className="register-card tourn-card" onClick={(e) => e.stopPropagation()}>
          <Button variant="ghost" size="icon" className="modal-close" onClick={onClose} aria-label={t('common.close')}>
            <Icon name="x" size={16} />
          </Button>
          <Breadcrumb items={[homeCrumb(t), { name: t('menu.tournaments'), href: '/online-turnuvalar' }, { name: active.name }]} />
          <h2>
            {/* EN BAŞTA büyük logo: düzenleyenin yüklediği logo (varsa) yoksa gerçek TavlaTV site
                logosu (wordmark PNG, tema ile açık/koyu). */}
            {active.organizer?.logo ? (
              <img
                className="tourn-title-logo"
                src={orgLogoSrc(active.organizer.logo) ?? undefined}
                alt={active.organizer.name}
              />
            ) : (
              <TavlaTvLogo size={60} tone="auto" className="tourn-title-mark" />
            )}
            <Icon name="trophy" size={20} /> {active.name}
            {active.starts_at && (
              <span className="tourn-title-time">
                {' · '}
                {new Date(active.starts_at).toLocaleTimeString(lang, { hour: '2-digit', minute: '2-digit' })}
              </span>
            )}
          </h2>

          {/* Editoryal alt-satir: durum rozeti + duzenleyen/mekan (tek satirda toplandi) */}
          <div className="tourn-subline">
            <span className={`tr-status tr-status-${active.status}`}>
              {t(`tourn.status.${active.status}`)}
            </span>
            <AccessBadge premiumOnly={!!active.premium_only} />
            <span className="tourn-meta-inline">
              {t('tourn.organizer')}:
              {/* tone="auto" -> tema değişkenlerini izler (gündüz koyu / gece krem harfler) */}
              <TavlaTvLogo size={26} tone="auto" className="tourn-runby-logo" />
              {/* Organizator adi ayri "Organizasyon:" satirinda; burada tekrar etme. */}
              {active.venue && (
                <>
                  <span className="tourn-meta-sep">·</span>
                  <Icon name="pin" size={13} /> {active.venue}
                </>
              )}
            </span>
            {(active.organizer || active.logo) && (
              <span className="tourn-meta-inline tourn-org-name">
                {active.organizer && <>{t('tourn.organization')}: <b>{active.organizer.name}</b></>}
                {/* Turnuvaya özel logo (admin panel > turnuva düzenle > Turnuva logosu) — kurum adının yanında. */}
                {active.logo && (
                  <img
                    src={orgLogoSrc(active.logo) ?? undefined}
                    alt=""
                    style={{ height: 26, width: 'auto', verticalAlign: 'middle', marginInlineStart: active.organizer ? 8 : 0, borderRadius: 2 }}
                  />
                )}
              </span>
            )}
          </div>

          {/* Hero: turnuvanin ozeti — odul havuzu / baslangic / katilim / giris */}
          <div className="tourn-hero">
            <div className="th-stat th-prize">
              <span className="th-lbl">{t('tourn.prizePool')}</span>
              <span className="th-val">
                {totalPrize > 0 ? <Coins amount={totalPrize} gain suffix="coin" size={36} /> : '—'}
              </span>
            </div>
            <div className="th-stat">
              <span className="th-lbl">{t('tourn.startLabel')}</span>
              <span className="th-val">
                {active.status === 'open' && active.starts_at ? (
                  <Countdown
                    target={active.starts_at}
                    onExpire={() => showTournament(active.id).then(setActive).catch(() => {})}
                  />
                ) : active.status === 'running' ? (
                  t('tourn.status.running')
                ) : (
                  t('tourn.status.finished')
                )}
              </span>
              {active.status === 'open' && active.register_until && (
                <span className="th-sub">
                  {t('tourn.registerUntil')}:{' '}
                  {new Date(active.register_until).toLocaleString('tr-TR', {
                    day: '2-digit',
                    month: '2-digit',
                    hour: '2-digit',
                    minute: '2-digit',
                  })}
                </span>
              )}
            </div>
            <div className="th-stat">
              <span className="th-lbl">{t('tourn.participation')}</span>
              <span className="th-val tnum">{active.count}/{active.size > 0 ? active.size : '∞'}</span>
              <span className="th-fill"><i style={{ width: `${fillPct}%` }} /></span>
            </div>
            <div className="th-stat">
              <span className="th-lbl">{t('tourn.entry')}</span>
              <span className="th-val">
                {isTl ? (
                  <b className="tourn-tl-amt tnum">{fmtTL(active.entry_fee_try!)}</b>
                ) : active.entry_fee ? (
                  <Coins amount={active.entry_fee} size={32} />
                ) : (
                  t('tourn.free')
                )}
              </span>
            </div>
          </div>

          {/* Turnuva tipi: Swiss -> "{n} Haklı Swiss" (hak dahil) / Eleme Ağacı. Liste kartıyla aynı rozet. */}
          <div className="tourn-type-row">
            <span className={`tourn-type tourn-type-${active.type ?? 'bracket'}`}>
              <Icon name={isSwissType(active.type) ? 'heart' : 'swords'} size={14} />
              {isSwissType(active.type)
                ? t('swiss.title', { n: active.swiss?.max_lives ?? active.swiss_lives ?? 3 })
                : t('tourn.typeBracket')}
            </span>
            {/* Dışarda (salon) Swiss: online oynanmadığını belli eden ayrı rozet. */}
            {isOutdoorType(active.type) && (
              <span className="tourn-type tourn-type-outdoor">
                <Icon name="building-community" size={14} />
                {t('tourn.outdoorBadge')}
              </span>
            )}
          </div>

          {/* Mac uzunluklari: normal turlar + (farkliysa) yari final / final */}
          <div className="tourn-lengths">
            <Icon name="target" size={14} />
            <span>
              {t('tourn.lengthLabel')}: <b>{lenLabel(active.match_length || 1)}</b>
              {!!active.round_minutes && <b>{` · ${t('tourn.minutes', { n: active.round_minutes })}`}</b>}
            </span>
            {((!!active.semi_length && active.semi_length !== (active.match_length || 1)) ||
              (!!active.semi_minutes && active.semi_minutes !== active.round_minutes)) && (
              <span>
                · {t('tourn.semi')}: <b>{lenLabel(active.semi_length || active.match_length || 1)}</b>
                {!!(active.semi_minutes || active.round_minutes) && (
                  <b>{` · ${t('tourn.minutes', { n: (active.semi_minutes || active.round_minutes)! })}`}</b>
                )}
              </span>
            )}
            {((!!active.final_length && active.final_length !== (active.match_length || 1)) ||
              (!!active.final_minutes && active.final_minutes !== active.round_minutes)) && (
              <span>
                · {t('tourn.final')}: <b>{lenLabel(active.final_length || active.match_length || 1)}</b>
                {!!(active.final_minutes || active.round_minutes) && (
                  <b>{` · ${t('tourn.minutes', { n: (active.final_minutes || active.round_minutes)! })}`}</b>
                )}
              </span>
            )}
          </div>

          {/* Birincil aksiyon: Katil / Kaydi iptal (hero'nun hemen altinda, belirgin).
              Ödül dağıtımı artık satır-içi kart (aşağıda PrizeBreakdown), ayrı düğme YOK. */}
          {(canJoin || (joined && active.status === 'open')) && (
            <div className="tourn-actions tourn-actions-hero">
              {canJoin && (
                <Button variant="default" className="tourn-join-btn" disabled={busy} onClick={onJoinClick}>
                  {premiumLocked && <PremiumCrown size={16} />}
                  {t('tourn.join')}
                  {isTl ? (
                    <span className="tourn-join-fee tnum">{fmtTL(active.entry_fee_try!)}</span>
                  ) : !!active.entry_fee && (
                    <span className="tourn-join-fee">
                      <Coins amount={active.entry_fee} size={28} />
                    </span>
                  )}
                </Button>
              )}
              {joined && active.status === 'open' && (
                <Button variant="destructive" disabled={busy} onClick={() => setConfirm('leave')}>
                  <Icon name="x" size={16} /> {t('tourn.leave')}
                </Button>
              )}
            </div>
          )}

          {/* PODYUM: finalde ilk 3 — altın/gümüş/bronz taç + kazandıkları ödül (bracket + kazanan
              listesi tek blokta). Sıralama backend payPrizes ile birebir (kim ne kazandıysa o). */}
          {active.status === 'finished'
            ? (() => {
                // Podyumda gosterilecek sira sayisi = dagitilan odul sayisi (yoksa ilk 3)
                const podiumN = active.prizes?.length || 3
                // Siralama: swiss -> final/standings (rank sirasi); diger -> bracket
                const rankedIds = isSwissType(active.type)
                  ? (active.swiss?.final || active.swiss?.standings || []).map((r) => r.id)
                  : tournStandings(active.bracket)
                const top = rankedIds
                  .slice(0, podiumN)
                  .map((id) => active.players?.find((pl) => pl.id === id))
                  .filter((p): p is NonNullable<typeof p> => !!p)
                if (top.length === 0) {
                  return champ ? (
                    <div className="tourn-champ">
                      <Icon name="crown" size={16} /> {t('tourn.champion')}: {champ.name}
                    </div>
                  ) : null
                }
                const medal = ['podium-gold', 'podium-silver', 'podium-bronze']
                return (
                  <div className="tourn-podium">
                    <div className="tp-head">
                      <Icon name="trophy" size={16} /> {t('tourn.standings')}
                    </div>
                    <ol className="podium-list">
                      {top.map((p, i) => {
                        const coins = rankPrizeCoins(active, i)
                        return (
                          <li key={p.id} className={`podium-row ${medal[i] ?? ''}`}>
                            <span className="podium-crown" aria-hidden="true">
                              <Icon name="crown" size={18} />
                            </span>
                            <span className="podium-rank">{i + 1}.</span>
                            <PlayerIdentity userId={p.id} name={p.name} rating={p.rating} avatar={p.avatar} size={30} rankSize="md" premium={p.premium} />
                            {coins > 0 && (
                              <span className="podium-prize">
                                <Coins amount={coins} gain suffix="coin" size={28} />
                              </span>
                            )}
                          </li>
                        )
                      })}
                    </ol>
                  </div>
                )
              })()
            : null}

          {/* Ödül dağıtımı. Havuzlu (pool_enabled) turnuvada ŞIK satır-içi kart (hero + tablo).
              Havuzsuz sabit ödüllüde eski liste; hiçbiri yoksa prize_desc metni. */}
          {active.pool_enabled ? (
            <PrizeBreakdown tr={active} />
          ) : active.prizes && active.prizes.length > 0 ? (
            <div className="tourn-prizes">
              <div className="tp-head">
                <Icon name="medal" size={16} /> {t('tourn.breakdown')}
              </div>
              <ol className="tp-list">
                {active.prizes.map((pr, i) => (
                  <li key={i} className="tp-row">
                    <span className={`tp-rank${i < 3 ? ' tp-rank-' + (i + 1) : ''}`}>{i + 1}.</span>
                    <span className="tp-desc">{pr.desc || t('tourn.prizeCoinLbl')}</span>
                    <span className="tp-coins">
                      <Coins amount={rankPrizeCoins(active, i)} gain suffix="coin" size={28} />
                    </span>
                  </li>
                ))}
              </ol>
            </div>
          ) : (
            active.prize_desc && (
              <div className="tourn-prize">
                <Icon name="medal" size={16} /> {t('tourn.prizeLabel')}: <span>{active.prize_desc}</span>
              </div>
            )
          )}

          {/* Turnuva duyurulari: Swiss'te "Tur Eşleşmeleri" üstünde (aşağıda), diğerlerinde lobi başında.
              Yeni duyuru geldiginde zil calar + yanıp söner (annSeenRef/flashAnnId efekti). */}
          {!swissPairingsShown && announceBox}

          {/* Katilimci listesi HER durumda gorunur (acik/devam/bitti) */}
          <div className="tourn-players">
            <h3>
              <Icon name="users" size={16} /> {t('tourn.players')}{' '}
              <span className="tourn-players-count">{active.count}/{active.size > 0 ? active.size : '∞'}</span>
            </h3>
            {active.players && active.players.length > 0 ? (
              [...active.players]
                .sort((a, b) => (a.name || '').localeCompare(b.name || '', 'tr', { sensitivity: 'base' }))
                .map((p) => {
                const st = pStatus.get(p.id)
                const out = isOut(p.id)
                return (
                <div key={p.id} className={`tourn-prow${p.id === myId ? ' tourn-prow-mine' : ''}${out ? ' tourn-prow-out' : ''}`}>
                  <span className={`tm-dot ${onlineSet.has(p.id) ? 'on' : 'off'}`} title={onlineSet.has(p.id) ? 'online' : 'offline'} />
                  <PlayerIdentity userId={p.id} name={p.name} rating={p.rating} avatar={p.avatar} size={24} rankSize="sm" premium={p.premium} onClick={onProfile ? () => onProfile(p.id) : undefined} />
                  <b>{p.rating}</b>
                  {/* Durum: su an oynuyor -> canli skor (tiklayinca o masayi izle); elendi -> "Elendi". */}
                  {st?.play ? (
                    onSpectate ? (
                      <button type="button" className="tourn-prow-live" title={t('tourn.watch')}
                        onClick={() => onSpectate(st.play!.room, p.name, st.play!.oppName ?? '')}>
                        <Icon name="eye" size={13} /> {st.play.a}–{st.play.b}
                      </button>
                    ) : (
                      <span className="tourn-prow-live static">{st.play.a}–{st.play.b}</span>
                    )
                  ) : out ? (
                    <span className="tourn-prow-outlbl">{t('tourn.eliminated')}</span>
                  ) : null}
                  {isAdmin && active.status !== 'finished' && (
                    <Button variant="default" size="icon" className="tourn-dq-btn" disabled={busy}
                      title={t('tourn.disqualify')} onClick={() => disqualify(active.id, p.id, p.name)}>
                      <Icon name="x" size={13} />
                    </Button>
                  )}
                </div>
                )
              })
            ) : (
              <div className="tourn-wait">{t('tourn.noPlayers')}</div>
            )}
            {active.status === 'open' && <div className="tourn-wait">{t('tourn.waitFull')}</div>}
          </div>

          {/* 3 HAKLI SWISS: eleme ağacı yerine tur/hak/sıralama görünümü. Play/Watch aynı akışı
              (onPlayMatch/onSpectate) kullanır; maçlar bracket hücreleridir. */}
          {active.status !== 'open' && isSwissType(active.type) && (() => {
            const sw = active.swiss
            const bracket = active.bracket || []
            const curRound = bracket.length ? bracket[bracket.length - 1] : []
            const myRow = sw?.standings.find((s) => s.id === myId) || null
            const myMatch = curRound.find((m) => !m.winner && !m.double_loss && (m.p1?.id === myId || m.p2?.id === myId)) || null
            const myBye = curRound.find((m) => (m as { bye?: boolean }).bye && m.winner === myId) || null
            const opp = myMatch ? (myMatch.p1?.id === myId ? myMatch.p2 : myMatch.p1) : null
            const stLabel = (s: string) => t(`swiss.st${s.charAt(0).toUpperCase()}${s.slice(1)}`)
            const maxLives = sw?.max_lives ?? 3
            const sched = sw?.schedule || {}
            const fmtDt = (s?: string | null) => (s ? s.slice(0, 16).replace('T', ' ') : '')
            const rows: Array<Record<string, unknown>> =
              (active.status === 'finished' && sw?.final ? sw.final : sw?.standings) as Array<Record<string, unknown>> ?? []
            return (
              <div className="swiss-view">
                <div className="swiss-head">
                  <span className="swiss-badge">{t('swiss.title', { n: maxLives })}</span>
                  {sw && <span className="swiss-round">{t('swiss.round', { n: sw.round })}</span>}
                  {sw && active.status === 'running' && <span className="swiss-left">{t('swiss.activeCount', { n: sw.active })}</span>}
                </div>
                <div className="swiss-rules">{t('swiss.rulesShort', { n: maxLives })}</div>

                {sw && active.status === 'running' && sw.awaiting_draw && (
                  sw.next_draw_at ? (
                    <div className="swiss-draw-cd" role="timer" aria-label={t('swiss.drawCountdown')}>
                      <span className="swiss-draw-cd__glow" aria-hidden="true" />
                      <span className="swiss-draw-cd__eyebrow">{t('swiss.drawCountdown')}</span>
                      <Countdown target={sw.next_draw_at} onExpire={refreshList} className="swiss-draw-cd__time tnum" />
                      <span className="swiss-draw-cd__label">
                        <Icon name="calendar-dots" size={14} /> {t('swiss.awaitingDrawAuto', { n: sw.next_round ?? (sw.round + 1) })}
                      </span>
                    </div>
                  ) : (
                    <div className="swiss-awaiting">
                      <Icon name="calendar-dots" size={14} /> {t('swiss.awaitingDraw', { n: sw.next_round ?? (sw.round + 1) })}
                      {sw.next_at ? ' · ' + t('swiss.roundScheduled', { at: fmtDt(sw.next_at) }) : ' · ' + t('swiss.roundNoDate')}
                    </div>
                  )
                )}

                {myRow && active.status === 'running' && (
                  <div className={`swiss-me swiss-me-${myRow.status}`}>
                    <div className="swiss-lives" aria-label={t('swiss.lives')}>
                      {Array.from({ length: maxLives }).map((_, i) => (
                        <span key={i} className={`swiss-life ${i < myRow.lives ? 'on' : 'off'}`} aria-hidden="true" />
                      ))}
                      <b className="swiss-lives-n">{myRow.lives}/{maxLives}</b>
                    </div>
                    <div className="swiss-me-txt">
                      {myRow.status === 'eliminated'
                        ? t('swiss.eliminatedYou')
                        : myRow.status === 'withdrawn'
                          ? t('swiss.withdrawnYou')
                          : myRow.lives === 1
                            ? t('swiss.lastLife')
                            : t('swiss.livesText', { n: myRow.lives })}
                    </div>
                    <div className="swiss-me-stats">
                      <span>{t('swiss.wins')}: <b>{myRow.wins}</b></span>
                      <span>{t('swiss.losses')}: <b>{myRow.losses}</b></span>
                    </div>
                  </div>
                )}

                {active.status === 'running' && myRow?.status === 'active' && (
                  myMatch && opp ? (
                    <div className="swiss-mymatch">
                      <div className="swiss-mm-head">{t('swiss.myMatch')}</div>
                      <div className="swiss-mm-opp">
                        <PlayerIdentity userId={opp.id} name={opp.name} rating={opp.rating} avatar={opp.avatar} size={28} premium={opp.premium} />
                      </div>
                      {/* Dışarda (salon) Swiss: online oynanmaz -> "Oyna" yerine bilgilendirme. */}
                      {isOutdoorType(active.type) ? (
                        <div className="swiss-mm-note">{t('swiss.outdoorPlay')}</div>
                      ) : (
                        <Button variant="default" className="tm-play" onClick={() => onPlayMatch(active.id, myMatch, opp.id)}>
                          <Icon name="play" size={16} /> {t('swiss.play')}
                        </Button>
                      )}
                    </div>
                  ) : myBye ? (
                    <div className="swiss-mymatch swiss-bye"><Icon name="check" size={16} /> {t('swiss.bye')}</div>
                  ) : (
                    <div className="swiss-mymatch swiss-wait">
                      <div>{t('swiss.waiting')}</div>
                      <div className="tourn-wait-next">{t('tourn.waitNext')}</div>
                    </div>
                  )
                )}

                {active.status === 'running' && (
                <div className="swiss-round-box">
                  <div className="swiss-rb-head">{t('swiss.currentRound')}</div>
                  <div className="swiss-matches">
                    {curRound.map((m, mi) => {
                      const isBye = !!(m as { bye?: boolean }).bye
                      const isDoubleLoss = !!m.double_loss
                      const mine = m.p1?.id === myId || m.p2?.id === myId
                      const watchable = !mine && !!onSpectate && !!m.room && !!m.p1 && !!m.p2 && !m.winner && !isDoubleLoss
                      const viewers = watchable ? (viewerCounts[(m.room || '').toUpperCase()] ?? 0) : 0
                      const sc = m.winner && m.p1 && m.p2 ? m.score : null
                      const liveSc = !m.winner && m.room ? liveScores[(m.room || '').toUpperCase()] : undefined
                      const scoreOf = (side: 'p1' | 'p2') => {
                        // Cift maglubiyet: iki tarafta da "çift mağlubiyet" rozeti (galip yok).
                        if (isDoubleLoss) return <span className="tm-score wo dloss">{t('swiss.doubleLossBadge')}</span>
                        if (sc) {
                          if (sc.walkover) return m.winner === m[side]?.id ? <span className="tm-score wo">{t('tourn.wo')}</span> : null
                          // Gösterimde KAZANAN skoru EN FAZLA 3 (kullanıcı: "kazanan maximum 3, fazlası yazılmaz" — 7-2 -> 3-2).
                          const raw = sc[side] ?? 0
                          const shown = m.winner === m[side]?.id ? Math.min(raw, 3) : raw
                          return <span className="tm-score tnum">{shown}</span>
                        }
                        const uid = m[side]?.id
                        if (liveSc && uid != null && liveSc[String(uid)] != null) {
                          return <span className="tm-score tnum live">{liveSc[String(uid)]}</span>
                        }
                        return null
                      }
                      return (
                        <div key={m.key} className={`swiss-match${mine ? ' mine' : ''}${isBye ? ' isbye' : ''}${isDoubleLoss ? ' dloss' : ''}${watchable ? ' watchable' : ''}`}>
                          <span className="swiss-match-no" aria-hidden="true">{mi + 1}</span>
                          {isBye ? (
                            <div className="tm-p win">{tmName(m.p1, m.room)}<span className="tm-score wo">{t('swiss.byeBadge')}</span></div>
                          ) : (
                            <>
                              <div className={`tm-p ${m.winner === m.p1?.id ? 'win' : ''} ${(m.winner && m.winner !== m.p1?.id) || isDoubleLoss ? 'lose' : ''}`}>{tmName(m.p1, m.room, !!sc?.walkover || isDoubleLoss)}{scoreOf('p1')}</div>
                              <div className={`tm-p ${m.winner === m.p2?.id ? 'win' : ''} ${(m.winner && m.winner !== m.p2?.id) || isDoubleLoss ? 'lose' : ''}`}>{tmName(m.p2, m.room, !!sc?.walkover || isDoubleLoss)}{scoreOf('p2')}</div>
                              {watchable && (
                                <button type="button" className="tm-watch" onClick={() => onSpectate!(m.room!, m.p1!.name, m.p2!.name)} aria-label={t('tourn.watch')}>
                                  <Icon name="eye" size={18} />{viewers > 0 && <span className="tm-watch-n">{viewers}</span>}
                                </button>
                              )}
                            </>
                          )}
                        </div>
                      )
                    })}
                  </div>
                </div>
                )}

                {/* Duyuru penceresi: Tur Eşleşmeleri'nin hemen üstünde (yönetici yazar, yeni duyuru yanıp söner). */}
                {swissPairingsShown && announceBox}

                {sw && bracket.length > 0 && (() => {
                  const rounds = bracket.length
                  const shown = Math.min(Math.max(swissRoundSel ?? rounds, 1), rounds)
                  const cells = bracket[shown - 1] || []
                  return (
                    <div className="swiss-pairings">
                      <div className="swiss-st-head">
                        <Icon name="users" size={16} /> {t('swiss.pairingsTitle')}
                        <select
                          className="swiss-round-sel"
                          value={shown}
                          onChange={(e) => setSwissRoundSel(Number(e.target.value))}
                          aria-label={t('swiss.pairingsTitle')}
                        >
                          {bracket.map((_, ri) => (
                            <option key={ri} value={ri + 1}>{t('swiss.round', { n: ri + 1 })}</option>
                          ))}
                        </select>
                        {sched[String(shown)] && <span className="swiss-round-date">{fmtDt(sched[String(shown)])}</span>}
                      </div>
                      <div className="swiss-pair-list"><div className="swiss-pair-hrow"><span className="swiss-pair-no">Masa No</span></div>
                        {cells.map((m, pi) => {
                          const isBye = !m.p2 && !!m.winner
                          const sc = m.score || null
                          let result
                          if (isBye) result = <span className="swiss-pair-bye">{t('swiss.byeBadge')}</span>
                          else if (m.double_loss || sc?.double_loss) result = <span className="swiss-pair-dl">{t('swiss.doubleLossBadge')}</span>
                          else if (sc?.walkover) result = <span className="swiss-pair-wo">{t('swiss.walkover')}</span>
                          else if (sc && sc.p1 != null && sc.p2 != null) {
                            // KAZANAN skoru gösterimde EN FAZLA 3 (kullanıcı: 7-2 -> 3-2, 13-0 -> 3-0).
                            const s1 = m.winner === m.p1?.id ? Math.min(sc.p1, 3) : sc.p1
                            const s2 = m.winner === m.p2?.id ? Math.min(sc.p2, 3) : sc.p2
                            result = <span className="swiss-pair-score">{s1} - {s2}</span>
                          }
                          else if (m.room && m.p1 && m.p2)
                            // Maç OYNANIYOR (oda var, sonuç yok) -> "Bekliyor" değil "Oynanıyor" + maça (izle) link.
                            result = (
                              <button
                                type="button"
                                className="swiss-pair-live"
                                onClick={() => onSpectate?.(m.room!, m.p1!.name, m.p2!.name)}
                                aria-label={t('tourn.watch')}
                              >
                                {t('swiss.pairLive')}{(viewerCounts[(m.room || '').toUpperCase()] ?? 0) > 0 && <span className="swiss-pair-vn"> · <Icon name="eye" size={12} /> {viewerCounts[(m.room || '').toUpperCase()]}</span>}
                              </button>
                            )
                          else result = <span className="swiss-pair-pending">{t('swiss.pairPending')}</span>
                          const p1win = !!m.winner && !!m.p1 && m.winner === m.p1.id
                          const p2win = !!m.winner && !!m.p2 && m.winner === m.p2.id
                          return (
                            <div key={m.key} className="swiss-pair-row"><span className="swiss-pair-no">{pi + 1}</span>
                              <span className={`swiss-pair-p${p1win ? ' win' : ''}${m.p1?.id === myId ? ' mine' : ''}`}>{m.p1?.name ?? '—'}</span>
                              <span className="swiss-pair-mid">{result}</span>
                              <span className={`swiss-pair-p${p2win ? ' win' : ''}${m.p2?.id === myId ? ' mine' : ''}`}>{isBye ? '—' : (m.p2?.name ?? '—')}</span>
                            </div>
                          )
                        })}
                      </div>
                    </div>
                  )
                })()}

                {sw && (
                  <div className="swiss-standings">
                    <div className="swiss-st-head">
                      <Icon name="trophy" size={16} /> {active.status === 'finished' ? t('swiss.finalStandings') : t('swiss.standings')}
                    </div>
                    {active.status === 'finished' && sw.note === 'no_champion' && <div className="swiss-nochamp">{t('swiss.noChampion')}</div>}
                    <table className="swiss-table">
                      <thead>
                        <tr><th /><th>{t('swiss.colPlayer')}</th><th>{t('swiss.colLives')}</th><th title={t('swiss.colPlayedFull')}>{t('swiss.colPlayed')}</th><th title={t('swiss.colWinsFull')}>{t('swiss.colWins')}</th><th title={t('swiss.colLossesFull')}>{t('swiss.colLosses')}</th><th title={t('swiss.colByesFull')}>{t('swiss.colByes')}</th><th title={t('swiss.colWalkoverFull')}>{t('swiss.colWalkover')}</th><th title={t('swiss.colAverajFull')}>{t('swiss.colAveraj')}</th><th title="Turnuvadaki karar-havuzlu PR (Σequity/Σkarar×500)">PR</th></tr>
                      </thead>
                      <tbody>
                        {rows.map((row, i) => {
                          const status = String(row.status ?? 'active')
                          const rank = row.rank != null ? Number(row.rank) : null
                          const losses = Number(row.losses ?? 0)
                          const lives = row.lives != null ? Number(row.lives) : Math.max(0, maxLives - losses)
                          const averaj = Number(row.averaj ?? 0)
                          // Zemin rengi: 0 yenilgi yeşil, yenilgi arttıkça koyulaşan kırmızı (en koyu = hak bitti),
                          // şampiyon altın. maxLives'a göre ölçeklenir (lmax = losses >= maxLives).
                          const isChamp = active.champion_id != null && Number(row.id) === active.champion_id
                          const bgClass = isChamp ? 'swiss-bg-champ'
                            : losses <= 0 ? 'swiss-bg-l0'
                            : losses >= maxLives ? 'swiss-bg-lmax'
                            : losses === 1 ? 'swiss-bg-l1'
                            : 'swiss-bg-l2'
                          return (
                            <tr key={String(row.id)} className={`swiss-tr swiss-tr-${status} ${bgClass}`}>
                              <td className="swiss-td-rank">{rank ? `${rank}.` : active.status === 'finished' ? '—' : i + 1}</td>
                              <td className="swiss-td-name">
                                {onProfile && row.id != null ? (
                                  <span
                                    className="tm-name-link"
                                    role="button"
                                    tabIndex={0}
                                    title={String(row.name ?? '')}
                                    onClick={() => onProfile(Number(row.id))}
                                    onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onProfile(Number(row.id)) } }}
                                  >{String(row.name ?? '')}</span>
                                ) : String(row.name ?? '')}
                                {isChamp ? <span className="swiss-champ-badge" title="Turnuva şampiyonu">Şampiyon</span> : null}{(row.pr_champion as boolean) ? <span className="swiss-pr-champ" title="En az 3 maç oynayanlar arasında en düşük karar-havuzlu PR">PR Şampiyonu</span> : null}{status !== 'active' && <span className={`swiss-tag swiss-tag-${status}`}>{stLabel(status)}</span>}
                              </td>
                              <td className="swiss-td-lives">{lives}</td>
                              <td>{Number(row.played ?? 0)}</td>
                              <td>{Number(row.realWins ?? 0)}</td>
                              <td>{losses}</td>
                              <td>{Number(row.byes ?? 0)}</td>
                              <td>{Math.max(0, Number(row.wins ?? 0) - Number(row.realWins ?? 0) - Number(row.byes ?? 0))}</td>
                              <td className="swiss-td-averaj">{averaj > 0 ? `+${averaj}` : averaj}</td><td className="swiss-td-pr" title={row.pr != null ? `${row.pr_matches} maç · ${row.pr_decisions} karar (karar-havuzlu PR)` : undefined}>{row.pr != null ? Number(row.pr).toFixed(2) : '—'}</td>
                            </tr>
                          )
                        })}
                      </tbody>
                    </table>
                  </div>
                )}
              </div>
            )
          })()}

          {active.status !== 'open' && !isSwissType(active.type) && (
            <h3 className="tourn-bracket-title">
              {t('tourn.lobby')}
              <span className="tourn-bracket-hint">{t('tourn.scrollHint')}</span>
            </h3>
          )}
          {/* ELEME AĞACI: aktif oyuncu bu turda ilerledi ama bir sonraki rakibi henüz belli değil
              (rakip slotu boş, kazanan yok) ve oynanabilir maçı yoksa → "sıranı bekle" bilgi notu.
              Rakip belli olunca oyun odası TournMatchReady ile otomatik açılır. */}
          {active.status === 'running' && !isSwissType(active.type) && (() => {
            let myPlayable = false, myPending = false
            active.bracket?.forEach((round, ri) => round.forEach((m) => {
              const meIs = m.p1?.id === myId || m.p2?.id === myId
              if (meIs && m.p1 && m.p2 && !m.winner) myPlayable = true
              if (ri > 0 && !m.winner && ((m.p1?.id === myId && !m.p2) || (m.p2?.id === myId && !m.p1))) myPending = true
            }))
            return !myPlayable && myPending
              ? <div className="tourn-wait-banner">{t('tourn.waitNext')}</div>
              : null
          })()}
          {active.status !== 'open' && !isSwissType(active.type) && (
            <>
            {/* Ust senkron kaydirma cubugu: bracket tasiyorsa (scrollWidth > clientWidth) gorunur. */}
            {bracketW > bracketClientW + 1 && (
              <div className="tourn-bracket-topscroll" ref={topScrollRef} onScroll={syncBracketToTop} aria-hidden="true">
                <div style={{ width: bracketW, height: 1 }} />
              </div>
            )}
            <div className="tourn-bracket" ref={bracketRef} onScroll={syncTopToBracket}>
              {active.bracket?.map((round, ri) => {
                const rounds = active.bracket!.length
                const isFinal = ri === rounds - 1
                return (
                  <div
                    key={ri}
                    className={`tourn-round${isFinal ? ' tourn-round-final' : ''}`}
                    style={{ background: `color-mix(in srgb, var(--tourn-round-tint), var(--tourn-round-shade) ${ri * 5}%)` }}
                  >
                    <div className="tourn-round-title">
                      {isFinal ? t('tourn.final') : ri === rounds - 2 ? t('tourn.semi') : t('tourn.round', { n: ri + 1 })}
                      <span className="tourn-round-len">
                        {' · '}
                        {lenLabel(tournamentRoundTarget(active, ri, rounds))}
                        {tournamentRoundMinutes(active, ri, rounds) != null &&
                          ` · ${t('tourn.minutes', { n: tournamentRoundMinutes(active, ri, rounds)! })}`}
                      </span>
                    </div>
                    <div className="tourn-round-body">
                      {round.map((m, mi) => {
                        const mine = m.p1?.id === myId || m.p2?.id === myId
                        // FINAL GATE: önce 3.'lük oynanır; final ancak 3.'lük bitip 1 dk geçince açılır.
                        // Bu maç FINAL ise ve aynı turda bir 3.'lük maçı varsa: 3.'lük bitmediyse KİLİTLİ;
                        // bittiyse opens_at'e kadar (geri sayım) KİLİTLİ. Kilitliyken Oyna gizli + uyarı.
                        const isFinalMatch = isFinal && !m.third_place
                        const tp3 = isFinalMatch ? round.find((x) => x.third_place) : undefined
                        const gateSecs = m.opens_at
                          ? Math.max(0, Math.ceil((new Date(m.opens_at).getTime() - nowTick) / 1000))
                          : 0
                        const finalGated = isFinalMatch && !!tp3 && (!tp3.winner || gateSecs > 0)
                        // Dışarda (salon) Swiss online oynanmaz (backend 422) -> "Oyna" butonu hiç gösterilmez.
                        const playable = mine && !!m.p1 && !!m.p2 && !m.winner && !finalGated && !isOutdoorType(active.type)
                        // Izlenebilir: oda acilmis (biri "Oyna"ya basmis) ve mac bitmemis. Kendi macimda
                        // "Oyna" var; goz yalniz baskalarinin maclarinda.
                        const watchable = !mine && !!onSpectate && !!m.room && !!m.p1 && !!m.p2 && !m.winner
                        const viewers = watchable ? viewerCounts[m.room!.toUpperCase()] ?? 0 : 0
                        // OYNANIYOR: iki oyuncu belli + bitmemiş + (oda açık=canlı ya da benim oynayacağım
                        // maç), gate'liyken DEĞİL. Çerçeve parlar -> aktif maç (3.'lük/final) dikkat çeker.
                        const playing = !!m.p1 && !!m.p2 && !m.winner && !finalGated && (!!m.room || mine)
                        // Skor / hukmen: biten macta nihai skor; SUREN macta (oda acik, kazanan yok)
                        // CANLI skor (oda icine girmeden). liveScores userId ile anahtarli.
                        const sc = m.winner && m.p1 && m.p2 ? m.score : null
                        const isWalkover = !!sc?.walkover // hukmen: PR yazma, isim tam gorunsun
                        const liveSc = !m.winner && m.room ? liveScores[m.room.toUpperCase()] : undefined
                        const scoreOf = (side: 'p1' | 'p2') => {
                          if (sc) {
                            if (sc.walkover) {
                              return m.winner === m[side]?.id ? <span className="tm-score wo">{t('tourn.wo')}</span> : null
                            }
                            return <span className="tm-score tnum">{sc[side] ?? 0}</span>
                          }
                          const uid = m[side]?.id
                          if (liveSc && uid != null && liveSc[String(uid)] != null) {
                            return <span className="tm-score tnum live">{liveSc[String(uid)]}</span>
                          }
                          return null
                        }
                        return (
                          <div key={m.key} className={`tb-slot${m.third_place ? ' tb-slot-3rd' : ''}`}>
                            {/* ÜÇÜNCÜLÜK MAÇI: finalin altında ayrı etiketli kutu (çeyrek/yarı/final gibi).
                                Bağlantı çizgisi YOK (şampiyona gitmez); iki yarı final kaybedeni burada oynar. */}
                            {m.third_place && <div className="tourn-3rd-title">{t('tourn.thirdPlace')}</div>}
                            {/* Onceki turdan gelen ok (kazanan yol yesil) */}
                            {ri > 0 && !m.third_place && <span className={`tb-in${m.p1 || m.p2 ? ' on' : ''}`} aria-hidden="true" />}
                            {/* Sonraki tura giden cizgi: cift eslesme ortasinda birlesir; final -> sampiyon */}
                            {!m.third_place && (
                              <span
                                className={`tb-out ${isFinal ? 'straight' : mi % 2 === 0 ? 'down' : 'up'}${m.winner ? ' on' : ''}`}
                                aria-hidden="true"
                              />
                            )}
                            <div className={`tourn-match ${mine ? 'mine' : ''} ${watchable ? 'watchable' : ''} ${playing ? 'playing' : ''}`}>
                              {watchable && (
                                <button
                                  type="button"
                                  className="tm-watch"
                                  title={viewers > 0 ? `${t('tourn.watch')} · ${t('live.watchCount', { n: viewers })}` : t('tourn.watch')}
                                  aria-label={viewers > 0 ? `${t('tourn.watch')} · ${t('live.watchCount', { n: viewers })}` : t('tourn.watch')}
                                  onClick={() => onSpectate!(m.room!, m.p1!.name, m.p2!.name)}
                                >
                                  <Icon name="eye" size={20} />
                                  {viewers > 0 && <span className="tm-watch-n">{viewers}</span>}
                                </button>
                              )}
                              <div className={`tm-p ${m.winner === m.p1?.id ? 'win' : ''} ${m.winner && m.winner !== m.p1?.id ? 'lose' : ''}`}>
                                {m.p2 && !m.p1 && (ri === 0 || !!m.winner) ? (
                                  <span className="tm-name tm-bye">{t('tourn.bye')}</span>
                                ) : (
                                  tmName(m.p1, m.room, isWalkover)
                                )}
                                {scoreOf('p1')}
                              </div>
                              <div className={`tm-p ${m.winner === m.p2?.id ? 'win' : ''} ${m.winner && m.winner !== m.p2?.id ? 'lose' : ''}`}>
                                {/* Rakipsiz gecis (ilk tur bye / olu daldan otomatik ilerleme): cizgi yerine yesil "Bye" */}
                                {m.p1 && !m.p2 && (ri === 0 || !!m.winner) ? (
                                  <span className="tm-name tm-bye">{t('tourn.bye')}</span>
                                ) : (
                                  tmName(m.p2, m.room, isWalkover)
                                )}
                                {scoreOf('p2')}
                              </div>
                              {playable && (
                                <>
                                  <Button
                                    variant="default"
                                    className="tm-play"
                                    onClick={() =>
                                      onPlayMatch(active.id, m, m.p1?.id === myId ? m.p2!.id : m.p1!.id)
                                    }
                                  >
                                    <Icon name="play" size={16} /> {t('tourn.play')}
                                  </Button>
                                  {/* Elle "Kazandim/Kaybettim" KALDIRILDI: sonuc yalniz sunucudaki gercek mac
                                      sonucundan gelir (App mac bitince otomatik bildirir, sunucu dogrular). */}
                                </>
                              )}
                              {/* FINAL uyarısı: 3.'lük bitmeden / opens_at gelmeden final oynanmaz. */}
                              {isFinalMatch && finalGated && !!m.p1 && !!m.p2 && (
                                <div className="tm-gate">
                                  {tp3 && !tp3.winner
                                    ? t('tourn.finalAfterThird')
                                    : t('tourn.finalOpensIn', { s: gateSecs })}
                                </div>
                              )}
                            </div>
                          </div>
                        )
                      })}
                    </div>
                  </div>
                )
              })}
              {/* Sampiyon: finalin sagi, tac ile. Final turu 3.'luk macini da icerdiginden
                  final ust-yariya oturur; sampiyon TAM finalin hizasinda dursun diye final
                  turunun YUVA yapisini birebir aynala (final yuvasi=sampiyon, 3.'luk yuvasi=bos). */}
              {!!active.bracket?.length && (
                <div
                  className="tourn-round tourn-champ-col"
                  style={{ background: `color-mix(in srgb, var(--tourn-round-tint), var(--tourn-round-shade) ${active.bracket.length * 5}%)` }}
                >
                  <div className="tourn-round-title">{t('tourn.champion')}</div>
                  <div className="tourn-round-body">
                    {active.bracket[active.bracket.length - 1].map((m, i) => (
                      <div key={m.key ?? i} className="tb-slot">
                        {!m.third_place && (
                          <>
                            <span className={`tb-in${champ ? ' on' : ''}`} aria-hidden="true" />
                            <div className={`tourn-champ${champ ? ' done' : ''}`}>
                              <Icon name="crown" size={18} />
                              <span className="tm-name">{champ ? champ.name : '?'}</span>
                            </div>
                          </>
                        )}
                      </div>
                    ))}
                  </div>
                </div>
              )}
            </div>
            </>
          )}
        </div>
        {confirm && active && (
          <div className="register-overlay modal" role="dialog" aria-modal="true">
            <div className="register-card tourn-confirm" onClick={(e) => e.stopPropagation()}>
              {confirm === 'join' ? (
                <>
                  <h3>{t('tourn.joinTitle')}</h3>
                  <p className="tourn-confirm-desc">{isTl ? t('tourn.joinDescTl') : t('tourn.joinDesc')}</p>
                  <div className="tourn-confirm-amt">
                    {isTl ? (
                      <b className="tourn-tl-amt tnum">{fmtTL(active.entry_fee_try!)}</b>
                    ) : (
                      <Coins amount={active.entry_fee ?? 0} size={22} suffix="GC" />
                    )}
                  </div>
                  {active.has_password && (
                    <div className="tourn-pw">
                      <input
                        type="password"
                        className="tourn-pw-input"
                        autoComplete="off"
                        placeholder={t('tourn.pwPlaceholder')}
                        value={joinPw}
                        onChange={(e) => { setJoinPw(e.target.value); setPwError(false) }}
                        aria-invalid={pwError}
                      />
                      {pwError && <p className="tourn-pw-error">{t('tourn.pwWrong')}</p>}
                    </div>
                  )}
                  <div className="tourn-confirm-actions">
                    <Button variant="secondary" onClick={() => { setConfirm(null); setJoinPw(''); setPwError(false) }}>
                      {t('reg.cancel')}
                    </Button>
                    <Button
                      variant="default"
                      disabled={busy || (!!active.has_password && !joinPw.trim())}
                      onClick={() => {
                        const pw = active.has_password ? joinPw : undefined
                        if (isTl) payTl(active.id, pw)
                        else join(active.id, pw)
                      }}
                    >
                      {isTl ? t('tourn.payAndJoin') : t('tourn.join')}
                    </Button>
                  </div>
                </>
              ) : (
                <>
                  <h3>{t('tourn.leaveTitle')}</h3>
                  <p className="tourn-confirm-desc">{t('tourn.leaveDesc')}</p>
                  <div className="tourn-confirm-actions">
                    <Button variant="secondary" onClick={() => setConfirm(null)}>
                      {t('reg.cancel')}
                    </Button>
                    <Button variant="destructive" disabled={busy} onClick={() => leave(active.id)}>
                      {t('tourn.leave')}
                    </Button>
                  </div>
                </>
              )}
            </div>
          </div>
        )}
        {dqTarget && (
          <ConfirmModal
            icon="ban"
            destructive
            title={t('tourn.disqualify')}
            message={t('tourn.dqConfirm', { name: dqTarget.name })}
            confirmLabel={t('tourn.disqualify')}
            onConfirm={() => {
              const { id, userId } = dqTarget
              setDqTarget(null)
              runDisqualify(id, userId)
            }}
            onCancel={() => setDqTarget(null)}
          />
        )}
      </div>
    )
  }

  // Aktif (open/running) ile BİTEN (finished) turnuvalari ayir: biten "Geçmiş"te.
  // Aktifler: başlama zamanı EN YAKIN olan (süresi en az kalan) en üstte (starts_at artan).
  const activeList = list
    .filter((tr) => tr.status !== 'finished')
    .sort(
      (a, b) =>
        (a.starts_at ? new Date(a.starts_at).getTime() : Infinity) -
        (b.starts_at ? new Date(b.starts_at).getTime() : Infinity),
    )
  const pastList = list.filter((tr) => tr.status === 'finished')

  // Tek turnuva karti (aktif + gecmis listelerinde ortak render).
  // Tasarim: turnuva-takvimi (etkinlik) satiri ile ayni yatay duzen — SOL: duzenleyen
  // kurum logosu; ORTA: tarih rozeti + baslik + kurum/mekan + istatistik + doluluk.
  // Etkinlik satirindan farki: OTEL ve HARITA sutunu YOK (online turnuvada mekan yok).
  const renderCard = (tr: Tournament) => {
    // size 0 = sinirsiz kapasite (bracket katilan sayisina gore kurulur) -> hic dolmaz
    const full = tr.size > 0 && tr.count >= tr.size
    const pct = tr.size > 0 ? Math.min(100, Math.round((tr.count / tr.size) * 100)) : 0
    const pool =
      tr.prizes && tr.prizes.length > 0
        ? tr.prizes.reduce((s, p) => s + (p.coins || 0), 0) + (tr.prize_coins ?? 0)
        : tr.prize_coins ?? 0
    const prizeCount = tr.prizes?.length ?? 0
    const start = tr.starts_at ? new Date(tr.starts_at) : null
    const logo = orgLogoSrc(tr.organizer?.logo)
    const openDetail = () => onOpenDetail?.(tr.id, tournUrlSlug(tr))
    return (
      // Kart <button> DEĞİL <div role=button>: havuzlu turnuvada içine ödül dağıtımı
      // kartı (table) güvenle girsin (button içinde table geçersiz). Klavye: onKeyDown.
      <div
        key={tr.id}
        role="button"
        tabIndex={0}
        className={`event-row tourn-row ${tr.status === 'finished' ? 'past' : ''} ${logo ? 'has-logo' : ''}`}
        onClick={openDetail}
        onKeyDown={(e) => {
          if (e.target === e.currentTarget && (e.key === 'Enter' || e.key === ' ')) {
            e.preventDefault()
            openDetail()
          }
        }}
      >
        {/* Sag ust kose flamasi: turnuva-takvimindeki bayrak gibi -> icinde TavlaTV logosu
            (wordmark), bayrak gibi 90 derece dondurulup dik flamayi doldurur. */}
        <span className="event-ribbon tourn-ribbon" aria-hidden="true">
          <span className="event-ribbon-band tourn-ribbon-band">
            <TavlaTvLogo size={20} tone="dark" className="tourn-ribbon-logo" />
          </span>
        </span>
        {/* Sol: duzenleyen kurumun BUYUK logosu (varsa; yoksa sutun render edilmez). */}
        {logo && (
          <div className="event-logo-col">
            <img className="event-kurum-logo" src={logo} alt={tr.organizer?.name ?? ''} />
          </div>
        )}
        {/* Orta: turnuva bilgileri */}
        <div className="event-main">
          {/* Tarih rozeti (baslama gunu) + YER (online turnuva -> "Online") + durum + geri sayim */}
          <div className="event-datebadges">
            {start && (
              <div className="event-datebadge">
                <span className="edb-day">{start.getDate()}</span>
                <span className="edb-month">{monthUpper(start)}</span>
              </div>
            )}
            {/* Online turnuva: etkinlik takvimindeki IL (event-province-top) ile BIREBIR ayni
                format -> tarih rozetinin yaninda buyuk (1.6rem) kiremit "Online". */}
            <span className="event-province-top">{t('tourn.online')}</span>
            <span className={`tcard-status tcard-status-${tr.status}`}>
              {t(`tourn.status.${tr.status}`)}
            </span>
            {/* Turnuva tipi: Swiss -> "{n} Haklı Swiss" (hak sayısı dahil), eleme -> "Eleme Ağacı". */}
            <span className={`tourn-type tourn-type-${tr.type ?? 'bracket'}`}>
              <Icon name={isSwissType(tr.type) ? 'heart' : 'swords'} size={13} />
              {isSwissType(tr.type)
                ? t('swiss.title', { n: tr.swiss_lives ?? 3 })
                : t('tourn.typeBracket')}
            </span>
            <AccessBadge premiumOnly={!!tr.premium_only} />
            {/* Katilim ucreti: rozet satirinin AKISINDA (eskiden kartin sag ustune mutlak
                konumluydu; dar kartta "KAYIT ACIK"/"KATILIMCILAR" ustune biniyordu). */}
            <span className={`tourn-fee ${(tr.entry_fee_try ?? 0) > 0 || tr.entry_fee ? '' : 'free'}`}>
              <Icon name="ticket" size={15} />
              {(tr.entry_fee_try ?? 0) > 0
                ? `${(tr.entry_fee_try! / 100).toLocaleString('tr-TR', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} ₺`
                : tr.entry_fee ? tr.entry_fee.toLocaleString('tr-TR') : t('tourn.free')}
            </span>
            {/* Katilimcilar: UST SATIRDA, durum rozetinin yaninda (kompakt). */}
            <span className="tourn-players">
              <span className="tcard-ic navy" aria-hidden="true">
                <Icon name="users" size={16} />
              </span>
              <span className="tourn-pcount" data-full={full || undefined}>
                {tr.count}
                <small>/{tr.size > 0 ? tr.size : '∞'}</small>
              </span>
              <span className="tourn-plabel">{t('tourn.players')}</span>
              <span className="tourn-pbar" aria-hidden="true">
                <span style={{ width: `${pct}%` }} />
              </span>
            </span>
          </div>
          {/* Geri sayim: tarihin ALTINDA, baslik ile arasinda (kendi satiri). */}
          {tr.status === 'open' && tr.starts_at && (
            <div className="tourn-cd-row">
              <Countdown target={tr.starts_at} onExpire={refreshList} />
            </div>
          )}
          <div className="event-title">
            {tr.name}
            {start && (
              <span className="tourn-title-time">
                {' · '}
                {start.toLocaleTimeString(lang, { hour: '2-digit', minute: '2-digit' })}
              </span>
            )}
          </div>
          {/* Maç detayı: "Maçlar: 3 puan · 3 dk" (liste kartında özet). */}
          <div className="tourn-card-matches">
            <Icon name="target" size={13} /> {t('tourn.lengthLabel')}: <b>{lenLabel(tr.match_length || 1)}</b>
            {!!tr.round_minutes && <b>{` · ${t('tourn.minutes', { n: tr.round_minutes })}`}</b>}
          </div>
          {/* Organizasyon = katkida bulunan kurum (varsa); Duzenleyen = HER online
              turnuvada TavlaTv (sabit kural). Iki ayri satir. */}
          <div className="event-meta">
            {(tr.organizer || tr.logo) && (
              <span className="event-organizer">
                {tr.organizer && <><Icon name="star" size={24} /> {t('tourn.organization')}: {tr.organizer.name}</>}
                {/* Turnuvaya özel logo — kurum adının yanında (detay ile aynı). */}
                {tr.logo && (
                  <img
                    src={orgLogoSrc(tr.logo) ?? undefined}
                    alt=""
                    style={{ height: 22, width: 'auto', verticalAlign: 'middle', marginInlineStart: tr.organizer ? 8 : 0, borderRadius: 2 }}
                  />
                )}
              </span>
            )}
            <span className="event-runby">
              {t('tourn.organizer')}:{' '}
              <TavlaTvLogo size={30} tone="auto" className="event-runby-logo" />
            </span>
          </div>
          {/* Odul dagilimi. Havuzlu (pool_enabled) turnuvada detay sayfasiyla AYNI sik
              satir-ici kart (hero + tablo). Degilse: prizes[] liste / tek toplam odul. */}
          {tr.pool_enabled ? (
            <PrizeBreakdown tr={tr} />
          ) : tr.prizes && tr.prizes.length > 0 ? (
            <div className="tourn-prizes tourn-row-prizes">
              <div className="tp-head">
                <Icon name="medal" size={16} /> {t('tourn.prizeLabel')}
                {prizeCount > 1 ? ` · ${prizeCount}×` : ''}
              </div>
              <ol className="tp-list">
                {tr.prizes.map((pr, i) => (
                  <li key={i} className="tp-row">
                    <span className={`tp-rank${i < 3 ? ' tp-rank-' + (i + 1) : ''}`}>{i + 1}.</span>
                    <span className="tp-desc">{pr.desc || t('tourn.prizeCoinLbl')}</span>
                    <span className="tp-coins">
                      <Coins amount={rankPrizeCoins(tr, i)} gain suffix="coin" size={28} />
                    </span>
                  </li>
                ))}
              </ol>
            </div>
          ) : (
            pool > 0 && (
              <div className="tourn-prizes tourn-row-prizes">
                <div className="tp-head">
                  <Icon name="medal" size={16} /> {t('tourn.prizePool')}
                </div>
                <ol className="tp-list">
                  <li className="tp-row">
                    <span className="tp-rank tp-rank-1">1.</span>
                    <span className="tp-desc">{tr.prize_desc || t('tourn.prizeCoinLbl')}</span>
                    <span className="tp-coins">
                      <Coins amount={pool} gain suffix="coin" size={28} />
                    </span>
                  </li>
                </ol>
              </div>
            )
          )}
          {/* Belirgin detay/lobi baglantisi (tum kart zaten tiklanabilir; bu gorsel ipucu).
              Ödül dağıtımı düğmesi LOBİDE (liste kartında gösterilmez — kullanıcı isteği). */}
          <span className="tourn-lobby-link">
            {t('tourn.lobby')} <Icon name="arrow-right" size={14} />
          </span>
        </div>
      </div>
    )
  }

  // ---- Liste + olustur ----
  return (
    <div className="register-overlay modal page" role="dialog" aria-modal="true">
      <div className="register-card tourn-card" onClick={(e) => e.stopPropagation()}>
        <Button variant="ghost" size="icon" className="modal-close" onClick={onClose} aria-label={t('common.close')}>
          <Icon name="x" size={16} />
        </Button>
        <Breadcrumb items={[homeCrumb(t), { name: t('tourn.title') }]} />
        <h2><Icon name="trophy" size={20} /> {titleOverride || t('tourn.title')}</h2>

        {loading ? (
          <Loading />
        ) : listError && list.length === 0 ? (
          <LoadError onRetry={() => { setLoading(true); refreshList() }} />
        ) : detailId != null && detailError ? (
          <LoadError onRetry={() => setDetailReload((k) => k + 1)} />
        ) : list.length === 0 ? (
          <div className="lb-empty">{t('tourn.empty')}</div>
        ) : (
          <>
            {/* En ustte 1 haftalik takvim (Pzt-Paz); ileri/geri ile haftalar arasi gezinti. */}
            <WeekCalendar list={list} lang={lang} onOpen={(id, slug) => onOpenDetail?.(id, slug)} />
            {/* Takvim altinda CTA: VIP ozel sifreli turnuva -> Canli Turnuva Sistemi sayfasi. */}
            <a className="tourn-week-cta" href="/canli-turnuva-sistemi">
              <Icon name="lock" size={16} />
              <span>{t('tourn.ownPrivateCta')}</span>
              <Icon name="arrow-right" size={14} />
            </a>
            {activeList.length > 0 ? (
              <div className="tourn-list">{activeList.map(renderCard)}</div>
            ) : (
              <div className="lb-empty">{t('tourn.empty')}</div>
            )}
            {/* Biten turnuvalar: sayfanin sonunda "Geçmiş" basligi altinda */}
            {pastList.length > 0 && (
              <div className="tourn-past">
                <h3 className="tourn-past-title">{t('tourn.past')}</h3>
                {/* Yalnız biten son 5 turnuva gösterilir (kullanıcı direktifi). */}
                <div className="tourn-list">{pastList.slice(0, 5).map(renderCard)}</div>
              </div>
            )}
          </>
        )}
      </div>
    </div>
  )
}

// Haftanin Pazartesi'si (yerel saat, 00:00). getDay(): 0=Paz..6=Cmt -> (gün+6)%7 ile 0=Pzt.
function startOfWeekMonday(d: Date): Date {
  const x = new Date(d.getFullYear(), d.getMonth(), d.getDate())
  x.setDate(x.getDate() - ((x.getDay() + 6) % 7))
  return x
}

// HAFTALIK TAKVIM: sayfanin en ustunde 1 haftalik (Pzt-Paz) gorunum; turnuvalari starts_at
// gunune gore dagitir. Ileri/geri ile haftalar arasinda gezilir; "Bu hafta" bugune doner.
function WeekCalendar({ list, lang, onOpen }: {
  list: Tournament[]
  lang: string
  onOpen: (id: number, slug: string) => void
}) {
  const { t } = useT()
  const [offset, setOffset] = useState(0)
  const gridRef = useRef<HTMLDivElement>(null)
  // Mobilde ok navigasyonu GÜN GÜN -> hafta değişince şeridin hangi ucuna kayılacağını işaretler.
  const pendingScroll = useRef<'start' | 'end' | null>(null)
  // Takvim mobilde tek-gün şerit. offset 0'da BUGÜNE kaydır; ok ile komşu haftaya geçildiyse
  // ilgili uca (ilk/son gün) otur. Masaüstünde 7 sütun sığar (overflow yok) -> no-op.
  useEffect(() => {
    const grid = gridRef.current
    if (!grid || grid.scrollWidth <= grid.clientWidth + 2) return
    if (pendingScroll.current === 'start') { grid.scrollLeft = 0; pendingScroll.current = null; return }
    if (pendingScroll.current === 'end') { grid.scrollLeft = grid.scrollWidth; pendingScroll.current = null; return }
    if (offset !== 0) return
    const todayEl = grid.querySelector('.is-today') as HTMLElement | null
    if (todayEl) grid.scrollLeft += todayEl.getBoundingClientRect().left - grid.getBoundingClientRect().left - 8
  }, [offset, list])
  // Mobilde (tek-gün şerit) ok = GÜN: şeridi bir gün kaydır; hafta sınırındaysa komşu haftaya
  // geç + o haftanın ilk/son gününe otur. Masaüstünde (overflow yok) ok = HAFTA (offset ±1).
  const goNext = () => {
    const g = gridRef.current
    if (g && g.scrollWidth > g.clientWidth + 2) {
      if (g.scrollLeft + g.clientWidth < g.scrollWidth - 2) { g.scrollBy({ left: g.clientWidth, behavior: 'smooth' }); return }
      pendingScroll.current = 'start'
    }
    setOffset((o) => o + 1)
  }
  const goPrev = () => {
    const g = gridRef.current
    if (g && g.scrollWidth > g.clientWidth + 2) {
      if (g.scrollLeft > 2) { g.scrollBy({ left: -g.clientWidth, behavior: 'smooth' }); return }
      pendingScroll.current = 'end'
    }
    setOffset((o) => o - 1)
  }
  const weekStart = startOfWeekMonday(new Date())
  weekStart.setDate(weekStart.getDate() + offset * 7)
  const days = Array.from({ length: 7 }, (_, i) => {
    const d = new Date(weekStart)
    d.setDate(weekStart.getDate() + i)
    return d
  })
  const today = new Date()
  today.setHours(0, 0, 0, 0)
  const sameDay = (a: Date, b: Date) =>
    a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate()
  const byDay = (d: Date) =>
    list
      .filter((tr) => tr.starts_at && sameDay(new Date(tr.starts_at!), d))
      .sort((a, b) => new Date(a.starts_at!).getTime() - new Date(b.starts_at!).getTime())
  const weekCount = days.reduce((n, d) => n + byDay(d).length, 0)
  const fmtRange = `${weekStart.toLocaleDateString(lang, { day: 'numeric', month: 'short' })} – ${days[6].toLocaleDateString(lang, { day: 'numeric', month: 'short', year: 'numeric' })}`

  return (
    <div className="tourn-week">
      <div className="tourn-week-head">
        <Button variant="ghost" size="icon" className="tourn-week-nav" onClick={goPrev} aria-label="‹">
          <Icon name="caret-left" size={18} />
        </Button>
        <div className="tourn-week-range">
          <span className="tourn-week-title"><Icon name="calendar" size={15} /> {t('tourn.week.title')}</span>
          <b className="tnum">{fmtRange}</b>
          {offset !== 0 && (
            <button type="button" className="tourn-week-today" onClick={() => setOffset(0)}>{t('tourn.week.this')}</button>
          )}
        </div>
        <Button variant="ghost" size="icon" className="tourn-week-nav" onClick={goNext} aria-label="›">
          <Icon name="caret-right" size={18} />
        </Button>
      </div>
      <div className="tourn-week-grid" ref={gridRef}>
        {days.map((d, i) => {
          const items = byDay(d)
          return (
            <div key={i} className={`tourn-week-day ${sameDay(d, today) ? 'is-today' : ''} ${items.length ? 'has' : ''}`}>
              <div className="tourn-week-dtop">
                <span className="tourn-week-dname">{d.toLocaleDateString(lang, { weekday: 'short' })}</span>
                {/* Bugün rozeti = turnuva kartındaki tarih rozetiyle AYNI tasarım (gün + ay, kiremit kare). */}
                <span className="tourn-week-dnum tnum">
                  <span className="twd-d">{d.getDate()}</span>
                  {sameDay(d, today) && <span className="twd-m">{monthUpper(d)}</span>}
                </span>
              </div>
              <div className="tourn-week-items">
                {items.map((tr) => {
                  const isSwiss = isSwissType(tr.type)
                  const ms = tr.starts_at ? new Date(tr.starts_at).getTime() - Date.now() : 0
                  // Kaç kaldı: en büyük birim (gün/saat/dk); başladıysa durum etiketi.
                  const left = ms <= 0
                    ? t('tourn.status.' + tr.status)
                    : ms >= 86400000
                      ? `${Math.floor(ms / 86400000)}${t('tourn.cal.d')}`
                      : ms >= 3600000
                        ? `${Math.floor(ms / 3600000)}${t('tourn.cal.h')}`
                        : `${Math.max(1, Math.ceil(ms / 60000))}${t('tourn.cal.m')}`
                  return (
                    <div
                      key={tr.id}
                      className={`tourn-week-chip twc-s-${tr.status}`}
                      onClick={() => onOpen(tr.id, tournUrlSlug(tr))}
                      title={tr.name}
                    >
                      <div className="twc-top">
                        <span className="twc-time tnum">
                          {tr.status === 'open' && <span className="twc-live" aria-hidden="true" />}
                          {new Date(tr.starts_at!).toLocaleTimeString(lang, { hour: '2-digit', minute: '2-digit' })}
                        </span>
                        <span className={`twc-type twc-type-${isSwiss ? 'swiss' : 'bracket'}`}>
                          {isSwiss ? t('tourn.cal.swiss') : t('tourn.cal.bracket')}
                        </span>
                      </div>
                      <span className="twc-name">{tr.name}</span>
                      <div className="twc-foot">
                        {tr.status === 'finished' ? (
                          // Biten turnuva: lobi butonu yok, tek satır şampiyon.
                          <span className="twc-champ tnum" title={tr.champion?.name || ''}>
                            <Icon name="crown" size={11} /> {tr.champion ? `${t('tourn.champion')}: ${tr.champion.name}` : left}
                          </span>
                        ) : (
                          <>
                            {tr.status === 'open' && ms > 0 ? (
                              <Countdown target={tr.starts_at!} className="twc-left twc-cd tnum" />
                            ) : (
                              <span className="twc-left tnum"><Icon name="clock" size={11} /> {left}</span>
                            )}
                            <button
                              type="button"
                              className="twc-go"
                              onClick={(e) => { e.stopPropagation(); onOpen(tr.id, tournUrlSlug(tr)) }}
                            >
                              {tr.status === 'open' ? t('tourn.join') : t('tourn.lobby')}
                            </button>
                          </>
                        )}
                      </div>
                    </div>
                  )
                })}
              </div>
            </div>
          )
        })}
      </div>
      {weekCount === 0 && <div className="tourn-week-empty">{t('tourn.week.none')}</div>}
    </div>
  )
}

// Katilim kosulu rozeti: Premium'a ozel (tac) / Tum uyeler. Misafir hicbir turnuvaya katilamaz.
function AccessBadge({ premiumOnly }: { premiumOnly: boolean }) {
  const { t } = useT()
  return premiumOnly ? (
    <span className="tourn-access tourn-access-premium" title={t('tourn.premiumOnlyHint')}>
      <PremiumCrown size={14} /> {t('tourn.premiumOnly')}
    </span>
  ) : (
    <span className="tourn-access tourn-access-all" title={t('tourn.membersHint')}>
      <Icon name="users" size={14} /> {t('tourn.members')}
    </span>
  )
}
