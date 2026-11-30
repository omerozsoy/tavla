import { useEffect, useMemo, useRef, useState } from 'react'
import type { LogEntry } from './MatchReport'
import { videoCorrect, videoMediaUrl, type VideoTurn } from '../api'
import Board from './Board'
import { pipCount } from '../engine/evaluate'
import { alignTurnsToLog } from './videoReview/align'
import { groupByGame, editTurn, insertTurn, deleteTurn, swapPlayers } from './videoReview/turnsModel'
import { riskBand, rowLabel } from './videoReview/rowView'
import { boardPosForTurn } from './videoReview/boardPos'
import { seekTimeForTurn } from './videoReview/seek'
import { clampSel } from './videoReview/revalidate'
import './VideoReview.css'

const NO_FROMS = new Set<number | 'bar'>()
const NO_TARGETS = new Set<number | 'off'>()

type Props = {
  jobId: number
  turns: VideoTurn[]
  log: LogEntry[]
  names: string[] | null
  matchLength: number | null
  onClose: () => void
}

// TrackGammon 1:1 3-panelli düzelt editörü. Sol = düzenlenebilir hamle listesi (turns kaynak,
// log risk-annotasyon). Orta = senkron video (Task 6). Sağ = tahta (Task 5).
export default function VideoReview({ jobId, turns: initial, log: initialLog, names, matchLength, onClose }: Props) {
  const [turns, setTurns] = useState<VideoTurn[]>(initial)
  const [log, setLog] = useState<LogEntry[]>(initialLog)
  const [sel, setSel] = useState(0)
  const [editing, setEditing] = useState<number | null>(null)
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<string | null>(null)

  // Re-run validation: düzenlenen turları gönder -> .mat yeniden + yeniden analiz -> log tazele.
  async function revalidate() {
    if (busy) return
    setBusy(true); setErr(null)
    try {
      const r = await videoCorrect(jobId, turns)
      setLog(r.analysis?.log ?? [])
      setSel((s) => clampSel(s, turns.length))
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Yeniden analiz başarısız (gnubg geçici olabilir)')
    } finally {
      setBusy(false)
    }
  }
  const [mediaUrl, setMediaUrl] = useState<string | null>(null)
  const [mediaErr, setMediaErr] = useState(false)
  const videoRef = useRef<HTMLVideoElement>(null)

  // İmzalı video URL'i bir kez al (Bearer yok -> <video src>). Budanmış/yok -> hata mesajı.
  useEffect(() => {
    let alive = true
    videoMediaUrl(jobId).then((r) => alive && setMediaUrl(r.url)).catch(() => alive && setMediaErr(true))
    return () => { alive = false }
  }, [jobId])

  // Seçili hamle değişince videoyu o ana sapla (t null -> seek yok).
  useEffect(() => {
    const t = seekTimeForTurn(turns, sel)
    if (t != null && videoRef.current) videoRef.current.currentTime = t
  }, [sel, turns])

  const aligned = useMemo(() => alignTurnsToLog(turns, log), [turns, log])
  const groups = useMemo(() => groupByGame(turns), [turns])
  const boardPos = useMemo(() => boardPosForTurn(turns, log, sel), [turns, log, sel])
  const nameW = names?.[0] || 'Beyaz'
  const nameB = names?.[1] || 'Siyah'

  const patch = (i: number, p: Partial<VideoTurn>) => setTurns((ts) => editTurn(ts, i, p))
  const addAfter = (i: number) => { setTurns((ts) => insertTurn(ts, i + 1, { p: 'W', d: '', m: '' })); setEditing(i + 1) }
  const remove = (i: number) => { setTurns((ts) => deleteTurn(ts, i)); if (sel >= turns.length - 1) setSel(Math.max(0, turns.length - 2)) }

  return (
    <div className="vr">
      <div className="vr-head">
        <h1>Video Düzelt {matchLength ? `· ${matchLength} puan` : ''}</h1>
        <span className="vr-head-actions">
          {err && <span className="vr-err">{err}</span>}
          <button type="button" className="vr-revalidate" disabled={busy} onClick={revalidate}>
            {busy ? 'Analiz ediliyor…' : '↻ Re-run validation'}
          </button>
          <button type="button" className="vr-close" onClick={onClose}>Kapat</button>
        </span>
      </div>

      <div className="vr-panels">
        {/* SOL: düzenlenebilir hamle listesi */}
        <div className="vr-list">
          <div className="vr-names">
            <span className="vr-name"><i className="vr-dot vr-dot--w" />{nameW}</span>
            <button type="button" className="vr-swap" onClick={() => setTurns(swapPlayers)}>⇄ İsimleri değiştir</button>
            <span className="vr-name">{nameB}<i className="vr-dot vr-dot--b" /></span>
          </div>

          {groups.map((g) => (
            <div key={g.game} className="vr-game">
              <div className="vr-game-sep">Oyun {g.game + 1}</div>
              {g.turns.map(({ turn, index }) => {
                const band = riskBand(aligned[index])
                const { dice, move } = rowLabel(turn)
                const isCube = turn.k === 'cube'
                return (
                  <div
                    key={index}
                    className={`vr-row vr-row--${band}${sel === index ? ' vr-row--sel' : ''}`}
                    onClick={() => setSel(index)}
                  >
                    <i className={`vr-dot vr-dot--${turn.p === 'B' ? 'b' : 'w'}`} />
                    {editing === index ? (
                      <span className="vr-edit">
                        <input className="vr-in vr-in--d" value={turn.d ?? ''} placeholder="zar"
                          onChange={(e) => patch(index, { d: e.target.value })} />
                        <input className="vr-in vr-in--m" value={turn.m ?? ''} placeholder="notasyon"
                          onChange={(e) => patch(index, { m: e.target.value })} />
                        <button type="button" onClick={(e) => { e.stopPropagation(); setEditing(null) }}>✓</button>
                      </span>
                    ) : (
                      <span className="vr-move">
                        {!isCube && dice && <b className="vr-d">{dice}</b>}
                        <span className="vr-m">{isCube ? (move || 'Küp') : (move || '—')}</span>
                      </span>
                    )}
                    <span className="vr-actions">
                      <button type="button" title="Düzenle" onClick={(e) => { e.stopPropagation(); setEditing(editing === index ? null : index) }}>✎</button>
                      <button type="button" title="Sonrasına ekle" onClick={(e) => { e.stopPropagation(); addAfter(index) }}>＋</button>
                      <button type="button" title="Sil" onClick={(e) => { e.stopPropagation(); remove(index) }}>🗑</button>
                    </span>
                  </div>
                )
              })}
            </div>
          ))}
        </div>

        {/* ORTA: senkron video */}
        <div className="vr-video">
          {mediaUrl ? (
            <div className="vr-video-wrap">
              <div className="vr-video-top">Hamle {sel + 1}/{turns.length}</div>
              <video ref={videoRef} src={mediaUrl} controls className="vr-video-el" />
              <div className="vr-video-ctrls">
                <button type="button" disabled={sel <= 0} onClick={() => setSel((s) => Math.max(0, s - 1))}>◄ Önceki</button>
                <button type="button" disabled={sel >= turns.length - 1} onClick={() => setSel((s) => Math.min(turns.length - 1, s + 1))}>Sonraki ►</button>
              </div>
            </div>
          ) : (
            <div className="vr-video-ph">{mediaErr ? 'Video yok / süresi doldu' : 'Video yükleniyor…'}</div>
          )}
        </div>

        {/* SAĞ: seçili hamlenin tahtası (salt-gösterim) */}
        <div className="vr-board">
          {boardPos ? (
            <div className="vr-board-wrap">
              <Board
                state={boardPos}
                selectableFroms={NO_FROMS}
                targets={NO_TARGETS}
                selectedFrom={null}
                onSelectFrom={() => {}}
                onSelectTarget={() => {}}
                onDragFrom={() => {}}
                pipTop={pipCount(boardPos, 'black')}
                pipBottom={pipCount(boardPos, 'white')}
                cube={{ value: 1, owner: null }}
              />
              <button type="button" className="vr-endpos" onClick={() => setSel(turns.length - 1)}>End Position</button>
            </div>
          ) : (
            <div className="vr-board-ph">Bu hamle için pozisyon yok</div>
          )}
        </div>
      </div>
    </div>
  )
}
