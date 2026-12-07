'use client'

/** NUOVO (D50) — Catalogo delle ricette modello, ordinato per quanti ingredienti il locale ha già. */
import Link from 'next/link'
import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { minutes } from '@/lib/num'
import { PageHead } from '@/components/AppShell'
import { VideoBadge } from '@/components/RecipeTemplates'
import { Empty, ErrorBox, Icon, Skeleton, useDebounced } from '@/components/ui'

interface Tpl {
  id: string
  title: string
  course: string
  segment: string
  description: string | null
  portions: string
  videoKind: string | null
  phases: number
  minutes: string
  have: number
  needed: number
  community: boolean
}

export default function TemplatesPage() {
  const [text, setText] = useState('')
  const [course, setCourse] = useState('')
  const [segment, setSegment] = useState('')
  const [sort, setSort] = useState<'coverage' | 'name'>('coverage')
  const q = useDebounced(text, 250)
  const list = useQuery({
    queryKey: ['recipe-templates', q, course, segment, sort],
    queryFn: () => api.get<{ data: Tpl[]; courses: string[]; segments: Record<string, string> }>('/recipe-templates', { q, course: course || undefined, segment: segment || undefined, sort }),
  })
  return (
    <>
      <PageHead
        title="Ricette modello"
        sub="Ricette pronte da completare con i tuoi prodotti: fasi, tempi e grammature consigliate. Prima trovi quelle per cui hai già gli ingredienti."
        actions={
          <Link className="btn" href="/ricette">
            ← Le tue ricette
          </Link>
        }
      />
      <div className="card card-pad row wrap" style={{ gap: 10, marginBottom: 14 }}>
        <input className="input" style={{ flex: '1 1 200px', maxWidth: 320 }} placeholder="Cerca un piatto o un ingrediente" value={text} onChange={(e) => setText(e.target.value)} aria-label="Cerca" />
        <select className="input" style={{ width: 'auto' }} value={segment} onChange={(e) => setSegment(e.target.value)} aria-label="Tipo di locale">
          <option value="">Tutti i locali</option>
          {Object.entries(list.data?.segments ?? {}).map(([k, v]) => (
            <option key={k} value={k}>
              {v}
            </option>
          ))}
        </select>
        <select className="input" style={{ width: 'auto' }} value={course} onChange={(e) => setCourse(e.target.value)} aria-label="Portata">
          <option value="">Tutte le portate</option>
          {(list.data?.courses ?? []).map((c) => (
            <option key={c} value={c}>
              {c}
            </option>
          ))}
        </select>
        <select className="input" style={{ width: 'auto' }} value={sort} onChange={(e) => setSort(e.target.value as 'coverage' | 'name')} aria-label="Ordine">
          <option value="coverage">Prima quelle che puoi fare</option>
          <option value="name">Per nome</option>
        </select>
      </div>
      {list.isLoading ? (
        <Skeleton rows={6} />
      ) : list.error ? (
        <ErrorBox error={list.error} retry={() => void list.refetch()} />
      ) : !list.data?.data.length ? (
        <div className="card card-pad">
          <Empty title="Nessun modello trovato">Cambia la ricerca o i filtri.</Empty>
        </div>
      ) : (
        <div className="tpl-grid">
          {list.data.data.map((t) => {
            const pct = t.needed ? Math.round((t.have / t.needed) * 100) : 0
            const ready = t.needed > 0 && t.have === t.needed
            return (
              <Link key={t.id} href={`/ricette/modelli/${t.id}`} className="card card-pad tpl-card">
                <div className="row" style={{ justifyContent: 'space-between', gap: 8, alignItems: 'flex-start' }}>
                  <strong>{t.title}</strong>
                  <VideoBadge kind={t.videoKind} />
                </div>
                <div className="small faint">
                  {t.course} · {t.phases} fasi · {minutes(t.minutes)}
                  {t.community ? ' · da un locale' : ''}
                </div>
                <div className="small" style={{ marginTop: 8 }}>
                  Hai {t.have} ingredienti su {t.needed}
                </div>
                <div className="tpl-bar" aria-hidden="true">
                  <i style={{ width: `${pct}%` }} />
                </div>
                <span className={`badge ${ready ? 'ok' : 'warn'}`} style={{ marginTop: 8, alignSelf: 'flex-start' }}>
                  {ready ? 'Pronta da usare' : `Mancano ${t.needed - t.have}`}
                </span>
              </Link>
            )
          })}
        </div>
      )}
    </>
  )
}
