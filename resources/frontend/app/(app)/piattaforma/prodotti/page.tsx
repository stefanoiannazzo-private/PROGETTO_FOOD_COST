'use client'

import Link from 'next/link'
import { FilterBar } from '@/components/FilterBar'
import { useEffect, useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { date, euro, euroPer, num } from '@/lib/num'
import { useQueryParam } from '@/lib/hooks'
import { PageHead } from '@/components/AppShell'
import { CompanySelect, Pager } from '@/components/PlatformBits'
import type { Stats } from '@/lib/platform'
import { Empty, ErrorBox, Icon, Skeleton, useDebounced } from '@/components/ui'

/**
 * NUOVO (D58): prodotti di tutti i ristoratori raggruppati — una riga per prodotto con lo stesso nome e lo stesso
 * fornitore (senza badare a maiuscole, accenti e punteggiatura). Nomi o fornitori diversi restano prodotti diversi.
 * Per ogni riga: clienti, statistiche sull'ultimo prezzo normalizzato, dettaglio per cliente e media per agente.
 * Sola lettura: i dati dei clienti non vengono modificati da qui.
 */
interface Member {
  id: string
  code: string
  name: string
  companyId: string
  company: string
  price: { packagePrice: string; packageContent: string; packageUnit: string; validFrom: string; agentName: string | null; unitPrice: string; baseUnit: string } | null
}
interface UnitStats extends Stats {
  baseUnit: string
}
interface Group {
  key: string
  name: string
  variants: string[]
  supplier: string | null
  category: string | null
  companies: number
  products: number
  stats: UnitStats[]
  agents: Array<{ agent: string | null; baseUnit: string; avg: string | null; count: number; companies: number }>
  members: Member[]
}

interface Supplier {
  key: string
  name: string
  variants: string[]
  companies: number
  products: number
  agents: string[]
}

export default function PlatformProductsPage() {
  const initialCompany = useQueryParam('azienda')
  const [tab, setTab] = useState<'prodotti' | 'fornitori'>('prodotti')
  const [company, setCompany] = useState('')
  const [text, setText] = useState('')
  const [supplier, setSupplier] = useState('')
  const [page, setPage] = useState(1)
  const [multi, setMulti] = useState(false)
  const [open, setOpen] = useState<Record<string, boolean>>({})
  const q = useDebounced(text, 250)
  const sq = useDebounced(supplier, 250)
  useEffect(() => {
    if (initialCompany) setCompany(initialCompany)
  }, [initialCompany])
  useEffect(() => setPage(1), [q, sq, company, multi])
  const list = useQuery({
    queryKey: ['platform', 'product-groups', q, sq, company, multi, page],
    queryFn: () =>
      api.get<{ data: Group[]; meta: { total: number } }>('/platform/product-groups', { q: q || undefined, supplier: sq || undefined, companyId: company || undefined, multi: multi ? '1' : undefined, page, pageSize: 50 }),
    placeholderData: keepPreviousData,
    enabled: tab === 'prodotti',
  })
  const sup = useQuery({ queryKey: ['platform', 'suppliers'], queryFn: () => api.get<{ data: Supplier[] }>('/platform/suppliers'), enabled: tab === 'fornitori' })

  return (
    <>
      <PageHead
        title="Tutti i prodotti"
        sub="Una riga per prodotto con lo stesso nome e lo stesso fornitore, con i clienti che lo comprano e le statistiche sull’ultimo prezzo pagato (al kg, al litro o al pezzo). I dati dei clienti non vengono modificati da qui."
      />
      <div className="tabs" role="tablist">
        <button role="tab" aria-selected={tab === 'prodotti'} onClick={() => setTab('prodotti')}>
          Prodotti
        </button>
        <button role="tab" aria-selected={tab === 'fornitori'} onClick={() => setTab('fornitori')}>
          Fornitori
        </button>
      </div>
      {tab === 'prodotti' ? (
        <div className="card">
          <FilterBar search={<input className="input filterbar-search" type="search" placeholder="Cerca prodotto o codice" value={text} onChange={(e) => setText(e.target.value)} aria-label="Cerca" />}>
            <input className="input" type="search" placeholder="Fornitore" value={supplier} onChange={(e) => setSupplier(e.target.value)} aria-label="Fornitore" />
            <CompanySelect value={company} onChange={setCompany} />
            <label className="row small" style={{ gap: 6, alignItems: 'center', whiteSpace: 'nowrap' }}>
              <input type="checkbox" checked={multi} onChange={(e) => setMulti(e.target.checked)} /> Solo in più clienti
            </label>
          </FilterBar>
          {list.error ? (
            <div className="card-body">
              <ErrorBox error={list.error} retry={() => list.refetch()} />
            </div>
          ) : !list.data ? (
            <Skeleton />
          ) : list.data.data.length === 0 ? (
            <Empty title="Nessun prodotto trovato" />
          ) : (
            <>
              <div className="pg-list">
                <div className="pg-head pg-colhead" aria-hidden="true">
                  <span />
                  <span>Prodotto · fornitore</span>
                  <span className="pg-cell">Clienti</span>
                  <span className="pg-cell">Min</span>
                  <span className="pg-cell">Media</span>
                  <span className="pg-cell">Max</span>
                  <span className="pg-cell">Differenza</span>
                </div>
                {list.data.data.map((g) => (
                  <GroupRow key={g.key} g={g} open={!!open[g.key]} onToggle={() => setOpen((o) => ({ ...o, [g.key]: !o[g.key] }))} />
                ))}
              </div>
              <Pager page={page} pageSize={50} total={list.data.meta.total} onPage={setPage} />
            </>
          )}
        </div>
      ) : (
        <div className="card">
          {sup.error ? (
            <div className="card-body">
              <ErrorBox error={sup.error} retry={() => sup.refetch()} />
            </div>
          ) : !sup.data ? (
            <Skeleton />
          ) : sup.data.data.length === 0 ? (
            <Empty title="Nessun fornitore">I fornitori compaiono quando i ristoratori li indicano sui prodotti.</Empty>
          ) : (
            <table className="table">
              <thead>
                <tr>
                  <th>Fornitore</th>
                  <th className="num">Aziende</th>
                  <th className="num">Prodotti</th>
                  <th>Agenti</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {sup.data.data.map((s) => (
                  <tr key={s.key}>
                    <td>
                      <div style={{ fontWeight: 600 }}>{s.name}</div>
                      {s.variants.length > 1 ? <div className="faint small">scritto anche: {s.variants.filter((v) => v !== s.name).join(', ')}</div> : null}
                    </td>
                    <td className="num">{s.companies}</td>
                    <td className="num">{s.products}</td>
                    <td className="small">{s.agents.length ? s.agents.join(', ') : '—'}</td>
                    <td className="num">
                      <Link className="link small" href={`/piattaforma/prezzi?fornitore=${encodeURIComponent(s.name)}`}>
                        Statistiche
                      </Link>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      )}
    </>
  )
}

function priceText(s: UnitStats | undefined, k: 'min' | 'avg' | 'max') {
  return s && s[k] !== null ? euroPer(s[k]!, s.baseUnit, 2) : '—'
}

function GroupRow({ g, open, onToggle }: { g: Group; open: boolean; onToggle: () => void }) {
  const main = g.stats[0]
  const mixed = g.stats.length > 1
  const spread = main && main.count > 1 && main.spreadPercent !== null ? Number(main.spreadPercent) : null
  const pack = g.members.find((m) => m.price)?.price
  return (
    <div className={`pg-group${open ? ' pg-open' : ''}`}>
      <button type="button" className="pg-head" aria-expanded={open} onClick={onToggle}>
        <span className="pg-chev" aria-hidden="true">
          <Icon name="chevron" />
        </span>
        <span className="pg-title">
          <span style={{ fontWeight: 650 }}>{g.name}</span>
          <span className="faint small pg-meta">
            <span>{g.supplier ?? 'senza fornitore'}</span>
            {pack ? (
              <span>
                {num(pack.packageContent)} {pack.packageUnit}
              </span>
            ) : null}
            {g.category ? <span>{g.category}</span> : null}
            {g.agents.filter((a) => a.agent).length > 1 ? <span>{g.agents.filter((a) => a.agent).length} agenti</span> : null}
            {mixed ? <span className="badge warn">unità diverse: {g.stats.map((x) => x.baseUnit).join(' e ')}</span> : null}
          </span>
        </span>
        <span className="pg-cell pg-n">
          <span className="pg-lab">Clienti</span>
          {g.companies}
        </span>
        <span className="pg-cell">
          <span className="pg-lab">Min</span>
          {priceText(main, 'min')}
        </span>
        <span className="pg-cell">
          <span className="pg-lab">Media</span>
          {priceText(main, 'avg')}
        </span>
        <span className="pg-cell">
          <span className="pg-lab">Max</span>
          {priceText(main, 'max')}
        </span>
        <span className="pg-cell">
          <span className="pg-lab">Differenza</span>
          {spread === null ? <span className="faint">—</span> : <span className={`badge ${spread >= 10 ? 'warn' : 'info'}`}>+{spread.toFixed(1).replace('.', ',')}%</span>}
        </span>
      </button>
      {open ? (
        <div className="pg-body">
          {g.variants.length > 1 ? <div className="faint small">Scritto anche: {g.variants.filter((v) => v !== g.name).join(' · ')}</div> : null}
          {mixed
            ? g.stats.slice(1).map((x) => (
                <div key={x.baseUnit} className="small">
                  In {x.baseUnit}: min {priceText(x, 'min')} · media {priceText(x, 'avg')} · max {priceText(x, 'max')} ({x.count})
                </div>
              ))
            : null}
          <div className="table-wrap">
            <table className="table pg-members">
              <thead>
                <tr>
                  <th>Cliente</th>
                  <th>Agente</th>
                  <th className="num">Confezione</th>
                  <th className="num">Normalizzato</th>
                  <th>Dal</th>
                </tr>
              </thead>
              <tbody>
                {g.members.map((m) => (
                  <tr key={m.id}>
                    <td>
                      <div>{m.company}</div>
                      <div className="faint small">
                        {m.code}
                        {m.name !== g.name ? ` · ${m.name}` : ''}
                      </div>
                    </td>
                    <td>{m.price?.agentName ?? '—'}</td>
                    <td className="num">{m.price ? `${euro(m.price.packagePrice)} / ${num(m.price.packageContent)} ${m.price.packageUnit}` : <span className="badge err">Senza prezzo</span>}</td>
                    <td className="num">{m.price ? euroPer(m.price.unitPrice, m.price.baseUnit, 2) : '—'}</td>
                    <td>{m.price ? date(m.price.validFrom) : '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {g.agents.length > 1 ? (
            <div className="small">
              <strong>Per agente:</strong>{' '}
              {g.agents.map((a, i) => (
                <span key={i}>
                  {i ? ' · ' : ''}
                  {a.agent ?? 'senza agente'} {a.avg ? euroPer(a.avg, a.baseUnit, 2) : '—'} ({a.companies} {a.companies === 1 ? 'cliente' : 'clienti'})
                </span>
              ))}
            </div>
          ) : null}
          <Link className="link small" href={`/piattaforma/prezzi?prodotto=${encodeURIComponent(g.name)}${g.supplier ? `&fornitore=${encodeURIComponent(g.supplier)}` : ''}`}>
            Storico e statistiche dei prezzi →
          </Link>
        </div>
      ) : null}
    </div>
  )
}
