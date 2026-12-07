'use client'

/** NUOVO (D50) — Ricette modello: voci da sostituire nella ricetta, proposta al catalogo, icona del video. */
import { useState } from 'react'
import { api } from '@/lib/api'
import { euro, num } from '@/lib/num'
import { AsyncPicker, type PickerOption } from '@/components/AsyncPicker'
import { Drawer, Field, Icon, errorMessage, useToast } from '@/components/ui'

export interface TemplateSlot {
  id: string
  name: string
  category: string | null
  quantity: string
  unit: string
  optional: boolean
  suggestion: { id: string; name: string } | null
}

export const VIDEO_LABEL: Record<string, string> = { youtube: 'YouTube', instagram: 'Instagram', tiktok: 'TikTok' }

export function VideoBadge({ kind }: { kind: string | null }) {
  if (!kind) return null
  return (
    <span className="badge" title={`Video su ${VIDEO_LABEL[kind] ?? kind}`}>
      <Icon name="play" /> {VIDEO_LABEL[kind] ?? 'Video'}
    </span>
  )
}

export const productOptions = async (q: string, signal?: AbortSignal): Promise<PickerOption[]> => {
  const r = await api.get<{ data: Array<{ id: string; name: string; supplier: string | null; category: string | null; price: { unitPrice: string | null; baseUnit: string; status: string } | null }> }>(
    '/ingredients',
    { q, pageSize: 20, sort: 'picker' },
    signal,
  )
  return r.data.map((i) => ({
    id: i.id,
    label: i.name,
    sub: [i.category, i.supplier].filter(Boolean).join(' · '),
    right: i.price && i.price.status !== 'missing' ? `${euro(i.price.unitPrice, 2)}/${i.price.baseUnit}` : undefined,
  }))
}

/** Riquadro in cima alla scheda ricetta: le voci del modello da sostituire con i prodotti del locale. */
export function TemplateSlotsCard({ slots, canEdit, onChanged }: { slots: TemplateSlot[]; canEdit: boolean; onChanged: () => void }) {
  const toast = useToast()
  const [busy, setBusy] = useState<string | null>(null)
  const [picking, setPicking] = useState<string | null>(null)
  if (!slots.length) return null
  const required = slots.filter((s) => !s.optional).length
  const resolve = async (s: TemplateSlot, ingredientId: string | null, label?: string) => {
    setBusy(s.id)
    try {
      const r = await api.post<{ left: number }>(`/recipe-templates/slots/${s.id}`, { ingredientId })
      toast(ingredientId ? `«${s.name}» sostituita con ${label}` : `«${s.name}» tolta dalla ricetta`)
      if (r.left === 0 && !s.optional) toast('Tutte le voci sono sostituite: ora puoi attivare la ricetta')
      setPicking(null)
      onChanged()
    } catch (e) {
      toast(errorMessage(e), 'err')
    } finally {
      setBusy(null)
    }
  }
  return (
    <div className="card">
      <div className={`alert ${required ? 'warn' : 'info'}`} style={{ borderRadius: 0, margin: 0 }}>
        <Icon name="alert" />
        {required ? (
          <div>
            <strong>{required === 1 ? '1 voce del modello da sostituire' : `${required} voci del modello da sostituire`}</strong> con i tuoi prodotti: finché restano, la ricetta resta in bozza e il costo non è completo. La scelta viene ricordata per i prossimi modelli.
          </div>
        ) : (
          <div>
            <strong>Voci facoltative del modello</strong>: puoi abbinarle a un tuo prodotto o toglierle. La ricetta si può già attivare.
          </div>
        )}
      </div>
      <div className="mlist">
        {slots.map((s) => (
          <div key={s.id}>
            <div className="mlist-row" style={{ flexWrap: 'wrap' }}>
              <div className="mlist-main" style={{ minWidth: 160 }}>
                <div>{s.name}</div>
                <div className="small faint">
                  {num(s.quantity)} {s.unit}
                  {s.category ? ` · ${s.category}` : ''}
                  {s.optional ? ' · facoltativa' : ''}
                </div>
              </div>
              {canEdit ? (
                <div className="row wrap" style={{ gap: 6, justifyContent: 'flex-end' }}>
                  {s.suggestion ? (
                    <button className="btn sm primary" disabled={busy === s.id} onClick={() => void resolve(s, s.suggestion!.id, s.suggestion!.name)} title="Usa il prodotto proposto">
                      <Icon name="check" /> {s.suggestion.name}
                    </button>
                  ) : null}
                  <button className="btn sm" disabled={busy === s.id} onClick={() => setPicking(picking === s.id ? null : s.id)}>
                    {s.suggestion ? 'Un altro' : 'Scegli il prodotto'}
                  </button>
                  <button className="btn sm ghost" disabled={busy === s.id} onClick={() => void resolve(s, null)} title="Togli la voce dalla ricetta">
                    Togli
                  </button>
                </div>
              ) : null}
            </div>
            {picking === s.id ? (
              <div style={{ padding: '0 14px 12px' }}>
                <AsyncPicker
                  queryKey="tpl-products"
                  fetchOptions={productOptions}
                  value={null}
                  onSelect={(o) => void resolve(s, o.id, o.label)}
                  placeholder={`Cerca il tuo prodotto per «${s.name}»…`}
                  ariaLabel={`Prodotto per ${s.name}`}
                  autoFocus
                />
              </div>
            ) : null}
          </div>
        ))}
      </div>
    </div>
  )
}

/** «Proponi al catalogo»: la ricetta del locale diventa un modello in attesa di approvazione. */
export function ProposeDrawer({ recipeId, title, onClose, onDone }: { recipeId: string; title: string; onClose: () => void; onDone: () => void }) {
  const toast = useToast()
  const [note, setNote] = useState('')
  const [video, setVideo] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const send = async () => {
    setBusy(true)
    setError('')
    try {
      await api.post('/recipe-templates/propose', { recipeId, note: note || null, videoUrl: video || null })
      toast('Proposta inviata: la vedrai nel catalogo quando sarà approvata')
      onDone()
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Drawer
      title="Proponi al catalogo"
      onClose={onClose}
      footer={
        <>
          <button className="btn" onClick={onClose}>
            Annulla
          </button>
          <button className="btn primary" disabled={busy} onClick={() => void send()}>
            {busy ? 'Invio…' : 'Invia la proposta'}
          </button>
        </>
      }
    >
      <div className="stack">
        <p className="small muted" style={{ margin: 0 }}>
          «{title}» diventerà una ricetta modello per tutti i locali di Ricetta Quadra, dopo l’approvazione. Gli altri vedranno solo il nome degli ingredienti, le quantità, le fasi e i tempi:{' '}
          <strong>mai i tuoi prezzi, i fornitori o i nomi delle persone</strong>. I nomi dei prodotti verranno resi generici prima della pubblicazione.
        </p>
        <Field label="Video (facoltativo)" hint="Link a YouTube, a un reel di Instagram o a TikTok">
          <input className="input" value={video} onChange={(e) => setVideo(e.target.value)} placeholder="https://www.youtube.com/watch?v=…" inputMode="url" />
        </Field>
        <Field label="Nota per chi approva (facoltativa)">
          <textarea className="input" rows={3} value={note} onChange={(e) => setNote(e.target.value)} placeholder="es. la nostra specialità, funziona anche per 20 porzioni" />
        </Field>
        {error ? <div className="alert err">{error}</div> : null}
      </div>
    </Drawer>
  )
}
