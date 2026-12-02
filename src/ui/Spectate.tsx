import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { useT } from '../i18n'
import { Icon } from './Icon'
import Loading from './Loading'
import { Button } from '@/components/ui/button'
import { useEscape } from './useEscape'
import Board from './Board'
import Sidebar from './Sidebar'
import ViewersBadge from './ViewersBadge'
import Chat from './Chat'
import ClockStack from './ClockStack'
import DiceRow from './Dice'
import { showRoom, watchRoom, roomSummary, sendChat, adminForfeitRoom, type RoomView, type ServerMatch, type RoomViewer, type RoomSummary } from '../api'
import MatchSummary from './MatchSummary'
import MatchResult from './MatchResult'
import PublicProfile from './PublicProfile'
import { divisionOfPR } from '../badges'
import { Sound, isMuted, setMuted, getVolume, setVolume } from '../sound'
import { pipCount } from '../engine/evaluate'
import { cloneState } from '../engine/board'
import { applyStep, generateMoves, hasNoMove } from '../engine/moves'
import { liveMoveDelta } from '../online/liveMoves'
import { subscribeRoom } from '../online/realtime'
import { interpClock, type ClockAnchor, type ClockView } from '../online/clockView'
import { boardSig, validLivePrefix } from '../online/spectateAnim'
import { sourceRect, destEl, flyChecker, type MoveStyle } from './moveAnim'
import type { GameState, Player, Step } from '../engine/types'

// İzleyicinin taş/animasyon tercihi (oyuncununkiyle aynı localStorage anahtarları).
const specMoveStyle = (): MoveStyle => {
  try {
    const v = localStorage.getItem('tavla.move')
    return v === 'off' || v === 'slide' || v === 'arc' || v === 'lift' ? v : 'slide'
  } catch {
    return 'slide'
  }
}
const specAnimOn = (): boolean => {
  try {
    return localStorage.getItem('tavla.animoff') !== '1'
  } catch {
    return true
  }
}

// Legacy (istemci-state) oda snapshot'i: PUT edilen state nesnesi.
interface LegacySnap {
  turnStart?: GameState
  played?: Step[] // bu turda oynanan adımlar (turnStart'a uygulanır -> GÜNCEL tahta)
  match?: {
    target?: number
    score?: Record<Player, number>
    cube?: { value: number; owner: Player | null }
    isCrawford?: boolean
  }
}

// turnStart + oynanan adımlar -> GÜNCEL tahta (gerçek oyuncu ne görüyorsa o). App.applyPlayed ile aynı.
function applyPlayed(base: GameState, played: Step[]): GameState {
  const s = cloneState(base)
  for (const step of played) applyStep(s, step, base.turn)
  return s
}

// Canli mac izleme: oda durumunu periyodik yoklar, GERCEK OYUN TAHTASINI (tam boy, salt-okunur)
// oynuyormus gibi gosterir. Hem legacy (state.turnStart) hem otoriter (server_state) oda desteklenir.
export default function Spectate({
  code,
  viewerName,
  isAdmin = false,
  onClose,
  onMessage,
  onAddFriend,
}: {
  code: string
  p1?: string
  p2?: string
  viewerName?: string // izleyicinin adı (giriş yoksa misafir); presence heartbeat için
  isAdmin?: boolean // admin: izlenen maçın kodu rozette görünür (şikayet/arama için)
  onClose: () => void
  onMessage?: (uid: number) => void // izlenen maçtaki oyuncuya DM aç (arkadaş olmasa da istek düşer)
  onAddFriend?: (uid: number) => void // izlenen maçtaki oyuncuya arkadaşlık isteği (Çevrimiçi Oyuncular ile aynı)
}) {
  const { t } = useT()
  useEscape(onClose)
  const [rv, setRv] = useState<RoomView | null>(null)
  const [gone, setGone] = useState(false)
  // Gecersiz / silinmis oda kodu (404/410): eskiden hata yutulup sonsuza dek "Yukleniyor…" +
  // "Izleniyor" rozeti gosteriliyordu -> net mesaj + geri donus dugmesi, poll durur.
  const [notFound, setNotFound] = useState(false)
  const [viewers, setViewers] = useState<RoomViewer[]>([])
  const [viewerCount, setViewerCount] = useState(0)
  const verRef = useRef(-1)
  // Maç Özeti (izleyici): sunucuda bir kez hesaplanıp önbelleklenen özet. Butonla açılır.
  const [summary, setSummary] = useState<RoomSummary | null>(null)
  const [summaryOpen, setSummaryOpen] = useState(false)
  // PR poll tavana (~3dk) ulaşıp authPr hâlâ YOKSA: sonuç kartı sonsuza dek %90 "hesaplanıyor"
  // spinner'ında donmasın (izleyici şikayeti) -> timeout bayrağı ile "—"a düş.
  const [prTimedOut, setPrTimedOut] = useState(false)
  // Motor terminal hata: motor_review yok/bozuk → poll durur, hata gösterilir (sessizce gnubg'ye DÜŞME).
  const [motorSummaryError, setMotorSummaryError] = useState<string | null>(null)
  // İzleyici tahta yönü: varsayılan beyaz altta (flip=false). Buton ile üst/alt değiştirilir
  // (tamamen görsel/yerel; oynayanları etkilemez). sideOf, bir rengin o anki ekran tarafını verir.
  const [flip, setFlip] = useState(false)
  const sideOf = (c: Player): 'top' | 'bottom' => ((c === 'white') !== flip ? 'bottom' : 'top')
  // Yönetici moderasyon: sohbette isme tıklanınca açılan oyuncu profili (oradan konuşma yasağı).
  const [profileId, setProfileId] = useState<number | null>(null)
  // Yönetici "Maçtan At": onay modalı (atılacak oyuncu + opsiyonel sebep). Atılan hükmen kaybeder.
  const [kick, setKick] = useState<{ uid: number; name: string } | null>(null)
  const [kickReason, setKickReason] = useState('')
  const [kicking, setKicking] = useState(false)
  const [kickErr, setKickErr] = useState<string | null>(null)

  const doKick = async () => {
    if (!kick) return
    setKicking(true)
    setKickErr(null)
    try {
      await adminForfeitRoom(code, kick.uid, kickReason.trim() || undefined)
      setKick(null)
      setKickReason('')
      // Sonraki poll odayı 'finished' olarak yakalar (atılan kaybetti); izleme sonuç kartına döner.
    } catch {
      setKickErr('İşlem başarısız — yetki veya maç durumu uygun değil.')
    } finally {
      setKicking(false)
    }
  }

  // Yönetici/destek izlerken sohbete yazar (backend yalnız admin/support'a izin verir; isim önünde
  // rol kalkanı taşır). Dönen mesaj listesini anında yansıt; sonraki poll de tazeler.
  const handleAdminChat = async (text: string) => {
    try {
      const res = await sendChat(code, text)
      if (res.messages) setRv((cur) => (cur ? { ...cur, messages: res.messages } : cur))
    } catch {
      /* yut: hata olursa sonraki poll zaten günceller */
    }
  }

  useEffect(() => {
    let alive = true
    let misses = 0
    const poll = async () => {
      try {
        const r = await showRoom(code, verRef.current >= 0 ? verRef.current : undefined)
        if (!alive) return
        if (r === null) return // degismedi
        // SINCE = backend'in "degisti mi" kiyasladigi EFEKTIF surum. Otoriter odada bu server_version'dir
        // (legacy `version` otoriter akista ARTMAZ -> hep 0 -> since=0 -> ASLA 204/delta -> her poll
        // 19KB tam state tasirdi). Oyuncu poll'u (App.tsx appliedServerVersionRef) zaten boyle yapar.
        verRef.current = r.authoritative ? (r.server_version ?? r.version) : r.version
        setRv(r)
        if (r.status === 'finished') {
          misses++
          if (misses > 2) setGone(true)
        } else {
          misses = 0
        }
      } catch (e) {
        const st = (e as { status?: number })?.status
        if (alive && (st === 404 || st === 410)) {
          setNotFound(true)
          window.clearInterval(id)
        }
        /* diger hatalar gecici ag hatasi -> sonraki poll dener */
      }
    }
    // GERÇEK-ZAMANLI PUSH (2026-10-11): spectate ESKİDEN yalnız 1200ms poll idi -> izlerken rakip
    // zarı/hamlesi/saati hep geç geliyordu (oyun sayfası push'a aboneydi, izle DEĞİL). Artık oda
    // kanalına abone ol: 'room.updated' gelince ANINDA poll -> oynanış canlı akar. Push yoksa
    // (bağlanamadı) 600ms yedek poll (eski 1200'den hızlı). Payload uygulanmaz, yalnız poll tetikler.
    const id = window.setInterval(poll, 600)
    poll()
    let offRoom = () => {}
    void subscribeRoom(code, () => { if (alive) void poll() }).then((off) => {
      if (!alive) off()
      else offRoom = off
    })
    return () => {
      alive = false
      window.clearInterval(id)
      offRoom()
    }
  }, [code])

  // İzleme presence heartbeat: ~5sn'de bir kendini izleyici olarak bildir + izleyen listesini al.
  useEffect(() => {
    let alive = true
    const beat = async () => {
      try {
        const r = await watchRoom(code, viewerName)
        if (!alive) return
        setViewers(r.viewers)
        setViewerCount(r.count)
      } catch {
        /* geçici */
      }
    }
    beat()
    const id = window.setInterval(beat, 5000)
    return () => {
      alive = false
      window.clearInterval(id)
      watchRoom(code, viewerName, true).catch(() => {}) // ayrıl (best-effort)
    }
  }, [code, viewerName])

  // ---- Oda verisinden tahta + maç bilgisini çıkar (otoriter veya legacy) ----
  // DAYANIKLILIK: sunucu ara sıra state=null (geçici) döndürüyor -> ekranı KARARTMA. Son GEÇERLİ
  // oda anlık görüntüsünü koru (izleme donmasın/siyah ekran gelmesin). Yalnız ilk yüklemede boş.
  const rawAuthoritative = !!rv?.authoritative
  const rawLegacy = (rv?.state ?? null) as LegacySnap | null
  const rawBoard: GameState | null = rawAuthoritative
    ? (rv?.server_state ?? null)
    : rawLegacy?.turnStart
      ? applyPlayed(rawLegacy.turnStart, rawLegacy.played ?? [])
      : null
  const lastGoodRef = useRef<RoomView | null>(null)
  if (rawBoard && rv) lastGoodRef.current = rv
  const eff = rawBoard ? rv : lastGoodRef.current // etkin (son geçerli) oda görüntüsü

  const authoritative = !!eff?.authoritative
  const legacy = (eff?.state ?? null) as LegacySnap | null
  // GÜNCEL tahta = turnStart + bu turda oynanan adımlar (gerçek oyuncunun gördüğü).
  const legacyPlayed: Step[] = legacy?.played ?? []
  const board: GameState | null = authoritative
    ? (eff?.server_state ?? null)
    : legacy?.turnStart
      ? applyPlayed(legacy.turnStart, legacyPlayed)
      : null
  const sm: ServerMatch | null = authoritative ? (eff?.server_match ?? null) : null

  // ---- CANLI adım-adım izleme (oynarken gibi) ----
  // Otoriter tahta (board = server_state) TUR BAŞIdır; oynanan adımlar `rv.live`'da gelir
  // (version bump'sız; saat akarken poll döndürür). Adımları YASAL-önekle doğrulayıp adım adım
  // (flyChecker) oynatırız; tur bitince server_state zaten sonucu içerir -> pürüzsüz, ghost yok.
  const moveStyle = useRef(specMoveStyle()).current
  const canAnim = useRef(
    specAnimOn() && specMoveStyle() !== 'off' && !window.matchMedia('(prefers-reduced-motion: reduce)').matches,
  ).current
  const [shown, setShown] = useState<Step[]>([])
  const shownRef = useRef<Step[]>([])
  const shownBaseRef = useRef('') // `shown` hangi baseKey'e ait (tur değişince stale'i atmak için)
  const flightRef = useRef<{ to: number | 'off'; srcRect: DOMRect } | null>(null)
  const timersRef = useRef<number[]>([])
  const clearTimers = () => {
    timersRef.current.forEach((id) => window.clearTimeout(id))
    timersRef.current = []
  }
  // Canlı adımlar: EN TAZE poll'den (rv.live — delta poll'de server_state null olsa da live dolu gelir),
  // renk sıradaki oyuncuyla eşleşmeli. GEÇERLİ önek: her adım o anki tahtada yasal (bayat live'ı ele).
  const liveRaw = (rv?.live ?? eff?.live) as { steps?: Step[]; turn?: Player | null } | null | undefined
  const liveSteps: Step[] =
    board && liveRaw && Array.isArray(liveRaw.steps) && (!liveRaw.turn || liveRaw.turn === board.turn)
      ? (liveRaw.steps as Step[])
      : []
  const baseKey = board ? boardSig(board) : ''
  const validLive = useMemo(
    () => (board ? validLivePrefix(board, liveSteps) : []),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [baseKey, JSON.stringify(liveSteps)],
  )
  const liveKey = validLive.map((s) => `${s.from}>${s.to}`).join(',')

  // Yeni tur başı / zar (baseKey değişti) -> önizleme adımlarını RENDER SIRASINDA sıfırla.
  // NEDEN render'da (useEffect değil): useEffect boyamadan SONRA çalışır; o ana dek bir kare
  // için ESKİ turun adımları YENİ tahtaya uygulanıp (applyPlayed) yanlış taşları oynatır ->
  // hamle bitiminde "kırpışma". React'in "key değişince türetilmiş state'i sıfırla" kalıbı
  // ara kareyi boyamadan yeniden render eder (server_state zaten güncel pozisyonu içerir).
  if (shownBaseRef.current !== baseKey) {
    shownBaseRef.current = baseKey
    shownRef.current = []
    setShown([])
  }
  // Uçuştaki animasyon timer'larını tur değişince iptal et (state sıfırlama yukarıda render'da).
  useEffect(() => {
    clearTimers()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [baseKey])

  // validLive büyüdükçe yeni adımları adım adım oynat (liveMoveDelta: geri-alma/farklı diziyi ele alır).
  useEffect(() => {
    if (!board) return
    const delta = liveMoveDelta(shownRef.current, validLive)
    if (delta.reset) {
      clearTimers()
      shownRef.current = validLive.slice()
      setShown(validLive.slice())
      return
    }
    if (delta.animate.length === 0) return
    if (!canAnim) {
      shownRef.current = validLive.slice()
      setShown(validLive.slice())
      return
    }
    const base = shownRef.current.slice()
    delta.animate.forEach((st, i) => {
      timersRef.current.push(
        window.setTimeout(() => {
          if (moveStyle !== 'off') {
            const r = sourceRect(st.from)
            if (r) flightRef.current = { to: st.to, srcRect: r }
          }
          // Ses: vuruş (rakip blot) mu normal hamle mi? (pre = bu adımdan önceki tahta)
          const pre = applyPlayed(board, base)
          const mySign = board.turn === 'white' ? 1 : -1
          const hit =
            typeof st.to === 'number' &&
            pre.points[st.to] !== 0 &&
            Math.sign(pre.points[st.to]) !== mySign &&
            Math.abs(pre.points[st.to]) === 1
          if (hit) Sound.hit()
          else Sound.move()
          base.push(st)
          shownRef.current = base.slice()
          setShown(base.slice())
        }, i * 500),
      )
    })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [liveKey])

  // Adım eklendikten sonra hedef taşı kaynaktan uçur (oyuncu tarafındaki FLIP'in eşi).
  useLayoutEffect(() => {
    const f = flightRef.current
    if (!f || moveStyle === 'off') {
      flightRef.current = null
      return
    }
    flightRef.current = null
    const el = destEl(f.to)
    if (el) flyChecker(el, f.srcRect, moveStyle as Exclude<MoveStyle, 'off'>)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [shown])

  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => () => clearTimers(), [])

  // Ekranda gösterilen tahta = tur başı (board) + o ana dek oynatılan (shown) adımlar.
  const displayBoard: GameState | null = board ? applyPlayed(board, shown) : null
  // Zar grileşmesi için: otoriterde shown, legacy'de committed played.
  const usedSteps: Step[] = shown.length ? shown : legacyPlayed

  // Ses: yeni zar atışında dice sesi (baseKey değişince, board.dice yeni ve dolu ise).
  const prevDiceKeyRef = useRef('')
  const firstDiceRef = useRef(true)
  useEffect(() => {
    if (!board || !board.dice || board.dice.length === 0) {
      prevDiceKeyRef.current = ''
      return
    }
    const key = `${board.turn}|${board.dice.join(',')}`
    if (key !== prevDiceKeyRef.current) {
      prevDiceKeyRef.current = key
      if (firstDiceRef.current) firstDiceRef.current = false // izleme açılışında ilk zarı ÇALMA
      else Sound.dice()
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [baseKey])

  // İzleme ses kontrolü (hoparlör + kaydırıcı): oyuncununkiyle AYNI kalıcı ayar (sound.ts).
  // Varsayılan AÇIK; misafirler dahil herkes buradan kısıp kapatabilir.
  const [muted, setMutedUi] = useState(() => isMuted())
  const [vol, setVolUi] = useState(() => Math.round(getVolume() * 100))
  const toggleMute = () => {
    const m = !muted
    setMutedUi(m)
    setMuted(m)
    if (!m && vol === 0) {
      setVolume(0.7)
      setVolUi(70)
    }
  }

  const score: Record<Player, number> = sm?.score ??
    legacy?.match?.score ?? { white: 0, black: 0 }
  const target = eff?.target ?? sm?.target ?? legacy?.match?.target ?? 1
  const cubeVal = sm?.cube.value ?? legacy?.match?.cube?.value ?? 1
  const cubeOwner: Player | null = sm?.cube.owner ?? legacy?.match?.cube?.owner ?? null
  const crawford = sm?.crawford ?? legacy?.match?.isCrawford ?? false
  const classic = eff?.classic ?? false // KLASIK TAVLA: izleyicide de küp görseli çizilmez
  // KÜP TEKLİFİ (izleyici görsün): biri küpü çekince (cube.pending set) rakip yanıtı bekleniyor.
  // Eskiden izleyici bunu HİÇ görmüyordu (yalnız kabul SONRASI değer güncelleniyordu). pending
  // renk = teklif EDEN (msg.doubled ile aynı). Board merkezine salt-okunur "X küpü çekti" overlay'i.
  const cubePending: Player | null = sm?.cube.pending ?? null

  // Konvansiyon: p1 = beyaz (altta), p2 = siyah (üstte); izleyici beyaz bakışıyla oturur.
  const p1Name = eff?.p1_name || t('player.white')
  const p2Name = eff?.p2_name || t('player.black')

  // MAÇ BİTTİ mi? Oda 'finished' (kazananın client'ı final-push eder) VEYA >2 poll boyunca
  // finished (gone). Board frozen kalmasın; net sonuç göster. Kazanan: skor hedefe ulaşan;
  // skor belirsizse tahtayı bitiren (off===15). Böylece izleyici sonucu görür + kapatabilir.
  const matchDone = eff?.status === 'finished' || gone
  const winnerColor: Player | null = !matchDone
    ? null
    : score.white >= target
      ? 'white'
      : score.black >= target
        ? 'black'
        : board && board.off.white >= 15
          ? 'white'
          : board && board.off.black >= 15
            ? 'black'
            : null

  // Maç bitince tek sefer kısa bitiş sesi (izleyici tarafsız).
  const endedRef = useRef(false)
  useEffect(() => {
    if (matchDone && !endedRef.current) {
      endedRef.current = true
      Sound.win()
    }
  }, [matchDone])

  // Maç bitince özeti OTOMATİK çek: sonuç kartındaki PR/şans/seviye dolsun (oyuncunun gördüğü kartla
  // aynı). gnubg review (log) ile per-oyuncu PR (authPr) AYRI async job'lar -> review erken "ready"
  // olur ama authPr GEÇ dolar. Eskiden tek çekip "ready"de durulduğundan izleyici PR'ı "—" kalıyordu
  // (per-oyuncu PR job'u henüz bitmemişken yakalanıp poll duruyordu). Artık authPr gelene (ya da
  // ~3dk tavana) kadar poll SÜRER; her ready yanıtta summary tazelenir -> PR gelince kart dolar,
  // Analiz/İstatistik düğmeleri de review hazır olur olmaz çalışır. Bağımlılık [matchDone, code]
  // (summary YOK) -> setSummary re-render'ı effect'i yeniden kurmaz, tight-loop olmaz.
  useEffect(() => {
    if (!matchDone) return
    setPrTimedOut(false)
    setMotorSummaryError(null)
    // İKİ tarafın PR'ı da gelene kadar poll SÜRER (eskiden VEYA idi: kazananın PR'ı önce gelince
    // poll durup kaybeden "—" kalıyordu). 60-deneme tavanı yine korur.
    const hasPr = (s: RoomSummary) =>
      !!s.ready && s.authPr?.white?.pr != null && s.authPr?.black?.pr != null
    // ŞANS (luck) PR'dan AYRI async job -> PR hazır olunca DURMA, luck'i de bekle. Eskiden poll
    // hasPr'de duruyordu; luck PR'dan ~1-2sn sonra gelince izleyici onu HİÇ çekmiyor ve kartta "—"
    // kalıyordu (oyuncu poll'u luckDone'u bekler, izleyici beklemiyordu — kök neden). Cap (60 deneme)
    // luck hiç gelmezse (klasik/karantina) yine sonsuz poll'ü önler -> dürüst "—".
    const hasLuck = (s: RoomSummary) =>
      s.luck?.white?.mwc != null && s.luck?.black?.mwc != null
    let alive = true
    let tries = 0
    let id = 0
    const stop = () => {
      alive = false
      window.clearInterval(id)
    }
    const tick = () => {
      // ponytail: ~60 deneme (~3dk) tavan -> PR job hiç bitmezse (nadir) sonsuz poll yok.
      // Tavanda authPr hâlâ yoksa kartı "—"a düşür (sonsuz %90 spinner yerine).
      if (++tries > 60) {
        setPrTimedOut(true)
        return stop()
      }
      roomSummary(code)
        .then((s) => {
          if (!alive) return
          // FIX 4: motor terminal → poll durdur, hata göster (ready=true ama motorError set).
          if (s.engine === 'motor' && s.motorError) {
            setMotorSummaryError(s.motorError)
            return stop()
          }
          if (!s.ready) return
          setSummary(s)
          if (hasPr(s) && hasLuck(s)) stop()
        })
        .catch(() => {})
    }
    id = window.setInterval(tick, 3000)
    tick()
    return stop
  }, [matchDone, code])

  // SAAT CANLI AKSIN (izleyici KÖK FIX): showRoom sürüm-atlamalı (since=server_version) -> aktif
  // oyuncu düşünürken tahta sürümü DEĞİŞMEZ, poll r===null döner ve eff.clock TAZELENMEZ -> saat
  // DONAR; "süre ancak sıra rakibe geçince (hamle sürümü değiştirince) güncelleniyor" şikayeti.
  // Çözüm oyuncu görünümüyle AYNI: sunucu demirinden (anchor) interpClock ile YEREL say. Snapshot
  // değişmese de geçen süreyle delay/banka erir; yeni snapshot gelince anchor resync olur. Gerçek
  // saat/kayıp sunucuda (izleyici yalnız görüntüler).
  const clkAnchorRef = useRef<ClockAnchor | null>(null)
  const [clkView, setClkView] = useState<ClockView | null>(null)
  const sc = eff?.clock
  const scKey = sc && sc.running ? `${sc.delay}|${sc.white}|${sc.black}|${sc.active}` : ''
  useEffect(() => {
    if (!sc || !sc.running || matchDone) {
      clkAnchorRef.current = null
      setClkView(null)
      return
    }
    clkAnchorRef.current = {
      delay: sc.delay,
      hold: (sc as { hold?: number }).hold ?? 0,
      white: sc.white,
      black: sc.black,
      active: sc.active,
      at: Date.now(),
    }
    setClkView(interpClock(clkAnchorRef.current, Date.now()))
    const id = window.setInterval(() => {
      const a = clkAnchorRef.current
      if (a) setClkView(interpClock(a, Date.now()))
    }, 250)
    return () => window.clearInterval(id)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [scKey, matchDone])

  const mkInfo = (color: Player): Parameters<typeof Sidebar>[0]['top'] => {
    const isP1 = color === 'white'
    const name = isP1 ? p1Name : p2Name
    const uid = (isP1 ? eff?.p1_user_id : eff?.p2_user_id) ?? null
    return {
      name,
      // İzlerken de oyuncuların yönetici/destek kalkanı görünsün (Sidebar RoleBadge p.id ile).
      id: uid,
      // Avatara tıkla -> oyuncu profilini aç (admin ise oradan konuşma yasağı da verilir).
      onOpenProfile: uid ? () => setProfileId(uid) : undefined,
      avatar: (name || '?').slice(0, 1).toUpperCase(),
      sub: '',
      off: displayBoard?.off[color] ?? 0,
      active: displayBoard?.turn === color,
      color,
      score: score[color] ?? 0,
      target,
      rating: (isP1 ? eff?.p1_rating : eff?.p2_rating) ?? null,
      avatarUrl: (isP1 ? eff?.p1_avatar : eff?.p2_avatar) ?? null,
      frame: (isP1 ? eff?.p1_frame : eff?.p2_frame) ?? null,
      country: (isP1 ? eff?.p1_country : eff?.p2_country) ?? null,
      premium: (isP1 ? eff?.p1_premium : eff?.p2_premium) ?? false,
    }
  }

  const clock = eff?.clock
  // Zar yüzleri: GERÇEK oyunla AYNI mantık (çift zarda 2 göster; oynanan adımlara göre 'kullanıldı'
  // grileşir). Kaynak: turnStart.dice (=board.dice; applyStep dice'ı değiştirmez) + oynanan adımlar.
  const diceFaces: { value: number; used: boolean }[] = (() => {
    const d = displayBoard?.dice ?? []
    if (d.length === 0) return []
    if (d.length === 4) {
      const faded = Math.floor(usedSteps.length / 2) // çift: her zar 2 hamle
      return [{ value: d[0], used: faded >= 1 }, { value: d[0], used: faded >= 2 }]
    }
    const used = [false, false]
    for (const st of usedSteps) {
      for (let i = 0; i < d.length; i++) {
        if (!used[i] && d[i] === st.die) { used[i] = true; break }
      }
    }
    return d.slice(0, 2).map((v, i) => ({ value: v, used: used[i] ?? false }))
  })()
  // Aktif oyuncu ALTTA mı? Zarlar gerçek oyundaki gibi onun TARAFINDA: alt oyuncu -> sağ
  // (centerRight), üst oyuncu -> sol (centerLeft). centerMain (orta) DEĞİL. flip'e göre sideOf.
  const activeBottom = displayBoard ? sideOf(displayBoard.turn) === 'bottom' : false
  const diceRow =
    displayBoard && diceFaces.length > 0 ? <DiceRow faces={diceFaces} owner={displayBoard.turn} /> : null
  // Dance (gele): oynayanla BİREBİR — zar dans edenin KENDİ slotunda silik (nm-dice), ortada yalnız
  // "Hamle Yok" yazısı. (App.tsx danceDice ile aynı; eskiden izleyicide zar orta kutuya alınmıştı.)
  const danceDice =
    displayBoard && diceFaces.length > 0 ? (
      <DiceRow faces={diceFaces} owner={displayBoard.turn} className="nm-dice" />
    ) : null

  // GELE / "Hamle Yok" (dance): sıradaki oyuncu zar attı ama (çoğu kez bardaki kırık pulu giremediği
  // için) hiçbir yasal hamlesi yok. Oyuncunun kendisi bu overlay'i görür (App.noMove); izleyici
  // eskiden tur sessizce geçtiği için göremiyordu. Zar YANDA görünür; merkeze salt-okunur not.
  // board = tur başı (server_state) -> oyuncunun generateMoves(turnStart) kontrolüyle BİREBİR aynı.
  const danced =
    !!board && (board.dice?.length ?? 0) > 0 && shown.length === 0 && hasNoMove(generateMoves(board))

  // Maç Özeti aç (izleyici): sunucudan önbellekli özeti çek (ilk açan hesaplatır, sonrası anında;
  // herkes AYNI sonucu alır). Zaten çekildiyse tekrar isteme. Hazır değil/analiz yoksa kısa not.
  const openSummary = async () => {
    if (summary?.ready) {
      setSummaryOpen(true)
      return
    }
    try {
      const s = await roomSummary(code)
      if (s.ready && s.log && s.log.length > 0) {
        setSummary(s)
        setSummaryOpen(true)
      }
    } catch {
      /* özet henüz hazır değil; auto-fetch birazdan tekrar dener */
    }
  }

  // TAM EKRAN "normal sayfa": transform'lu bir ata altında render edildiğinde position:fixed
  // KIRPILIP modal gibi kutuya sıkışıyordu (bkz fixed-portal-transform tuzağı). document.body'ye
  // portal ederek gerçek viewport'u kaplar -> izleme normal tam-ekran sayfa gibi görünür.
  return createPortal(
    <div className="app game-view spectate-view" style={{ position: 'fixed', inset: 0, zIndex: 5000 }}>
      {/* İzleme rozeti (sol üst) */}
      <div className="spectate-badge">
        {!notFound && <span className="live-dot" />} <Icon name="eye" size={14} /> {notFound ? t('live.notFoundBadge') : t('live.watching')}
        {/* Admin: izlenen maçın kodu — tıklayınca panoya kopyalar (panelde bu kodla aranır). */}
        {isAdmin && (
          <button
            type="button"
            className="spectate-code"
            title={t('game.copyMatchId')}
            onClick={() => navigator.clipboard?.writeText(code).catch(() => {})}
          >
            #{code}
          </button>
        )}
      </div>
      {/* Yönetici moderasyon çubuğu: maç sürerken bir oyuncuyu HÜKMEN attır (atılan kaybeder). */}
      {isAdmin && !matchDone && !notFound && (
        <div className="spectate-modbar">
          <span className="spectate-modbar__label"><Icon name="alert" size={13} /> Maçtan at:</span>
          {eff?.p1_user_id ? (
            <button type="button" className="spectate-kick" onClick={() => { setKickErr(null); setKick({ uid: eff.p1_user_id as number, name: p1Name }) }}>
              {p1Name}
            </button>
          ) : null}
          {eff?.p2_user_id ? (
            <button type="button" className="spectate-kick" onClick={() => { setKickErr(null); setKick({ uid: eff.p2_user_id as number, name: p2Name }) }}>
              {p2Name}
            </button>
          ) : null}
        </div>
      )}
      {/* Ses aç/kapa (sağ ALT köşe, misafirler dahil herkes): yalnız aç/kapa — kaydırıcı YOK. */}
      <button
        type="button"
        className="spectate-vol-btn spectate-vol"
        onClick={toggleMute}
        aria-label={t('gm.sound')}
        title={t('gm.sound')}
      >
        <Icon name={muted ? 'mute' : 'volume'} size={18} />
      </button>
      {/* Tarafı değiştir (üst/alt) — izleyici tahtayı 180° çevirir. Görsel/yerel, oyunu etkilemez. */}
      {displayBoard && !matchDone && (
        <button
          type="button"
          className={`spectate-vol-btn spectate-swap${flip ? ' active' : ''}`}
          onClick={() => setFlip((s) => !s)}
          aria-label={t('board.swapSide')}
          title={t('board.swapSide')}
        >
          ⇅
        </button>
      )}
      <Button
        variant="ghost"
        size="icon"
        className="spectate-close"
        onClick={onClose}
        aria-label={t('common.close')}
        title={t('common.close')}
        style={{
          position: 'fixed',
          top: 'calc(14px + env(safe-area-inset-top))',
          right: 'calc(14px + env(safe-area-inset-right))',
          zIndex: 130,
        }}
      >
        <Icon name="x" size={18} />
      </Button>

      <main className="main game-scene">
        <div className="game-area">
          {displayBoard ? (
            <>
              {/* Varsayılan: beyaz altta (flip=false). İzleyici "Tarafı değiştir" ile flip'ler. */}
              <Sidebar
                top={mkInfo(flip ? 'white' : 'black')}
                bottom={mkInfo(flip ? 'black' : 'white')}
                length={target}
                stake={eff?.pot ?? eff?.stake ?? 0}
                crawford={crawford}
              />
              {clock && (
                <ClockStack
                  active={clock.active}
                  delay={clkView?.delay ?? clock.delay}
                  white={clkView?.white ?? clock.white}
                  black={clkView?.black ?? clock.black}
                  final={30}
                  flip={flip}
                  topScore={flip ? score.white : score.black}
                  bottomScore={flip ? score.black : score.white}
                />
              )}
              <Board
                state={displayBoard}
                selectableFroms={new Set()}
                targets={new Set()}
                selectedFrom={null}
                onSelectFrom={() => {}}
                onSelectTarget={() => {}}
                onDragFrom={() => {}}
                pipTop={pipCount(displayBoard, 'black')}
                pipBottom={pipCount(displayBoard, 'white')}
                cube={{ value: cubeVal, owner: cubeOwner }}
                // Küp teklifi: oyuncunun gördüğü AYNI yanıp sönen küp. Karar VERENİN (teklifi
                // alanın=rakip) tarafında durur; izleyici flip'siz oturur (beyaz=alt, siyah=üst).
                cubePendingValue={cubePending ? cubeVal * 2 : null}
                cubePendingSide={cubePending ? sideOf(cubePending === 'white' ? 'black' : 'white') : 'bottom'}
                crawford={crawford}
                classic={classic}
                flip={flip}
                showPip
                centerLeft={!activeBottom ? (danced ? danceDice : diceRow) : null}
                centerRight={activeBottom ? (danced ? danceDice : diceRow) : null}
                centerMain={
                  cubePending ? (
                    <div className="result-box">
                      <div className="result-title">
                        {t('msg.doubled', {
                          name: cubePending === 'white' ? p1Name : p2Name,
                          value: cubeVal * 2,
                        })}
                      </div>
                      <div className="err-detail">{t('cube.waiting')}</div>
                    </div>
                  ) : danced ? (
                    // App.noMove ile BİREBİR: orta kutu YALNIZ "Hamle Yok" yazısı; zar dans edenin
                    // kendi yan slotunda silik (centerLeft/centerRight -> danceDice).
                    <div className="result-box no-moves">
                      <div className="result-title">{t('overlay.noMoves')}</div>
                    </div>
                  ) : null
                }
              />
            </>
          ) : notFound ? (
            <div className="spectate-status spectate-notfound" role="alert">
              <p>{t('live.notFound')}</p>
              <Button variant="default" onClick={onClose}>
                {t('live.backToLive')}
              </Button>
            </div>
          ) : gone ? (
            <div className="spectate-status">{t('live.ended')}</div>
          ) : (
            <Loading />
          )}
        </div>
      </main>

      {/* MAÇ SONU: oyuncunun gördüğü AYNI sonuç kartı (izleyici/misafir modu). Veri sunucudan
          (summary.authPr/luck) + oda poll'undan (isim/avatar/rating/skor). Rövanş/coin yok; yalnız
          Analiz/İstatistik + Kapat. Kazanan belirsizse (no-contest) basit bitti kutusu. */}
      {matchDone && winnerColor && (() => {
        const loserColor: Player = winnerColor === 'white' ? 'black' : 'white'
        const nameOf = (c: Player) => (c === 'white' ? p1Name : p2Name)
        const avatarOf = (c: Player) => (c === 'white' ? eff?.p1_avatar : eff?.p2_avatar) ?? null
        const ratingOf = (c: Player) => (c === 'white' ? eff?.p1_rating : eff?.p2_rating) ?? null
        const prOf = (c: Player) => summary?.authPr?.[c]?.pr ?? null
        const bandOf = (c: Player) => (prOf(c) != null ? t(divisionOfPR(prOf(c)!).key) : '')
        // FIX 4: motor terminal hata → "hazırlanıyor" spinner'ı değil, görünür hata (poll zaten durdu).
        const motorErr = motorSummaryError
        return (
          <>
            <MatchResult
              spectator
              winnerName={nameOf(winnerColor)}
              loserName={nameOf(loserColor)}
              winnerAvatar={avatarOf(winnerColor)}
              loserAvatar={avatarOf(loserColor)}
              winnerColor={winnerColor}
              loserColor={loserColor}
              winnerScore={score[winnerColor]}
              loserScore={score[loserColor]}
              winnerPr={prOf(winnerColor)}
              loserPr={prOf(loserColor)}
              analyzing={!motorErr && !prTimedOut && prOf(winnerColor) == null}
              oppAnalyzing={!motorErr && !prTimedOut && prOf(loserColor) == null}
              progressPct={motorErr ? null : (summary?.progress ?? null)}
              winnerCheckerPr={summary?.authPr?.[winnerColor]?.checker ?? null}
              winnerCubePr={summary?.authPr?.[winnerColor]?.cube ?? null}
              loserCheckerPr={summary?.authPr?.[loserColor]?.checker ?? null}
              loserCubePr={summary?.authPr?.[loserColor]?.cube ?? null}
              winnerBand={bandOf(winnerColor)}
              loserBand={bandOf(loserColor)}
              winnerLuckPct={summary?.luck?.[winnerColor]?.mwc ?? null}
              loserLuckPct={summary?.luck?.[loserColor]?.mwc ?? null}
              luckPending={
                !motorErr &&
                !prTimedOut &&
                (summary?.luck?.[winnerColor]?.mwc == null || summary?.luck?.[loserColor]?.mwc == null)
              }
              winnerRating={ratingOf(winnerColor)}
              loserRating={ratingOf(loserColor)}
              coinAmount={null}
              ratingBefore={null}
              ratingAfter={null}
              ratingIsWinner
              oppRating={null}
              onNewMatch={onClose}
              onRematch={onClose}
              onHome={onClose}
              onAnalysis={openSummary}
              hasReport={false}
              matchCode={code}
            />
            {/* FIX 4: motor-review eksik/bozuk → görünür hata, "hazırlanıyor" değil. */}
            {motorErr && (
              <div className="spectate-motor-error" role="alert">
                Motor analizi yok / hata
              </div>
            )}
          </>
        )
      })()}
      {matchDone && !winnerColor && (
        <div className="spectate-result" role="dialog" aria-modal="true">
          <div className="spectate-result-card">
            <span className="sr-ic" aria-hidden="true">
              <Icon name="trophy" size={30} />
            </span>
            <h3>{t('live.matchEnded')}</h3>
            <div className="sr-winner sr-muted">{t('live.ended')}</div>
            <div className="sr-score">
              <span className="sr-side"><b>{p1Name}</b> {score.white}</span>
              <span className="sr-dash">–</span>
              <span className="sr-side">{score.black} <b>{p2Name}</b></span>
            </div>
            <div className="sr-actions">
              <Button variant="default" className="sr-close" onClick={onClose}>
                {t('common.close')}
              </Button>
            </div>
          </div>
        </div>
      )}

      {/* Maç Özeti modalı (izleyici): oyuncuların gördüğü AYNI tablo; veri sunucuda önbellekli. */}
      {summaryOpen && summary?.ready && summary.log && (
        <MatchSummary
          log={summary.log}
          names={summary.names ?? null}
          matchLength={summary.matchLength ?? null}
          luck={summary.luck}
          authPr={summary.authPr}
          onClose={() => setSummaryOpen(false)}
        />
      )}

      {/* Sol alt: izleyenler (sayı + isimler) — oyuncularla AYNI rozet (bkz ViewersBadge) */}
      <div className="spectate-side">
        <ViewersBadge viewers={viewers} count={viewerCount} />
      </div>

      {/* Yönetici izleme: maç-içi sohbet. SADECE yönetici/destek izlerken YAZABİLİR (oyunculara +
          izleyicilere görünür, isim önünde rol kalkanıyla). Normal izleyicide bu panel hiç çıkmaz. */}
      {isAdmin && (
        <Chat
          messages={rv?.messages ?? []}
          mySlot="p1"
          onSend={handleAdminChat}
          canText
          loggedIn
          autoOpen // izlemeye girince önceden yazılmış sohbet varsa açık gelsin (yönetici görmeden geçmesin)
          // İsme tıkla -> o slot'un oyuncu id'si -> profil (oradan konuşma yasağı verilir).
          onNameClick={(slot) => {
            const uid = (slot === 'p1' ? eff?.p1_user_id : eff?.p2_user_id) ?? null
            if (uid) setProfileId(uid)
          }}
        />
      )}

      {/* Yönetici: sohbetten açılan oyuncu profili. viewerIsAdmin -> "Konuşma Yasağı" + yasak rozeti. */}
      {profileId != null && (
        <PublicProfile
          id={profileId}
          viewerIsAdmin={isAdmin}
          onAddFriend={onAddFriend ? () => onAddFriend(profileId) : undefined}
          onMessage={onMessage ? () => onMessage(profileId) : undefined}
          onClose={() => setProfileId(null)}
        />
      )}

      {/* Yönetici "Maçtan At" onay modalı: atılan oyuncu HÜKMEN kaybeder (puan kaybı), rakip kazanır. */}
      {kick && (
        <div className="spectate-kick-overlay" onClick={() => !kicking && setKick(null)}>
          <div className="spectate-kick-modal" onClick={(e) => e.stopPropagation()}>
            <h3><Icon name="alert" size={16} /> Maçtan At</h3>
            <p>
              <b>{kick.name}</b> maçtan çıkarılacak ve maçı <b>hükmen kaybedecek</b> (puan kaybı).
              Rakibi kazanmış sayılır. Bu işlem geri alınamaz.
            </p>
            <textarea
              className="spectate-kick-reason"
              placeholder="Sebep (opsiyonel — atılan kişiye bildirimde gösterilir)"
              maxLength={200}
              value={kickReason}
              onChange={(e) => setKickReason(e.target.value)}
              disabled={kicking}
            />
            {kickErr && <div className="spectate-kick-err">{kickErr}</div>}
            <div className="spectate-kick-actions">
              <Button variant="ghost" onClick={() => setKick(null)} disabled={kicking}>Vazgeç</Button>
              <Button variant="destructive" onClick={doKick} disabled={kicking}>
                {kicking ? 'Atılıyor…' : 'Maçtan At'}
              </Button>
            </div>
          </div>
        </div>
      )}
    </div>,
    document.body,
  )
}
