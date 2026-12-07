'use client'

/** NUOVO (D50) — Console → Ricette modello: catalogo pubblicato, proposte dei locali da approvare, voci generiche e video. */
import { useEffect, useRef, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { dateTime } from '@/lib/num'
import { PageHead } from '@/components/AppShell'
import { DishPhoto, VideoBadge } from '@/components/RecipeTemplates'
import { Drawer, Empty, ErrorBox, Field, Icon, NumberInput, Skeleton, errorMessage, useToast } from '@/components/ui'

const STATUS: Record<string, [string, string]> = { published: ['Pubblicato', 'ok'], pending: ['Da approvare', 'warn'], hidden: ['Nascosto', ''], rejected: ['Rifiutato', 'err'] }

interface Row { id: string; title: string; course: string; segment: string; status: string; videoUrl: string | null; company: string | null; createdAt: string; photoAt: string | null }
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
  phases: Array<{ name: string; minutes: string; waiting: boolean; role: string | null; equipment: string | null; equipments?: Array<[string, string]> }>
  proposalNote: string | null
  reviewNote: string | null
  company: string | null
  photoAt: string | null
  photoSource: string | null
  candidate: boolean
  aiPhotos: boolean
}

const kindOf = (u: string | null) => (!u ? null : /youtu/i.test(u) ? 'youtube' : /instagram/i.test(u) ? 'instagram' : /tiktok/i.test(u) ? 'tiktok' : null)

export default function PlatformTemplatesPage() {
  const [status, setStatus] = useState('all')
  const [text, setText] = useState('')
  const [open, setOpen] = useState<string | null>(null)
  const q = useQuery({
    queryKey: ['platform-templates', status, text],
    queryFn: () =>
      api.get<{ data: Row[]; counts: Record<string, number>; courses: string[]; segments: Record<string, string>; aiPhotos: boolean; missingPhotos: string[] }>('/platform/recipe-templates', {
        status,
        q: text || undefined,
      }),
  })
  const toast = useToast()
  const [batch, setBatch] = useState<{ done: number; total: number; errors: number } | null>(null)
  const stop = useRef(false)
  const generateMissing = async () => {
    const ids = q.data?.missingPhotos ?? []
    stop.current = false
    let errors = 0
    setBatch({ done: 0, total: ids.length, errors: 0 })
    for (let i = 0; i < ids.length && !stop.current; i++) {
      try {
        await api.post(`/platform/recipe-templates/${ids[i]}/photo/generate`, { auto: true })
      } catch (e) {
        errors++
        const msg = errorMessage(e)
        if (/chiave|credito|configurata/i.test(msg)) {
          toast(msg, 'err')
          break
        }
      }
      setBatch({ done: i + 1, total: ids.length, errors })
    }
    setBatch(null)
    toast(errors ? `Foto generate, ${errors} non riuscite: riprova più tardi` : 'Foto generate')
    void q.refetch()
  }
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
      {q.data && q.data.missingPhotos.length ? (
        <div className="alert info" style={{ marginBottom: 12 }}>
          <Icon name="image" />
          <div className="grow">
            <strong>{q.data.missingPhotos.length} modelli pubblicati senza foto.</strong>{' '}
            {q.data.aiPhotos
              ? batch
                ? `Genero le foto con l’AI: ${batch.done} di ${batch.total}${batch.errors ? ` (${batch.errors} non riuscite)` : ''}… Puoi restare su questa pagina.`
                : 'Puoi generarle con l’AI tutte insieme (circa 20–60 secondi l’una) e poi cambiarle una per una.'
              : 'Caricale nella scheda di ogni modello. Per generarle con l’AI serve la chiave OPENAI_API_KEY nei segreti della pubblicazione.'}
          </div>
          {q.data.aiPhotos ? (
            batch ? (
              <button className="btn sm" onClick={() => (stop.current = true)}>
                Ferma
              </button>
            ) : (
              <button className="btn sm primary" onClick={() => void generateMissing()}>
                <Icon name="sparkles" /> Genera le foto mancanti
              </button>
            )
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
                <div style={{ width: 64, flex: '0 0 64px', borderRadius: 6, overflow: 'hidden' }}>
                  <DishPhoto src={r.photoAt ? `/api/recipe-templates/${r.id}/photo?v=${encodeURIComponent(r.photoAt)}` : null} alt={r.title} />
                </div>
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
      {open && q.data ? (
        <EditDrawer
          id={open}
          courses={q.data.courses}
          segments={q.data.segments}
          onClose={() => {
            setOpen(null)
            void q.refetch()
          }}
        />
      ) : null}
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
          <PhotoSection id={id} title={f.title} photoAt={f.photoAt} source={f.photoSource} candidate={f.candidate} ai={f.aiPhotos} onChanged={() => void d.refetch()} />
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
                  {p.equipments?.length ? ` · ${p.equipments.map((e) => e[0]).join(', ')}` : p.equipment ? ` · ${p.equipment}` : ''}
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

const SOURCE: Record<string, string> = { upload: 'caricata', ai: 'generata con l’AI', locale: 'del locale che l’ha proposta' }

function PhotoSection({ id, title, photoAt, source, candidate, ai, onChanged }: { id: string; title: string; photoAt: string | null; source: string | null; candidate: boolean; ai: boolean; onChanged: () => void }) {
  const toast = useToast()
  const input = useRef<HTMLInputElement>(null)
  const [rights, setRights] = useState(false)
  const [busy, setBusy] = useState<string | null>(null)
  const [stamp, setStamp] = useState(0)
  const run = async (what: string, fn: () => Promise<unknown>, ok: string) => {
    setBusy(what)
    try {
      await fn()
      toast(ok)
      setStamp(Date.now())
      onChanged()
    } catch (e) {
      toast(errorMessage(e), 'err')
    } finally {
      setBusy(null)
    }
  }
  const upload = (file: File) => {
    const fd = new FormData()
    fd.append('file', file)
    fd.append('rights', rights ? '1' : '0')
    void run('upload', () => api.upload(`/platform/recipe-templates/${id}/photo`, fd), 'Foto caricata')
  }
  return (
    <div className="card">
      <div className="card-head">
        <h2>Foto del piatto</h2>
        {photoAt && source ? <span className="small faint">{SOURCE[source] ?? source}</span> : null}
      </div>
      <div className="card-body stack">
        <div className="grid-2" style={{ gap: 10 }}>
          <div>
            <div className="small faint" style={{ marginBottom: 4 }}>
              Attuale
            </div>
            <div style={{ borderRadius: 8, overflow: 'hidden', border: '1px solid var(--border)' }}>
              <DishPhoto src={photoAt ? `/api/recipe-templates/${id}/photo?v=${encodeURIComponent(photoAt)}` : null} alt={title} />
            </div>
          </div>
          {candidate ? (
            <div>
              <div className="small faint" style={{ marginBottom: 4 }}>
                Generata con l’AI, da approvare
              </div>
              <div style={{ borderRadius: 8, overflow: 'hidden', border: '2px solid var(--accent)' }}>
                <DishPhoto src={`/api/recipe-templates/${id}/photo?candidate=1&v=${stamp}`} alt={`${title}, proposta`} />
              </div>
              <div className="row wrap" style={{ gap: 6, marginTop: 6 }}>
                <button className="btn sm primary" disabled={!!busy} onClick={() => void run('accept', () => api.post(`/platform/recipe-templates/${id}/photo/accept`), 'Foto in uso')}>
                  <Icon name="check" /> Usa questa
                </button>
                <button className="btn sm" disabled={!!busy} onClick={() => void run('gen', () => api.post(`/platform/recipe-templates/${id}/photo/generate`), 'Nuova foto generata')}>
                  <Icon name="refresh" /> {busy === 'gen' ? 'Genero…' : 'Rigenera'}
                </button>
                <button className="btn sm ghost" disabled={!!busy} onClick={() => void run('drop', () => api.del(`/platform/recipe-templates/${id}/photo?candidate=1`), 'Foto scartata')}>
                  Scarta
                </button>
              </div>
            </div>
          ) : null}
        </div>
        <input
          ref={input}
          type="file"
          accept="image/jpeg,image/png,image/webp"
          hidden
          onChange={(e) => {
            const f = e.target.files?.[0]
            if (f) upload(f)
            e.target.value = ''
          }}
        />
        <label className="checkbox small">
          <input type="checkbox" checked={rights} onChange={(e) => setRights(e.target.checked)} /> Ho i diritti per pubblicare la foto che carico (scattata da noi o con licenza d’uso commerciale)
        </label>
        <div className="row wrap" style={{ gap: 6 }}>
          <button className="btn sm" disabled={!!busy || !rights} onClick={() => input.current?.click()} title={rights ? undefined : 'Conferma prima di avere i diritti sulla foto'}>
            <Icon name="upload" /> {busy === 'upload' ? 'Carico…' : 'Carica foto'}
          </button>
          {ai && !candidate ? (
            <button className="btn sm" disabled={!!busy} onClick={() => void run('gen', () => api.post(`/platform/recipe-templates/${id}/photo/generate`), 'Foto generata: controllala e premi «Usa questa»')}>
              <Icon name="sparkles" /> {busy === 'gen' ? 'Genero… (fino a un minuto)' : 'Genera con AI'}
            </button>
          ) : null}
          {photoAt ? (
            <button className="btn sm ghost" disabled={!!busy} onClick={() => void run('del', () => api.del(`/platform/recipe-templates/${id}/photo`), 'Foto tolta')}>
              Togli la foto
            </button>
          ) : null}
        </div>
        <div className="small faint">JPG, PNG o WebP fino a 8 MB: la tagliamo in 4:3 e la riduciamo a 1200×900.{ai ? '' : ' Per «Genera con AI» serve la chiave OPENAI_API_KEY.'}</div>
      </div>
    </div>
  )
}
