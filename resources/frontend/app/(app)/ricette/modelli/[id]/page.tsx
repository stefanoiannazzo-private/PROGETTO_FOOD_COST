'use client'

/** NUOVO (D50) — Scheda del modello: porzioni, video, ingredienti consigliati con il prodotto del locale proposto, fasi. */
import Link from 'next/link'
import { useParams, useRouter } from 'next/navigation'
import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { useCan } from '@/lib/session'
import { minutes, num } from '@/lib/num'
import { PageHead } from '@/components/AppShell'
import { VIDEO_LABEL } from '@/components/RecipeTemplates'
import { ErrorBox, Icon, NumberInput, Skeleton, errorMessage, useToast } from '@/components/ui'

interface Detail {
  id: string
  title: string
  course: string
  description: string | null
  portions: string
  basePortions: string
  videoUrl: string | null
  videoKind: string | null
  community: boolean
  items: Array<{ key: string; name: string; category: string | null; quantity: string; unit: string; optional: boolean; match: { id: string; name: string } | null }>
  phases: Array<{ name: string; minutes: string; waiting: boolean; description: string | null; role: string | null; equipment: string | null }>
}

/** Anteprima del video: YouTube si incorpora, Instagram e TikTok si aprono in una nuova scheda. */
function Video({ url, kind }: { url: string; kind: string | null }) {
  const yt = kind === 'youtube' ? (url.match(/(?:v=|youtu\.be\/|shorts\/|embed\/)([\w-]{6,})/)?.[1] ?? null) : null
  if (yt) {
    return (
      <div style={{ position: 'relative', paddingTop: '56.25%', borderRadius: 10, overflow: 'hidden', background: 'var(--border)' }}>
        <iframe
          src={`https://www.youtube-nocookie.com/embed/${yt}`}
          title="Video della ricetta"
          allow="encrypted-media; picture-in-picture"
          allowFullScreen
          style={{ position: 'absolute', inset: 0, width: '100%', height: '100%', border: 0 }}
        />
      </div>
    )
  }
  return (
    <a className="btn" href={url} target="_blank" rel="noopener noreferrer">
      <Icon name="play" /> Guarda il video su {VIDEO_LABEL[kind ?? ''] ?? 'internet'}
    </a>
  )
}

export default function TemplateDetailPage() {
  const { id } = useParams<{ id: string }>()
  const router = useRouter()
  const can = useCan()
  const toast = useToast()
  const [portions, setPortions] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const q = useQuery({
    queryKey: ['recipe-templates', id, portions],
    queryFn: () => api.get<Detail>(`/recipe-templates/${id}`, portions && Number(portions) > 0 ? { portions } : {}),
    placeholderData: keepPreviousData,
  })
  if (q.error) return <ErrorBox error={q.error} retry={() => void q.refetch()} />
  if (!q.data) return <Skeleton rows={8} />
  const t = q.data
  const missing = t.items.filter((i) => !i.match && !i.optional).length
  const use = async () => {
    setBusy(true)
    try {
      const r = await api.post<{ id: string; slots: number }>(`/recipe-templates/${id}/use`, portions && Number(portions) > 0 ? { portions } : {})
      toast(r.slots ? `Ricetta creata in bozza: ${r.slots === 1 ? 'resta 1 voce' : `restano ${r.slots} voci`} da sostituire con i tuoi prodotti` : 'Ricetta creata in bozza con i tuoi prodotti')
      router.push(`/ricette/${r.id}`)
    } catch (e) {
      toast(errorMessage(e), 'err')
    } finally {
      setBusy(false)
    }
  }
  return (
    <>
      <PageHead
        title={t.title}
        sub={
          <span className="row wrap">
            <span className="badge">{t.course}</span>
            {t.community ? <span className="badge info">proposta da un locale</span> : null}
            <span className="faint small">modello per {num(t.basePortions)} porzioni</span>
          </span>
        }
        actions={
          <Link className="btn" href="/ricette/modelli">
            ← Catalogo
          </Link>
        }
      />
      <div className="stack loose">
        {t.description ? <p className="muted" style={{ margin: 0 }}>{t.description}</p> : null}
        <div className="card card-pad row wrap" style={{ gap: 12, alignItems: 'flex-end' }}>
          <div style={{ width: 160 }}>
            <label className="small faint" htmlFor="tpl-portions">
              Porzioni
            </label>
            <NumberInput value={portions ?? t.basePortions} onChange={setPortions} ariaLabel="Porzioni" />
          </div>
          <div className="grow small muted">
            {missing ? `Ti mancano ${missing} ingredienti: nella ricetta restano da scegliere tra i tuoi prodotti.` : 'Hai tutti gli ingredienti: la ricetta nasce già completa, da controllare.'}
          </div>
          {can('recipes.manage') ? (
            <button className="btn primary" disabled={busy} onClick={() => void use()}>
              <Icon name="plus" /> {busy ? 'Creo…' : 'Usa questo modello'}
            </button>
          ) : null}
        </div>
        {t.videoUrl ? <Video url={t.videoUrl} kind={t.videoKind} /> : null}
        <div className="tpl-two">
          <div className="card">
            <div className="card-head">
              <h2>Ingredienti consigliati</h2>
            </div>
            <div className="mlist">
              {t.items.map((i) => (
                <div key={i.key} className="mlist-row">
                  <div className="mlist-main">
                    <div>
                      {i.name}
                      {i.optional ? <span className="faint small"> · facoltativo</span> : null}
                    </div>
                    <div className="small faint">{i.match ? `il tuo: ${i.match.name}` : 'non trovato tra i tuoi prodotti'}</div>
                  </div>
                  <div className="mlist-num">
                    <strong>
                      {num(i.quantity)} {i.unit}
                    </strong>
                    {i.match ? <span className="badge ok">ce l’hai</span> : <span className="badge warn">da scegliere</span>}
                  </div>
                </div>
              ))}
            </div>
          </div>
          <div className="card">
            <div className="card-head">
              <h2>Fasi</h2>
            </div>
            <div className="mlist">
              {t.phases.map((p, n) => (
                <div key={n} className="mlist-row" style={{ alignItems: 'flex-start' }}>
                  <div className="mlist-main">
                    <div>
                      {n + 1}. {p.name}
                    </div>
                    <div className="small faint">{[p.waiting ? 'attesa' : p.role, p.equipment].filter(Boolean).join(' · ')}</div>
                    {p.description ? <div className="small muted">{p.description}</div> : null}
                  </div>
                  <div className="mlist-num">
                    <strong>{minutes(p.minutes)}</strong>
                  </div>
                </div>
              ))}
            </div>
          </div>
        </div>
        <p className="small faint" style={{ margin: 0 }}>
          I prodotti proposti vengono dai nomi dei tuoi prodotti: nella ricetta in bozza puoi cambiarli. Tempi e grammature sono consigliati: adattali al tuo modo di lavorare.
        </p>
      </div>
    </>
  )
}
