'use client'

/** NUOVO (D50) — Console → Ricette modello: catalogo pubblicato, proposte dei locali da approvare, voci generiche e video. */
import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { dateTime } from '@/lib/num'
import { PageHead } from '@/components/AppShell'
import { VideoBadge } from '@/components/RecipeTemplates'
import { Drawer, Empty, ErrorBox, Field, Icon, NumberInput, Skeleton, errorMessage, useToast } from '@/components/ui'

const STATUS: Record<string, [string, string]> = { published: ['Pubblicato', 'ok'], pending: ['Da approvare', 'warn'], hidden: ['Nascosto', ''], rejected: ['Rifiutato', 'err'] }

interface Row { id: string; title: string; course: string; segment: string; status: string; videoUrl: string | null; company: string | null; createdAt: string }
interface Item { name: string; quantity: string | null; unit: string; category: string | null; optional: boolean; keywords: string[] }
interface Detail {
  id: string
  title: string
  course: string
  segment: string
  description: string | null
  portions: string
  videoUrl: string | null
  status: string
  items: Item[]
  phases: Array<{ name: string; minutes: string; waiting: boolean; role: string | null; equipment: string | null }>
  proposalNote: string | null
  reviewNote: string | null
  company: string | null
}

const kindOf = (u: string | null) => (!u ? null : /youtu/i.test(u) ? 'youtube' : /instagram/i.test(u) ? 'instagram' : /tiktok/i.test(u) ? 'tiktok' : null)

export default function PlatformTemplatesPage() {
  const [status, setStatus] = useState('all')
  const [text, setText] = useState('')
  const [open, setOpen] = useState<string | null>(null)
  const q = useQuery({
    queryKey: ['platform-templates', status, text],
    queryFn: () => api.get<{ data: Row[]; counts: Record<string, number>; courses: string[]; segments: Record<string, string> }>('/platform/recipe-templates', { status, q: text || undefined }),
  })
  const pending = Number(q.data?.counts.pending ?? 0)
  return (
    <>
      <PageHead title="Ricette modello" sub="Il catalogo che vedono tutti i locali. Le ricette proposte dai clienti arrivano qui: rendi generici i nomi dei prodotti, aggiungi il video e pubblicale." />
      {pending ? (
        <div className="alert warn" style={{ marginBottom: 12 }}>
          <Icon name="alert" />
          <div className="grow">
            <strong>{pending === 1 ? '1 ricetta proposta' : `${pending} ricette proposte`}</strong> dai locali da approvare.
          </div>
          {status !== 'pending' ? (
            <button className="btn sm" onClick={() => setStatus('pending')}>
              Mostra
            </button>
          ) : null}
        </div>
      ) : null}
      <div className="card card-pad row wrap" style={{ gap: 10, marginBottom: 12 }}>
        <input className="input" style={{ maxWidth: 280 }} placeholder="Cerca per titolo" value={text} onChange={(e) => setText(e.target.value)} aria-label="Cerca" />
        <select className="input" style={{ width: 'auto' }} value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Stato">
          <option value="all">Tutti</option>
          {Object.entries(STATUS).map(([k, [l]]) => (
            <option key={k} value={k}>
              {l} ({q.data?.counts[k] ?? 0})
            </option>
          ))}
        </select>
      </div>
      {q.isLoading ? (
        <Skeleton rows={8} />
      ) : q.error ? (
        <ErrorBox error={q.error} retry={() => void q.refetch()} />
      ) : !q.data?.data.length ? (
        <div className="card card-pad">
          <Empty title="Nessun modello">Cambia il filtro.</Empty>
        </div>
      ) : (
        <div className="card">
          <div className="mlist">
            {q.data.data.map((r) => (
              <button key={r.id} type="button" className="mlist-row" onClick={() => setOpen(r.id)}>
                <div className="mlist-main">
                  <div>{r.title}</div>
                  <div className="small faint">
                    {r.course} · {q.data.segments[r.segment] ?? r.segment}
                    {r.company ? ` · proposta da ${r.company} il ${dateTime(r.createdAt)}` : ''}
                  </div>
                </div>
                <div className="row" style={{ gap: 6 }}>
                  <VideoBadge kind={kindOf(r.videoUrl)} />
                  <span className={`badge ${STATUS[r.status]?.[1] ?? ''}`}>{STATUS[r.status]?.[0] ?? r.status}</span>
                </div>
              </button>
            ))}
          </div>
        </div>
      )}
      {open && q.data ? <EditDrawer id={open} courses={q.data.courses} segments={q.data.segments} onClose={() => setOpen(null)} /> : null}
    </>
  )
}

function EditDrawer({ id, courses, segments, onClose }: { id: string; courses: string[]; segments: Record<string, string>; onClose: () => void }) {
  const qc = useQueryClient()
  const toast = useToast()
  const d = useQuery({ queryKey: ['platform-template', id], queryFn: () => api.get<Detail>(`/platform/recipe-templates/${id}`) })
  const [f, setF] = useState<Detail | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  useEffect(() => {
    if (d.data) setF(d.data)
  }, [d.data])
  const set = (patch: Partial<Detail>) => setF((x) => (x ? { ...x, ...patch } : x))
  const setItem = (n: number, patch: Partial<Item>) => setF((x) => (x ? { ...x, items: x.items.map((i, j) => (j === n ? { ...i, ...patch } : i)) } : x))
  const save = async (status?: string) => {
    if (!f) return
    setBusy(true)
    setError('')
    try {
      await api.put(`/platform/recipe-templates/${id}`, {
        title: f.title,
        course: f.course,
        segment: f.segment,
        description: f.description || null,
        portions: f.portions,
        videoUrl: f.videoUrl || null,
        status: status ?? f.status,
        reviewNote: f.reviewNote || null,
        items: f.items.map((i) => ({ ...i, category: i.category || null, keywords: i.keywords.filter(Boolean) })),
      })
      toast(status === 'published' ? 'Modello pubblicato' : status === 'rejected' ? 'Proposta rifiutata' : 'Modello salvato')
      void qc.invalidateQueries({ queryKey: ['platform-templates'] })
      onClose()
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Drawer
      title={f?.title ?? 'Modello'}
      onClose={onClose}
      footer={
        f ? (
          <>
            {f.status === 'pending' ? (
              <>
                <button className="btn" disabled={busy} onClick={() => void save('rejected')}>
                  Rifiuta
                </button>
                <button className="btn primary" disabled={busy} onClick={() => void save('published')}>
                  <Icon name="check" /> Approva e pubblica
                </button>
              </>
            ) : (
              <>
                <select className="input" style={{ width: 'auto' }} value={f.status} onChange={(e) => set({ status: e.target.value })} aria-label="Stato">
                  {Object.entries(STATUS).map(([k, [l]]) => (
                    <option key={k} value={k}>
                      {l}
                    </option>
                  ))}
                </select>
                <button className="btn primary" disabled={busy} onClick={() => void save()}>
                  Salva
                </button>
              </>
            )}
          </>
        ) : null
      }
    >
      {!f ? (
        <Skeleton rows={6} />
      ) : (
        <div className="stack">
          {f.company ? (
            <div className="alert info">
              <Icon name="alert" />
              <div>
                Proposta da <strong>{f.company}</strong>
                {f.proposalNote ? <>: «{f.proposalNote}»</> : null}. Prima di pubblicare rendi generici i nomi dei prodotti (es. «MOZZ.FDL.BOC.125G» → «Mozzarella fior di latte») e togli marchi o
                riferimenti al locale.
              </div>
            </div>
          ) : null}
          <Field label="Titolo" required>
            <input className="input" value={f.title} onChange={(e) => set({ title: e.target.value })} />
          </Field>
          <div className="grid-3">
            <Field label="Portata">
              <select className="input" value={f.course} onChange={(e) => set({ course: e.target.value })}>
                {courses.map((c) => (
                  <option key={c}>{c}</option>
                ))}
              </select>
            </Field>
            <Field label="Tipo di locale">
              <select className="input" value={f.segment} onChange={(e) => set({ segment: e.target.value })}>
                {Object.entries(segments).map(([k, v]) => (
                  <option key={k} value={k}>
                    {v}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Porzioni">
              <NumberInput value={f.portions} onChange={(v) => set({ portions: v ?? '' })} ariaLabel="Porzioni" />
            </Field>
          </div>
          <Field label="Descrizione">
            <textarea className="input" rows={2} value={f.description ?? ''} onChange={(e) => set({ description: e.target.value })} />
          </Field>
          <Field label="Video" hint="Link a YouTube, a un reel di Instagram o a TikTok">
            <input className="input" value={f.videoUrl ?? ''} onChange={(e) => set({ videoUrl: e.target.value })} placeholder="https://www.youtube.com/watch?v=…" inputMode="url" />
          </Field>
          <div>
            <div className="small faint" style={{ marginBottom: 6 }}>
              Voci (nomi generici, come li cercherebbe un ristoratore; le parole chiave aiutano a trovare i prodotti dei locali, es. «mozz, fior di latte»)
            </div>
            <div className="card">
              {f.items.map((i, n) => (
                <div key={n} className="stack" style={{ gap: 6, padding: 10, borderTop: n ? '1px solid var(--border)' : undefined }}>
                  <div className="row" style={{ gap: 6 }}>
                    <input className="input grow" value={i.name} onChange={(e) => setItem(n, { name: e.target.value })} aria-label="Nome della voce" />
                    <div style={{ width: 110 }}>
                      <NumberInput value={i.quantity} onChange={(v) => setItem(n, { quantity: v })} ariaLabel="Quantità" />
                    </div>
                    <select className="input" style={{ width: 70 }} value={i.unit} onChange={(e) => setItem(n, { unit: e.target.value })} aria-label="Unità">
                      {['g', 'ml', 'pz', 'kg', 'l', 'cl'].map((u) => (
                        <option key={u}>{u}</option>
                      ))}
                    </select>
                    <button className="btn sm ghost" onClick={() => set({ items: f.items.filter((_, j) => j !== n) })} aria-label="Togli la voce">
                      <Icon name="trash" />
                    </button>
                  </div>
                  <div className="row wrap" style={{ gap: 6 }}>
                    <input className="input" style={{ flex: '1 1 140px' }} value={i.category ?? ''} onChange={(e) => setItem(n, { category: e.target.value })} placeholder="Categoria" aria-label="Categoria" />
                    <input
                      className="input"
                      style={{ flex: '2 1 200px' }}
                      value={i.keywords.join(', ')}
                      onChange={(e) => setItem(n, { keywords: e.target.value.split(',').map((k) => k.trim()) })}
                      placeholder="Parole chiave, separate da virgole"
                      aria-label="Parole chiave"
                    />
                    <label className="checkbox small">
                      <input type="checkbox" checked={i.optional} onChange={(e) => setItem(n, { optional: e.target.checked })} /> facoltativa
                    </label>
                  </div>
                </div>
              ))}
            </div>
            <button className="btn sm" style={{ marginTop: 8 }} onClick={() => set({ items: [...f.items, { name: '', quantity: null, unit: 'g', category: null, optional: false, keywords: [] }] })}>
              <Icon name="plus" /> Aggiungi voce
            </button>
          </div>
          <div>
            <div className="small faint" style={{ marginBottom: 6 }}>
              Fasi (dalla ricetta)
            </div>
            <div className="small">
              {f.phases.map((p, n) => (
                <div key={n}>
                  {n + 1}. {p.name} · {p.minutes} min{p.waiting ? ' · attesa' : ''}
                  {p.role ? ` · ${p.role}` : ''}
                  {p.equipment ? ` · ${p.equipment}` : ''}
                </div>
              ))}
            </div>
          </div>
          <Field label="Nota per il locale (facoltativa)" hint="Visibile al locale che ha proposto la ricetta, es. il motivo del rifiuto">
            <input className="input" value={f.reviewNote ?? ''} onChange={(e) => set({ reviewNote: e.target.value })} />
          </Field>
          {error ? <div className="alert err">{error}</div> : null}
        </div>
      )}
    </Drawer>
  )
}
