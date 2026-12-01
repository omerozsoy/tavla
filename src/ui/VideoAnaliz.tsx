import { useCallback, useEffect, useRef, useState } from 'react'
import GeometryAligner, { type Geometry } from './GeometryAligner'
import VideoReview from './VideoReview'
import type { LogEntry } from './MatchReport'
import {
  videoUpload,
  videoGeometry,
  videoStatus,
  videoList,
  videoFrameBlob,
  videoAnalyze,
  type VideoStatus,
  type VideoJobRow,
  type VideoUploadMeta,
  type MatReview as MatReviewResp,
} from '../api'
import './VideoAnaliz.css'

// İnceleme/düzelt editörü (VideoReview) durumu — cached analysis varsa onu, yoksa analyze çağır.
type ReviewState = {
  jobId: number
  turns: import('../api').VideoTurn[]
  log: LogEntry[]
  names: string[] | null
  matchLength: number | null
}

// --- Saf karar mantığı (test edilir; React glue aşağıda) ---

export const MATCH_LENGTHS = [1, 3, 5, 7, 9, 11, 13, 15, 17, 19, 21, 23, 25]

export function canSubmit(file: Blob | null, matchLength: number | null): boolean {
  return !!file && !!matchLength
}

/** uploaded = kare hazır, geometri bekleniyor -> aligner göster. Diğer durumlarda gizli. */
export function showAligner(status: VideoStatus): boolean {
  return status === 'uploaded'
}

export function statusLabel(status: VideoStatus, progress: number): string {
  switch (status) {
    case 'uploaded': return 'Geometri bekliyor'
    case 'fitted': return 'Sırada'
    case 'queued': return 'Sırada'
    case 'processing': return `İşleniyor %${progress}`
    case 'review': return 'İnceleme'
    case 'ready': return 'Hazır'
    case 'failed': return 'Hata'
  }
}

const TERMINAL: VideoStatus[] = ['review', 'ready', 'failed']
const isActive = (s: VideoStatus) => !TERMINAL.includes(s) && s !== 'uploaded'

// --- Sayfa ---

type Tab = 'tekli' | 'toplu' | 'gecmis'

export default function VideoAnaliz({ titleOverride, onClose }: { titleOverride?: string; onClose: () => void }) {
  const [tab, setTab] = useState<Tab>('tekli')
  const [review, setReview] = useState<ReviewState | null>(null)
  const [reviewing, setReviewing] = useState(false)
  const [reviewErr, setReviewErr] = useState<string | null>(null)

  // İncele: cached analysis (READY) varsa onu, yoksa analyze (REVIEW ilk kez) -> MatReview'a besle.
  const openReview = useCallback(async (id: number) => {
    setReviewing(true); setReviewErr(null)
    try {
      const d = await videoStatus(id)
      const a: MatReviewResp = d.analysis?.ok ? d.analysis : (await videoAnalyze(id)).analysis
      if (!a?.ok || !Array.isArray(a.log) || a.log.length === 0) throw new Error('Analiz alınamadı')
      setReview({
        jobId: id,
        turns: d.turns ?? [],
        log: a.log,
        names: a.names ?? null,
        matchLength: a.matchLength ?? d.match_length ?? null,
      })
    } catch (e) {
      setReviewErr(e instanceof Error ? e.message : 'Analiz başarısız (gnubg geçici olabilir, tekrar dene)')
    } finally {
      setReviewing(false)
    }
  }, [])

  if (review) {
    return (
      <VideoReview
        jobId={review.jobId}
        turns={review.turns}
        log={review.log}
        names={review.names}
        matchLength={review.matchLength}
        onClose={() => setReview(null)}
      />
    )
  }

  return (
    <div className="va">
      <div className="va-head">
        <h1>{titleOverride || 'Video Analiz'}</h1>
        <button type="button" className="va-close" onClick={onClose}>Kapat</button>
      </div>
      <div className="va-tabs" role="tablist">
        {([['tekli', 'Tekli'], ['toplu', 'Toplu'], ['gecmis', 'Geçmiş']] as [Tab, string][]).map(([k, t]) => (
          <button
            key={k}
            type="button"
            role="tab"
            aria-selected={tab === k}
            className={`va-tab${tab === k ? ' va-tab--on' : ''}`}
            onClick={() => setTab(k)}
          >
            {t}
          </button>
        ))}
      </div>
      {reviewErr && <p className="va-err">{reviewErr}</p>}
      {tab === 'tekli' && <TekliTab onReview={openReview} reviewing={reviewing} />}
      {tab === 'toplu' && <TopluTab />}
      {tab === 'gecmis' && <GecmisTab onReview={openReview} reviewing={reviewing} />}
    </div>
  )
}

function TekliTab({ onReview, reviewing }: { onReview: (id: number) => void; reviewing: boolean }) {
  const [file, setFile] = useState<File | null>(null)
  const [matchLength, setMatchLength] = useState<number | null>(null)
  const [title, setTitle] = useState('')
  const [winner, setWinner] = useState('')
  const [loser, setLoser] = useState('')
  const [job, setJob] = useState<{ id: number; status: VideoStatus; progress: number } | null>(null)
  const [frameUrl, setFrameUrl] = useState<string | null>(null)
  const [geom, setGeom] = useState<Geometry | null>(null)
  const [busy, setBusy] = useState(false)
  const [progress, setProgress] = useState(0)
  const [err, setErr] = useState<string | null>(null)

  // Aligner karesi (auth'lu blob) — job uploaded olunca çek, temizlikte revoke et.
  useEffect(() => {
    if (!job || !showAligner(job.status)) return
    let url: string | null = null
    videoFrameBlob(job.id).then((u) => { url = u; setFrameUrl(u) }).catch(() => {})
    return () => { if (url) URL.revokeObjectURL(url) }
  }, [job])

  // İşleniyorken durum poll (3sn).
  useEffect(() => {
    if (!job || !isActive(job.status)) return
    const t = setInterval(async () => {
      try {
        const d = await videoStatus(job.id)
        setJob({ id: d.id, status: d.status, progress: d.progress })
      } catch { /* geçici — sonraki tick dener */ }
    }, 3000)
    return () => clearInterval(t)
  }, [job])

  async function submit() {
    if (!canSubmit(file, matchLength) || busy) return
    setBusy(true); setErr(null); setProgress(0)
    try {
      const meta: VideoUploadMeta = { match_length: matchLength!, title: title || undefined, winner: winner || undefined, loser: loser || undefined }
      const r = await videoUpload(file!, meta, setProgress)
      setJob({ id: r.id, status: r.status, progress: 0 })
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Yükleme başarısız')
    } finally {
      setBusy(false)
    }
  }

  async function sendGeometry() {
    if (!job || !geom || busy) return
    setBusy(true); setErr(null)
    try {
      const r = await videoGeometry(job.id, geom)
      setJob({ id: job.id, status: r.status, progress: 0 })
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Geometri gönderilemedi')
    } finally {
      setBusy(false)
    }
  }

  if (job && showAligner(job.status) && frameUrl) {
    return (
      <div className="va-pane">
        <p className="va-hint">Tahtayı kareye oturt, sonra işleme gönder.</p>
        <GeometryAligner frameUrl={frameUrl} onChange={setGeom} />
        {err && <p className="va-err">{err}</p>}
        <button type="button" className="va-primary" disabled={!geom || busy} onClick={sendGeometry}>
          İşleme gönder
        </button>
      </div>
    )
  }

  if (job) {
    const canReview = job.status === 'review' || job.status === 'ready'
    return (
      <div className="va-pane">
        <p className="va-status">{statusLabel(job.status, job.progress)}</p>
        {err && <p className="va-err">{err}</p>}
        {canReview && (
          <button type="button" className="va-primary" disabled={reviewing} onClick={() => onReview(job.id)}>
            {reviewing ? 'Analiz ediliyor…' : 'İncele'}
          </button>
        )}
        <button type="button" className="va-ghost" onClick={() => { setJob(null); setFile(null); setGeom(null); setFrameUrl(null) }}>
          Yeni video
        </button>
      </div>
    )
  }

  return (
    <form className="va-pane va-form" onSubmit={(e) => { e.preventDefault(); submit() }}>
      <label className="va-field">
        <span>Maç uzunluğu *</span>
        <select value={matchLength ?? ''} onChange={(e) => setMatchLength(e.target.value ? Number(e.target.value) : null)}>
          <option value="">Seç…</option>
          {MATCH_LENGTHS.map((n) => <option key={n} value={n}>{n} puan</option>)}
        </select>
      </label>
      <label className="va-field">
        <span>Video *</span>
        <input type="file" accept="video/*" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
      </label>
      <label className="va-field"><span>Başlık</span><input value={title} onChange={(e) => setTitle(e.target.value)} /></label>
      <label className="va-field"><span>Kazanan</span><input value={winner} onChange={(e) => setWinner(e.target.value)} /></label>
      <label className="va-field"><span>Kaybeden</span><input value={loser} onChange={(e) => setLoser(e.target.value)} /></label>
      {err && <p className="va-err">{err}</p>}
      {busy && (
        <div className="va-progress" role="progressbar" aria-valuenow={progress} aria-valuemin={0} aria-valuemax={100}>
          <div className="va-progress-fill" style={{ width: `${progress}%` }} />
          <span className="va-progress-txt">{progress < 100 ? `Yükleniyor… %${progress}` : 'Sunucu işliyor…'}</span>
        </div>
      )}
      <button type="submit" className="va-primary" disabled={!canSubmit(file, matchLength) || busy}>
        {busy ? (progress < 100 ? `Yükleniyor… %${progress}` : 'İşleniyor…') : 'Yükle'}
      </button>
    </form>
  )
}

type BulkRow = { name: string; status: VideoStatus | 'aktarılıyor'; progress: number; id?: number; error?: string }

function TopluTab() {
  const [matchLength, setMatchLength] = useState<number | null>(null)
  const [rows, setRows] = useState<BulkRow[]>([])

  // Her dosya bağımsız yüklenir (biri patlarsa diğerleri etkilenmez).
  async function pick(files: FileList | null) {
    if (!files || !matchLength) return
    const start = rows.length
    setRows((r) => [...r, ...Array.from(files).map((f) => ({ name: f.name, status: 'aktarılıyor' as const, progress: 0 }))])
    Array.from(files).forEach((f, i) => {
      videoUpload(f, { match_length: matchLength })
        .then((r) => setRows((rs) => rs.map((row, idx) => idx === start + i ? { ...row, status: r.status, id: r.id } : row)))
        .catch((e) => setRows((rs) => rs.map((row, idx) => idx === start + i ? { ...row, status: 'failed', error: e instanceof Error ? e.message : 'Hata' } : row)))
    })
  }

  return (
    <div className="va-pane">
      <label className="va-field">
        <span>Maç uzunluğu *</span>
        <select value={matchLength ?? ''} onChange={(e) => setMatchLength(e.target.value ? Number(e.target.value) : null)}>
          <option value="">Seç…</option>
          {MATCH_LENGTHS.map((n) => <option key={n} value={n}>{n} puan</option>)}
        </select>
      </label>
      <label className="va-field">
        <span>Videolar *</span>
        <input type="file" accept="video/*" multiple disabled={!matchLength} onChange={(e) => pick(e.target.files)} />
      </label>
      <ul className="va-rows">
        {rows.map((r, i) => (
          <li key={i} className="va-row">
            <span className="va-row__name">{r.name}</span>
            <span className="va-row__st">{r.status === 'aktarılıyor' ? 'Aktarılıyor…' : statusLabel(r.status, r.progress)}</span>
            {r.error && <span className="va-err">{r.error}</span>}
          </li>
        ))}
      </ul>
      <p className="va-hint">Toplu yüklenen her video ayrıca Geçmiş'ten geometri oturtulup işleme alınır.</p>
    </div>
  )
}

function GecmisTab({ onReview, reviewing }: { onReview: (id: number) => void; reviewing: boolean }) {
  const [jobs, setJobs] = useState<VideoJobRow[]>([])
  const [loading, setLoading] = useState(true)

  const refresh = useCallback(async () => {
    try { setJobs((await videoList()).jobs) } catch { /* geçici */ } finally { setLoading(false) }
  }, [])

  const ref = useRef(refresh)
  ref.current = refresh
  useEffect(() => {
    refresh()
    const t = setInterval(() => ref.current(), 5000)
    return () => clearInterval(t)
  }, [refresh])

  if (loading) return <div className="va-pane"><p className="va-hint">Yükleniyor…</p></div>
  if (!jobs.length) return <div className="va-pane"><p className="va-hint">Henüz video yok.</p></div>

  return (
    <div className="va-pane">
      <table className="va-table">
        <thead><tr><th>Ad</th><th>Oyuncular</th><th>Uzunluk</th><th>Tarih</th><th>Durum</th><th></th></tr></thead>
        <tbody>
          {jobs.map((j) => (
            <tr key={j.id}>
              <td>{j.title || `#${j.id}`}</td>
              <td>{[j.winner, j.loser].filter(Boolean).join(' – ') || '—'}</td>
              <td>{j.match_length}</td>
              <td>{new Date(j.created_at).toLocaleDateString('tr-TR')}</td>
              <td><span className={`va-badge va-badge--${j.status}`}>{statusLabel(j.status, j.progress)}</span></td>
              <td>
                {(j.status === 'review' || j.status === 'ready') && (
                  <button type="button" className="va-link" disabled={reviewing} onClick={() => onReview(j.id)}>İncele</button>
                )}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}
