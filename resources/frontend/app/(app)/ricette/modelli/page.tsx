'use client'

/** NUOVO (D50/D51) — Catalogo delle ricette modello in stile rivista: foto grande, titolo, descrizione, porzioni, tempo, difficoltà. */
import Link from 'next/link'
import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { minutes, num } from '@/lib/num'
import { PageHead } from '@/components/AppShell'
import { DishPhoto } from '@/components/RecipeTemplates'
import { Empty, ErrorBox, Icon, Skeleton, useDebounced } from '@/components/ui'

export interface Tpl {
  id: string
  title: string
  course: string
  segment: string
  description: string | null
  portions: string
  videoKind: string | null
  phases: number
  minutes: string
  workMinutes: string
  difficulty: string
  have: number
  needed: number
  community: boolean
  photoAt: string | null
}

type Quick = 'ready' | 'quick' | 'video'
const QUICK: Array<[Quick, string]> = [
  ['ready', 'Pronte da usare'],
  ['quick', 'Facili e veloci'],
  ['video', 'Con video'],
]

export function coverageLabel(t: { have: number; needed: number }) {
  const miss = t.needed - t.have
  return miss <= 0 ? 'Hai tutto' : miss === 1 ? 'Manca 1' : `Mancano ${miss}`
}

export default function TemplatesPage() {
  const [text, setText] = useState('')
  const [course, setCourse] = useState('')
  const [segment, setSegment] = useState('')
  const [sort, setSort] = useState<'coverage' | 'name'>('coverage')
  const [quick, setQuick] = useState<Quick[]>([])
  const [filters, setFilters] = useState(false)
  const q = useDebounced(text, 250)
  const list = useQuery({
    queryKey: ['recipe-templates', q, course, segment, sort],
    queryFn: () => api.get<{ data: Tpl[]; courses: string[]; segments: Record<string, string> }>('/recipe-templates', { q, course: course || undefined, segment: segment || undefined, sort }),
  })
  const toggle = (k: Quick) => setQuick((x) => (x.includes(k) ? x.filter((y) => y !== k) : [...x, k]))
  const shown = (list.data?.data ?? []).filter(
    (t) =>
      (!quick.includes('ready') || t.have >= t.needed) &&
      (!quick.includes('quick') || (t.difficulty === 'Facile' && Number(t.minutes) <= 45)) &&
      (!quick.includes('video') || !!t.videoKind),
  )
  const active = (segment ? 1 : 0) + (sort !== 'coverage' ? 1 : 0)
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
      <div className="stack" style={{ gap: 10, marginBottom: 16 }}>
        <div className="row wrap" style={{ gap: 8 }}>
          <input className="input" style={{ flex: '1 1 220px', maxWidth: 360 }} placeholder="Cerca un piatto o un ingrediente" value={text} onChange={(e) => setText(e.target.value)} aria-label="Cerca" />
          <button className={`pill${active ? ' on' : ''}`} onClick={() => setFilters(!filters)} aria-expanded={filters}>
            <Icon name="filter" /> Filtri{active ? ` (${active})` : ''}
          </button>
        </div>
        <div className="pill-row" role="group" aria-label="Portata">
          <button className={`pill${course === '' ? ' on' : ''}`} onClick={() => setCourse('')}>
            Tutte
          </button>
          {(list.data?.courses ?? []).map((c) => (
            <button key={c} className={`pill${course === c ? ' on' : ''}`} onClick={() => setCourse(course === c ? '' : c)}>
              {c}
            </button>
          ))}
        </div>
        <div className="pill-row" role="group" aria-label="Filtri rapidi">
          {QUICK.map(([k, l]) => (
            <button key={k} className={`pill soft${quick.includes(k) ? ' on' : ''}`} onClick={() => toggle(k)} aria-pressed={quick.includes(k)}>
              {quick.includes(k) ? <Icon name="check" /> : null} {l}
            </button>
          ))}
        </div>
        {filters ? (
          <div className="card card-pad row wrap" style={{ gap: 10 }}>
            <select className="input" style={{ width: 'auto' }} value={segment} onChange={(e) => setSegment(e.target.value)} aria-label="Tipo di locale">
              <option value="">Tutti i locali</option>
              {Object.entries(list.data?.segments ?? {}).map(([k, v]) => (
                <option key={k} value={k}>
                  {v}
                </option>
              ))}
            </select>
            <select className="input" style={{ width: 'auto' }} value={sort} onChange={(e) => setSort(e.target.value as 'coverage' | 'name')} aria-label="Ordine">
              <option value="coverage">Prima quelle che puoi fare</option>
              <option value="name">Per nome</option>
            </select>
          </div>
        ) : null}
      </div>
      {list.isLoading ? (
        <Skeleton rows={6} />
      ) : list.error ? (
        <ErrorBox error={list.error} retry={() => void list.refetch()} />
      ) : !shown.length ? (
        <div className="card card-pad">
          <Empty title="Nessun modello trovato">Cambia la ricerca o togli qualche filtro.</Empty>
        </div>
      ) : (
        <div className="mag-grid">
          {shown.map((t) => (
            <Link key={t.id} href={`/ricette/modelli/${t.id}`} className="mag-card">
              <DishPhoto src={t.photoAt ? `/api/recipe-templates/${t.id}/photo?v=${encodeURIComponent(t.photoAt)}` : null} course={t.course} alt={t.title}>
                {t.videoKind ? (
                  <span className="mag-tag right">
                    <Icon name="play" /> video
                  </span>
                ) : null}
                <span className={`mag-tag left ${t.have >= t.needed ? 'ok' : 'warn'}`}>{coverageLabel(t)}</span>
              </DishPhoto>
              <div className="mag-body">
                <div className="mag-course">{t.course}</div>
                <h3 className="mag-title">{t.title}</h3>
                {t.description ? <p className="mag-desc">{t.description}</p> : null}
                <div className="mag-meta">
                  <span title="Porzioni">
                    <Icon name="users" /> {num(t.portions)}
                  </span>
                  <span title="Tempo totale">
                    <Icon name="clock" /> {minutes(t.minutes)}
                  </span>
                  <span title={`Lavoro: ${minutes(t.workMinutes)}`}>
                    <Icon name="chef" /> {t.difficulty}
                  </span>
                </div>
                <span className="mag-go">Vedi ricetta →</span>
              </div>
            </Link>
          ))}
        </div>
      )}
    </>
  )
}
