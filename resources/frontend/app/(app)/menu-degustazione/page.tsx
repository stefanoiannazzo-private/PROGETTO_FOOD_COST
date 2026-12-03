'use client'

/** NUOVO (D45) — elenco dei menu degustazione con costo a persona, prezzo e margine. */
import Link from 'next/link'
import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { date, euro, percent } from '@/lib/num'
import { useCan } from '@/lib/session'
import { PageHead } from '@/components/AppShell'
import { BrandingDrawer, KIND_LABELS, type MenuKind } from '@/components/MenuEditor'
import { Empty, ErrorBox, Icon, Skeleton, errorMessage, useDebounced, useToast } from '@/components/ui'

interface Row {
  id: string
  name: string
  kind: MenuKind
  kindLabel: string
  description: string | null
  pricePerPerson: string | null
  minGuests: number | null
  validFrom: string | null
  validTo: string | null
  status: string
  dishes: number
  courses: number
  cost?: { perPerson: string; complete: boolean; costPercent: string | null; margin: string | null }
}

function validity(from: string | null, to: string | null): string | null {
  if (from && to) return from === to ? date(from) : `${date(from)} – ${date(to)}`
  if (from) return `dal ${date(from)}`
  return to ? `fino al ${date(to)}` : null
}

export default function TastingMenusPage() {
  const can = useCan()
  const qc = useQueryClient()
  const toast = useToast()
  const [kind, setKind] = useState<'' | MenuKind>('')
  const [archived, setArchived] = useState(false)
  const [text, setText] = useState('')
  const [logo, setLogo] = useState(false)
  const q = useDebounced(text, 250)
  const list = useQuery({
    queryKey: ['menus', 'list', kind, archived, q],
    queryFn: () => api.get<{ data: Row[] }>('/menus', { kind: kind || undefined, status: archived ? 'archived' : 'active', q }),
  })
  const restore = async (id: string) => {
    try {
      await api.post(`/menus/${id}/restore`)
      toast('Menu ripristinato.')
      void qc.invalidateQueries({ queryKey: ['menus'] })
    } catch (e) {
      toast(errorMessage(e), 'err')
    }
  }
  const showCosts = can('costs.read')

  return (
    <>
      <PageHead
        title="Menu degustazione"
        sub="Menu fatti con le tue ricette per feste, tavolate, catering e spese a persona: costo a persona, margine e PDF da mandare ai clienti."
        actions={
          <>
            <button className="btn" onClick={() => setLogo(true)}>
              <Icon name="camera" /> Logo per i PDF
            </button>
            {can('recipes.manage') ? (
              <Link className="btn primary" href="/menu-degustazione/nuovo">
                <Icon name="plus" /> Nuovo menu
              </Link>
            ) : null}
          </>
        }
      />
      <div className="card card-pad row wrap" style={{ marginBottom: 14, gap: 10 }}>
        <div className="seg" role="group" aria-label="Tipo di menu">
          <button type="button" aria-pressed={kind === ''} onClick={() => setKind('')}>
            Tutti
          </button>
          {(Object.keys(KIND_LABELS) as MenuKind[]).map((k) => (
            <button key={k} type="button" aria-pressed={kind === k} onClick={() => setKind(k)}>
              {k === 'shop' ? 'Gastronomia' : KIND_LABELS[k]}
            </button>
          ))}
        </div>
        <input className="input grow" style={{ minWidth: 180 }} value={text} onChange={(e) => setText(e.target.value)} placeholder="Cerca per nome" aria-label="Cerca menu" />
        <label className="checkbox small">
          <input type="checkbox" checked={archived} onChange={(e) => setArchived(e.target.checked)} /> Archiviati
        </label>
      </div>
      {list.isLoading ? (
        <Skeleton rows={4} />
      ) : list.error ? (
        <ErrorBox error={list.error} retry={() => void list.refetch()} />
      ) : !list.data?.data.length ? (
        <Empty
          title={archived ? 'Nessun menu archiviato' : 'Nessun menu ancora'}
          action={
            !archived && can('recipes.manage') ? (
              <Link className="btn primary" href="/menu-degustazione/nuovo">
                Crea il primo menu
              </Link>
            ) : null
          }
        >
          Un menu raccoglie le tue ricette per portata, con le bevande e i costi dell’evento: Ricetta Quadra calcola quanto costa a persona e prepara il PDF da proporre nelle prenotazioni.
        </Empty>
      ) : (
        <div className="mn-cards">
          {list.data.data.map((m) => (
            <div key={m.id} className="card mn-card">
              <div className="row between" style={{ gap: 8 }}>
                <span className="badge accent">{m.kindLabel}</span>
                <span className="faint small">{validity(m.validFrom, m.validTo) ?? 'sempre valido'}</span>
              </div>
              <Link href={`/menu-degustazione/${m.id}`} className="link">
                <h3>{m.name}</h3>
              </Link>
              <span className="small faint">
                {m.courses} portat{m.courses === 1 ? 'a' : 'e'} · {m.dishes} {m.dishes === 1 ? 'piatto' : 'piatti e bevande'}
                {m.minGuests ? ` · minimo ${m.minGuests} persone` : ''}
              </span>
              <div className="mn-figs">
                <span>
                  <span className="faint">Prezzo</span>
                  <b>{m.pricePerPerson ? euro(m.pricePerPerson) : '—'}</b>
                </span>
                {showCosts && m.cost ? (
                  <>
                    <span>
                      <span className="faint">Costo</span>
                      <b>{euro(m.cost.perPerson)}</b>
                    </span>
                    <span>
                      <span className="faint">Margine</span>
                      <b style={{ color: m.cost.margin && Number(m.cost.margin) < 0 ? 'var(--err)' : undefined }}>{m.cost.margin ? euro(m.cost.margin) : '—'}</b>
                    </span>
                    <span>
                      <span className="faint">Incidenza</span>
                      <b>{m.cost.costPercent ? percent(m.cost.costPercent) : '—'}</b>
                    </span>
                  </>
                ) : null}
              </div>
              {showCosts && m.cost && !m.cost.complete ? <span className="badge warn" style={{ alignSelf: 'flex-start' }}>costo incompleto</span> : null}
              <div className="row wrap" style={{ marginTop: 'auto', gap: 6 }}>
                <Link className="btn sm" href={`/menu-degustazione/${m.id}`}>
                  <Icon name={can('recipes.manage') ? 'edit' : 'eye'} /> Apri
                </Link>
                <a className="btn sm ghost" href={`/api/menus/${m.id}/pdf`} target="_blank" rel="noreferrer">
                  <Icon name="download" /> PDF
                </a>
                {archived && can('recipes.manage') ? (
                  <button className="btn sm ghost" onClick={() => void restore(m.id)}>
                    <Icon name="refresh" /> Ripristina
                  </button>
                ) : null}
              </div>
            </div>
          ))}
        </div>
      )}
      {logo ? <BrandingDrawer onClose={() => setLogo(false)} /> : null}
    </>
  )
}
