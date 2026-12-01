import { useState } from 'react'
import { useT } from '../i18n'
import { Icon } from './Icon'
import { RawHtml } from './RawHtml'
import { Button } from '@/components/ui/button'

// Tek duyuru satiri. Turnuva (Tournaments) ve Lig (LeagueView) sayfalari PAYLASIR -> gorunum birebir ayni.
// Standart metinler (bracket/swiss/lig) 3000 karaktere dek uzun olabilir -> ~3 satira clamp'lenir,
// chevron ile ac/kapa (akordion). Kisa duyuru oldugu gibi. Admin: duzenle/sil.
export function AnnounceItem({ a, flash, admin, busy, onSave, onDelete }: {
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

// Duyuru penceresi (baslik + yalniz-yonetici yazma kutusu + liste). Turnuva ve Lig PAYLASIR.
// Hic duyuru yok VE admin degilse HIC cizilmez (null). Compose durumu (draft) parent'ta tutulur.
export function AnnounceBox({ announcements, isAdmin, busy, flashId, draft, onDraft, onSubmit, onSave, onDelete }: {
  announcements?: { id: number; message: string; at: string | null }[]
  isAdmin: boolean
  busy: boolean
  flashId: number | null
  draft: string
  onDraft: (v: string) => void
  onSubmit: () => void
  onSave: (annId: number, msg: string) => void
  onDelete: (annId: number) => void
}) {
  const { t } = useT()
  const hasAnn = !!announcements && announcements.length > 0
  if (!hasAnn && !isAdmin) return null
  return (
    <div className="tourn-announce">
      <h3>
        <Icon name="megaphone" size={16} /> {t('tourn.announcements')}
      </h3>
      {isAdmin && (
        <div className="tourn-announce-compose">
          <textarea
            className="tourn-announce-input"
            value={draft}
            onChange={(e) => onDraft(e.target.value)}
            placeholder={t('tourn.announcePlaceholder')}
            rows={2}
            maxLength={3000}
          />
          <Button variant="default" className="tourn-announce-send" disabled={busy || !draft.trim()}
            onClick={onSubmit}>
            <Icon name="paper-plane-right" size={16} /> {t('tourn.announceSend')}
          </Button>
        </div>
      )}
      {hasAnn && (
        <ul className="tourn-announce-list">
          {announcements!.map((a) => (
            <AnnounceItem key={a.id} a={a} flash={a.id === flashId}
              admin={isAdmin} busy={busy}
              onSave={onSave}
              onDelete={onDelete} />
          ))}
        </ul>
      )}
    </div>
  )
}
