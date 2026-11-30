import { useEffect, useRef, useState } from 'react'
import './GeometryAligner.css'

// geom_tool.py (localhost:8775) React portu: kare üstünde canvas + 7 sürüklenebilir
// tutamaç (SOL/BAR◄/BAR►/SAĞ/ÜST/ORTA/ALT) + perspektif/eğim. Çıktı geom_tool JSON şekli.

export type Handles = {
  leftX: number
  barLX: number
  barRX: number
  rightX: number
  topY: number
  ymidY: number
  botY: number
}
export type HandleKey = keyof Handles
export type Axis = 'x' | 'y'

export type Geometry = {
  cols_top: number[]
  cols_bot: number[]
  ymid: number
  top: number
  bot: number
  cell_w: number
  persp: number
  rot: number
  handles: Handles
  native: true
  frame_w: number
  frame_h: number
}

export const HANDLES: { key: HandleKey; axis: Axis; label: string }[] = [
  { key: 'leftX', axis: 'x', label: 'SOL' },
  { key: 'barLX', axis: 'x', label: 'BAR◄' },
  { key: 'barRX', axis: 'x', label: 'BAR►' },
  { key: 'rightX', axis: 'x', label: 'SAĞ' },
  { key: 'topY', axis: 'y', label: 'ÜST' },
  { key: 'ymidY', axis: 'y', label: 'ORTA' },
  { key: 'botY', axis: 'y', label: 'ALT' },
]

export const DEFAULT_HANDLES: Handles = {
  leftX: 195, barLX: 600, barRX: 685, rightX: 1110, topY: 50, ymidY: 360, botY: 670,
}

const DEFAULT_CELL_W = 0.9

const clamp = (v: number, lo: number, hi: number) => Math.max(lo, Math.min(hi, v))

// geom_tool cols(): 12 sütun merkezi; perspektif (yamuk) yalnız üst kenara, eğim ters kaydırma.
export function cols(h: Handles, persp: number, rot: number, top: boolean): number[] {
  const p = top ? persp : 0
  const t = (top ? -1 : 1) * rot
  const lx = h.leftX + p + t
  const bL = h.barLX + p * 0.4 + t
  const bR = h.barRX - p * 0.4 + t
  const rx = h.rightX - p + t
  const L: number[] = []
  const R: number[] = []
  for (let i = 0; i < 6; i++) {
    L.push(lx + (bL - lx) * (i + 0.5) / 6)
    R.push(bR + (rx - bR) * (i + 0.5) / 6)
  }
  return L.concat(R)
}

// Sürüklemeyi kare içine kelepçeleyip ilgili handle'ı günceller.
export function applyDrag(
  h: Handles, key: HandleKey, axis: Axis, fx: number, fy: number, frameW: number, frameH: number,
): Handles {
  const v = axis === 'x' ? clamp(fx, 14, frameW - 14) : clamp(fy, 14, frameH - 14)
  return { ...h, [key]: Math.round(v) }
}

export function computeGeometry(
  h: Handles, persp: number, rot: number, cellW: number, frameW: number, frameH: number,
): Geometry {
  return {
    cols_top: cols(h, persp, rot, true),
    cols_bot: cols(h, persp, rot, false),
    ymid: h.ymidY,
    top: h.topY,
    bot: h.botY,
    cell_w: cellW,
    persp,
    rot,
    handles: { ...h },
    native: true,
    frame_w: frameW,
    frame_h: frameH,
  }
}

function ptLabel(col: number, half: 'top' | 'bot'): number {
  if (half === 'top') return col < 6 ? 13 + col : 19 + (col - 6)
  return col < 6 ? 12 - col : 6 - (col - 6)
}

type Props = {
  frameUrl: string
  value?: Partial<Geometry> | null
  onChange: (g: Geometry) => void
}

export default function GeometryAligner({ frameUrl, value, onChange }: Props) {
  const [h, setH] = useState<Handles>({ ...DEFAULT_HANDLES, ...(value?.handles ?? {}) })
  const [persp, setPersp] = useState<number>(value?.persp ?? 0)
  const [rot, setRot] = useState<number>(value?.rot ?? 0)
  const [dim, setDim] = useState({ w: DEFAULT_HANDLES.rightX + 90, h: DEFAULT_HANDLES.botY + 50 })

  const canvasRef = useRef<HTMLCanvasElement>(null)
  const boxRef = useRef<HTMLDivElement>(null)
  const imgRef = useRef<HTMLImageElement | null>(null)
  const dragRef = useRef<{ key: HandleKey; axis: Axis } | null>(null)
  // onChange referansını sabit tut (deps'e koyup döngü kurmamak için).
  const cbRef = useRef(onChange)
  cbRef.current = onChange

  // Kareyi yükle -> boyutu doğal çözünürlüğe oturt.
  useEffect(() => {
    if (!frameUrl) return
    const im = new Image()
    im.onload = () => {
      imgRef.current = im
      setDim({ w: im.naturalWidth || dim.w, h: im.naturalHeight || dim.h })
    }
    im.src = frameUrl
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [frameUrl])

  // Değişiklik -> dışarı bildir.
  useEffect(() => {
    cbRef.current(computeGeometry(h, persp, rot, DEFAULT_CELL_W, dim.w, dim.h))
  }, [h, persp, rot, dim.w, dim.h])

  // Canvas çizimi: kare + eğik sütunlar + ymid/üst/alt çizgileri (tutamaçlar DOM'da).
  useEffect(() => {
    const cv = canvasRef.current
    if (!cv) return
    const ctx = cv.getContext('2d')
    if (!ctx) return
    ctx.clearRect(0, 0, cv.width, cv.height)
    if (imgRef.current) ctx.drawImage(imgRef.current, 0, 0, cv.width, cv.height)
    const CT = cols(h, persp, rot, true)
    const CB = cols(h, persp, rot, false)
    CT.forEach((cxt, i) => {
      const cxb = CB[i]
      ctx.strokeStyle = '#2ecc40'
      ctx.beginPath()
      ctx.moveTo(cxt, h.topY)
      ctx.lineTo(cxb, h.botY)
      ctx.stroke()
      ctx.fillStyle = '#fff'
      ctx.font = '13px monospace'
      ctx.fillText(String(ptLabel(i, 'top')), cxt - 7, h.topY - 4)
      ctx.fillText(String(ptLabel(i, 'bot')), cxb - 7, h.botY + 15)
    })
    ctx.strokeStyle = '#ff4136'
    ctx.beginPath(); ctx.moveTo(0, h.ymidY); ctx.lineTo(cv.width, h.ymidY); ctx.stroke()
    ctx.strokeStyle = '#0074d9'
    for (const y of [h.topY, h.botY]) {
      ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(cv.width, y); ctx.stroke()
    }
  }, [h, persp, rot, dim.w, dim.h])

  // Ekran (CSS) koordinatını kare koordinatına çevir.
  function toFrame(e: React.PointerEvent): { fx: number; fy: number } {
    const r = boxRef.current!.getBoundingClientRect()
    return {
      fx: (e.clientX - r.left) * dim.w / r.width,
      fy: (e.clientY - r.top) * dim.h / r.height,
    }
  }

  function onHandleDown(key: HandleKey, axis: Axis, e: React.PointerEvent) {
    e.preventDefault()
    dragRef.current = { key, axis }
    ;(e.target as Element).setPointerCapture?.(e.pointerId)
  }
  function onMove(e: React.PointerEvent) {
    const d = dragRef.current
    if (!d) return
    const { fx, fy } = toFrame(e)
    setH((prev) => applyDrag(prev, d.key, d.axis, fx, fy, dim.w, dim.h))
  }
  function onUp() {
    dragRef.current = null
  }

  const adj = (which: 'persp' | 'rot', d: number) =>
    which === 'persp' ? setPersp((v) => v + d) : setRot((v) => v + d)

  return (
    <div className="geom-aligner">
      <div className="geom-ctrls">
        <span className="geom-hint">Sarı tutamaçları üçgenlere oturt (her video ayrı).</span>
        <span className="geom-adj">
          <b>Perspektif</b>
          <button type="button" onClick={() => adj('persp', -3)}>−</button>
          <b>{persp}</b>
          <button type="button" onClick={() => adj('persp', 3)}>+</button>
        </span>
        <span className="geom-adj">
          <b>Eğim</b>
          <button type="button" onClick={() => adj('rot', -3)}>−</button>
          <b>{rot}</b>
          <button type="button" onClick={() => adj('rot', 3)}>+</button>
        </span>
      </div>
      <div
        ref={boxRef}
        className="geom-box"
        style={{ aspectRatio: `${dim.w} / ${dim.h}` }}
        onPointerMove={onMove}
        onPointerUp={onUp}
        onPointerCancel={onUp}
      >
        <canvas ref={canvasRef} width={dim.w} height={dim.h} className="geom-canvas" />
        {HANDLES.map(({ key, axis, label }) => (
          <button
            key={key}
            type="button"
            data-handle={key}
            className={`geom-handle geom-handle--${axis}`}
            style={
              axis === 'x'
                ? { left: `${(h[key] / dim.w) * 100}%`, top: `${(h.ymidY / dim.h) * 100}%` }
                : { left: `${(30 / dim.w) * 100}%`, top: `${(h[key] / dim.h) * 100}%` }
            }
            onPointerDown={(e) => onHandleDown(key, axis, e)}
          >
            {label}
          </button>
        ))}
      </div>
    </div>
  )
}
