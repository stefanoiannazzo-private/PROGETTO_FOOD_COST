'use client'
import { ReviewBadge, type ReviewNote } from '@/components/ReviewBadge'
import { FormatCheckBanner } from '@/components/FormatCheck'

import Link from 'next/link'
import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { date, euro, euroPer, num } from '@/lib/num'
import { useCan } from '@/lib/session'
import { FavoriteStar } from '@/components/Favorite'
import { PageHead } from '@/components/AppShell'
import { DataTable, useList, useListState, type Column } from '@/components/DataTable'
import { CreateIngredientDrawer } from '@/components/IngredientForm'
import { CategoriesDrawer } from '@/components/CategoriesDrawer'
import { MergeDrawer } from '@/components/MergeDrawer'
import { DuplicatesDrawer, useDuplicates } from '@/components/DuplicatesDrawer'
import { Empty, errorMessage, Icon, useToast } from '@/components/ui'
import { ChangedBadge, ChangedListBanner, useChangedSet } from '@/components/ChangeAlerts'
import { useQuickAction } from '@/lib/quick'

interface Row {
  id: string
  code: string
  name: string
  category: string | null
  supplier: string | null
  packageContent: string
  packageUnit: string
  purchaseUnit: string
  edibleYieldPercent: string
  archived: boolean
  /** NUOVO: a pezzi senza peso → in ricetta si dosa solo a pezzi */
  needsWeight?: boolean
  favorite?: boolean
  lastPurchaseAt?: string | null
  nonFood?: boolean
  /** NUOVO (R32) */
  resale?: boolean
  /** NUOVO (D48): dati da completare dopo l'importazione automatica delle fatture */
  review?: ReviewNote[] | null
  price: { status: 'ok' | 'zero' | 'missing'; packagePrice: string | null; validFrom: string | null; unitPrice: string | null; baseUnit: string } | null
}

export default function IngredientsPage() {
  const can = useCan()
  const [state, update] = useListState('ingredients', { sort: 'name' })
  const query = useList<Row>('ingredients', '/ingredients', state)
  // NUOVO (D46): ?category=… (es. «Da classificare» dall'importazione rapida) e modifica a blocchi
  useEffect(() => {
    const sp = new URLSearchParams(window.location.search)
    const c = sp.get('category')
    if (c) update({ filters: { category: c } })
    if (sp.get('review') === '1') update({ filters: { review: '1' } }) // NUOVO (D48)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])
  const [sel, setSel] = useState<Set<string>>(new Set())
  const pageIds = query.data?.data.map((r) => r.id) ?? []
  const allOnPage = pageIds.length > 0 && pageIds.every((id) => sel.has(id))
  const toggle = (id: string) => setSel((s) => {
    const n = new Set(s)
    if (n.has(id)) n.delete(id)
    else n.add(id)
    return n
  })
  const [creating, setCreating] = useState(false)
  const [categories, setCategories] = useState(false)
  const [dups, setDups] = useState(false)
  const dupQ = useDuplicates(can('ingredients.manage'))
  const dupGroups = dupQ.data?.data.length ?? 0
  useQuickAction('nuovo-ingrediente', () => can('ingredients.manage') && setCreating(true))
  const cats = useQuery({ queryKey: ['ingredients', 'categories'], queryFn: () => api.get<{ data: string[] }>('/ingredients/categories'), staleTime: 60_000 })
  const showCosts = can('costs.read')
  const changed = useChangedSet('ingredient')

  const columns: Column<Row>[] = [
    ...(can('ingredients.manage')
      ? ([
          {
            key: 'sel',
            label: (
              <input
                type="checkbox"
                checked={allOnPage}
                onChange={() => setSel((s) => {
                  const n = new Set(s)
                  pageIds.forEach((id) => (allOnPage ? n.delete(id) : n.add(id)))
                  return n
                })}
                aria-label="Seleziona tutti i prodotti della pagina"
              />
            ),
            className: 'sel-col',
            render: (r) => <input type="checkbox" checked={sel.has(r.id)} onChange={() => toggle(r.id)} aria-label={`Seleziona ${r.name}`} />,
          },
        ] as Column<Row>[])
      : []),
    {
      key: 'name',
      label: 'Nome',
      sortable: true,
      render: (r) => (
        <>
          {/* NUOVO (D39): stellina dei preferiti */}
          <FavoriteStar id={r.id} name={r.name} on={!!r.favorite} canEdit={can('ingredients.manage')} />
          <Link href={`/ingredienti/${r.id}`} className="link">
            {r.name}
          </Link>{' '}
          <ChangedBadge changed={changed.has(r.id)} type="ingredient" />
          <ReviewBadge notes={r.review} />{' '}
          {r.needsWeight && !r.review?.some((n) => n.code === 'weight') ? (
            <span className="badge warn" title="Contenuto in pezzi senza peso: nelle ricette si può usare solo a pezzi. Apri il prodotto e indica quanto pesa o contiene un pezzo.">
              manca il peso
            </span>
          ) : null}
          {r.nonFood ? <span className="badge" title="Non alimentare: non serve il peso del pezzo">non alimentare</span> : null}
          {r.resale ? (
            <span className="badge info" title="Rivendita: si vende così come arriva, non serve il peso del pezzo">
              rivendita
            </span>
          ) : null}
        </>
      ),
    },
    { key: 'category', label: 'Categoria', sortable: true, render: (r) => r.category ?? <span className="faint">—</span> },
    { key: 'supplier', label: 'Fornitore', sortable: true, render: (r) => r.supplier ?? <span className="faint">—</span> },
    { key: 'pack', label: 'Confezione', sortable: true, render: (r) => `${num(r.packageContent)} ${r.packageUnit}` },
    // NUOVO: data dell'ultimo acquisto (ultimo prezzo registrato, da fattura o a mano)
    { key: 'last', label: 'Ultimo acquisto', sortable: true, render: (r) => (r.lastPurchaseAt ? date(r.lastPurchaseAt) : <span className="faint">—</span>) },
    ...(showCosts
      ? ([
          {
            key: 'price',
            label: 'Prezzo confezione',
            num: true,
            sortable: true,
            render: (r) =>
              r.price?.status === 'missing' ? (
                <span className="badge err">Mancante</span>
              ) : (
                <span title={`Valido dal ${date(r.price?.validFrom)}`}>
                  {euro(r.price?.packagePrice)}
                  {r.price?.status === 'zero' ? <span className="badge warn"> zero</span> : null}
                </span>
              ),
          },
          { key: 'unit', label: 'Prezzo normalizzato', num: true, sortable: true, render: (r) => (r.price?.unitPrice ? euroPer(r.price.unitPrice, r.price.baseUnit, 4) : '—') },
        ] as Column<Row>[])
      : []),
  ]

  return (
    <>
      <PageHead
        title="Ingredienti e prodotti"
        sub={showCosts ? 'Prezzi netti IVA, normalizzati per kg, litro o pezzo alla data odierna.' : undefined}
        actions={
          <>
            <button className="btn" onClick={() => setCategories(true)}>
              <Icon name="list" /> Categorie
            </button>
            {can('ingredients.manage') ? (
              <button className="btn primary" onClick={() => setCreating(true)}>
                <Icon name="plus" /> Nuovo ingrediente
              </button>
            ) : null}
          </>
        }
      />
      <datalist id="ingredient-categories">{cats.data?.data.map((c) => <option key={c} value={c} />)}</datalist>
      <ChangedListBanner type="ingredient" active={state.filters.changed === '1'} onToggle={(on) => update({ filters: { ...state.filters, changed: on ? '1' : 'all' } })} />
      {/* NUOVO: stesso articolo dello stesso fornitore scritto in modi diversi */}
      {dupGroups > 0 ? (
        <div className="alert warn" style={{ marginBottom: 12 }}>
          <Icon name="alert" />
          <div className="grow">
            <strong>{dupGroups} {dupGroups === 1 ? 'prodotto è doppio' : 'prodotti sono doppi'}</strong>: lo stesso articolo dello stesso fornitore scritto in modi diversi nelle fatture. Uniscili per avere un solo storico prezzi.
          </div>
          <button className="btn sm" onClick={() => setDups(true)}>
            Rivedi e unisci
          </button>
        </div>
      ) : null}
      {/* NUOVO: prodotti a pezzi senza peso (es. importati da Excel con contenuto «1 pz») */}
      {Number(query.data?.meta.missingWeight ?? 0) > 0 && state.filters.weight !== 'missing' ? (
        <div className="alert warn" style={{ marginBottom: 12 }}>
          <Icon name="alert" />
          <div className="grow">
            <strong>{String(query.data?.meta.missingWeight)} prodotti</strong> sono registrati a pezzi senza sapere quanto pesa o contiene un pezzo: nelle ricette si possono usare solo a pezzi, non a grammi o ml. Per legna, bicchieri, box e simili il peso non serve: segna la loro categoria come <strong>non alimentare</strong>; per gelati confezionati, bibite e altri prodotti che vendi così come arrivano, come <strong>rivendita</strong>.
          </div>
          <button className="btn sm" onClick={() => setCategories(true)}>
            Categorie
          </button>
          <button className="btn sm" onClick={() => update({ filters: { ...state.filters, weight: 'missing' } })}>
            Mostrali
          </button>
        </div>
      ) : null}
      {/* NUOVO (R31): confezioni a pezzi registrate male («Gr90 P48» salvato come 90 g) */}
      <FormatCheckBanner enabled={can('ingredients.manage') && showCosts} />
      {/* NUOVO (D48): prodotti registrati dall'importazione automatica con qualche dato da controllare */}
      {Number(query.data?.meta.toReview ?? 0) > 0 && state.filters.review !== '1' ? (
        <div className="alert warn" style={{ marginBottom: 12 }}>
          <Icon name="alert" />
          <div className="grow">
            <strong>{String(query.data?.meta.toReview)} {Number(query.data?.meta.toReview) === 1 ? 'prodotto' : 'prodotti'} da completare</strong> dalle fatture importate in automatico (categoria, peso del pezzo, prezzo o unità da controllare). Salvando la scheda del prodotto l’avviso sparisce.
          </div>
          <button className="btn sm" onClick={() => update({ filters: { ...state.filters, review: '1' } })}>
            Mostrali
          </button>
        </div>
      ) : null}
      {cats.data?.data.includes('Da classificare') && state.filters.category !== 'Da classificare' ? (
        <div className="alert warn" style={{ marginBottom: 12 }}>
          <Icon name="alert" />
          <div className="grow">
            Alcuni prodotti delle fatture sono <strong>da classificare</strong>: selezionali e assegna la categoria in un colpo solo.
          </div>
          <button className="btn sm" onClick={() => update({ filters: { ...state.filters, category: 'Da classificare' } })}>
            Mostrali
          </button>
        </div>
      ) : null}
      {sel.size > 0 ? <BulkBar ids={[...sel]} onDone={() => setSel(new Set())} /> : null}
      <DataTable
        columns={columns}
        query={query}
        state={state}
        update={update}
        rowHref={(r) => `/ingredienti/${r.id}`}
        searchPlaceholder="Cerca per nome, codice o fornitore"
        sortOptions={[
          ['name:asc', 'Ordina: nome A→Z'],
          ['name:desc', 'Ordina: nome Z→A'],
          ['last:desc', 'Ultimo acquisto: più recente'],
          ['last:asc', 'Ultimo acquisto: meno recente'],
          ['category:asc', 'Categoria A→Z'],
          ['supplier:asc', 'Fornitore A→Z'],
          ['pack:asc', 'Confezione: più piccola'],
          ['pack:desc', 'Confezione: più grande'],
          ...(showCosts
            ? ([
                ['price:asc', 'Prezzo confezione: più basso'],
                ['price:desc', 'Prezzo confezione: più alto'],
                ['unit:asc', 'Prezzo al kg/l/pz: più basso'],
                ['unit:desc', 'Prezzo al kg/l/pz: più alto'],
              ] as Array<[string, string]>)
            : []),
        ]}
        toolbar={
          <>
            <select className="input" value={state.filters.category ?? ''} onChange={(e) => update({ filters: { ...state.filters, category: e.target.value } })} aria-label="Categoria">
              <option value="">Tutte le categorie</option>
              {[...(cats.data?.data ?? []), ...(state.filters.category && !cats.data?.data.includes(state.filters.category) ? [state.filters.category] : [])].map((c) => (
                <option key={c} value={c}>
                  {c}
                </option>
              ))}
            </select>
            {showCosts ? (
              <select className="input" value={state.filters.price ?? 'all'} onChange={(e) => update({ filters: { ...state.filters, price: e.target.value } })} aria-label="Stato prezzo">
                <option value="all">Tutti i prezzi</option>
                <option value="missing">Prezzo mancante</option>
                <option value="zero">Prezzo zero</option>
              </select>
            ) : null}
            <select className="input" value={state.filters.weight ?? 'all'} onChange={(e) => update({ filters: { ...state.filters, weight: e.target.value } })} aria-label="Peso">
              <option value="all">Con e senza peso</option>
              <option value="missing">Manca il peso del pezzo</option>
            </select>
            {/* NUOVO: completi / a cui manca qualcosa (prezzo, categoria, peso del pezzo, avviso dalle fatture) */}
            <select
              className="input"
              value={state.filters.review === '1' ? 'flagged' : (state.filters.state ?? 'all')}
              onChange={(e) => {
                const v = e.target.value
                update({ filters: { ...state.filters, state: v === 'ok' || v === 'incomplete' ? v : 'all', review: v === 'flagged' ? '1' : 'all' } })
              }}
              aria-label="Completezza dei dati"
            >
              <option value="all">Completi e incompleti</option>
              <option value="ok">Solo completi</option>
              <option value="incomplete">Manca qualcosa</option>
              <option value="flagged">Da completare (dalle fatture)</option>
            </select>
            {/* NUOVO (R32): tipo di prodotto */}
            <select className="input" value={state.filters.kind ?? 'all'} onChange={(e) => update({ filters: { ...state.filters, kind: e.target.value } })} aria-label="Tipo di prodotto">
              <option value="all">Tutti i tipi</option>
              <option value="ingredients">Solo ingredienti</option>
              <option value="resale">Solo rivendita</option>
              <option value="nonfood">Solo non alimentari</option>
            </select>
            <select className="input" value={state.filters.favorite ?? 'all'} onChange={(e) => update({ filters: { ...state.filters, favorite: e.target.value } })} aria-label="Preferiti">
              <option value="all">Preferiti e non</option>
              <option value="1">Solo preferiti</option>
            </select>
            <select className="input" value={state.filters.archived ?? '0'} onChange={(e) => update({ filters: { ...state.filters, archived: e.target.value } })} aria-label="Archiviati">
              <option value="0">Attivi</option>
              <option value="1">Archiviati</option>
              <option value="all">Tutti</option>
            </select>
          </>
        }
        empty={
          state.q.trim() !== '' || Object.entries(state.filters).some(([k, v]) => v !== '' && v !== 'all' && !(k === 'archived' && v === '0')) ? (
            <Empty title="Nessun prodotto con questi filtri" action={<button className="btn" onClick={() => update({ q: '', filters: {} })}>Azzera ricerca e filtri</button>}>
              Cambia la ricerca o togli qualche filtro per vedere gli altri prodotti.
            </Empty>
          ) : (
          <Empty title="Nessun ingrediente" action={can('ingredients.manage') ? <button className="btn primary" onClick={() => setCreating(true)}>Aggiungi il primo ingrediente</button> : null}>
            Inserisci gli ingredienti uno alla volta o importali da Excel/CSV.
          </Empty>
          )
        }
      />
      {creating ? <CreateIngredientDrawer onClose={() => setCreating(false)} /> : null}
      {categories ? <CategoriesDrawer onClose={() => setCategories(false)} /> : null}
      {dups ? <DuplicatesDrawer onClose={() => setDups(false)} /> : null}
    </>
  )
}

/** NUOVO (D46) — stessa categoria o fornitore per i prodotti selezionati. */
function BulkBar({ ids, onDone }: { ids: string[]; onDone: () => void }) {
  const [merging, setMerging] = useState(false)
  const qc = useQueryClient()
  const toast = useToast()
  const [category, setCategory] = useState('')
  const [supplier, setSupplier] = useState('')
  const [busy, setBusy] = useState(false)
  const save = async (body: { category?: string; supplier?: string; resale?: boolean }) => {
    setBusy(true)
    try {
      const r = await api.post<{ updated: number }>('/ingredients/bulk', { ids, ...body })
      toast(`${r.updated} prodotti aggiornati`)
      void qc.invalidateQueries({ queryKey: ['ingredients'] })
      onDone()
    } catch (e) {
      toast(errorMessage(e), 'err')
    } finally {
      setBusy(false)
    }
  }
  return (
    <>
    <div className="bulk-bar" role="region" aria-label="Modifica a blocchi">
      <strong>{ids.length === 1 ? '1 selezionato' : `${ids.length} selezionati`}</strong>
      <input className="input" style={{ width: 200 }} list="ingredient-categories" value={category} onChange={(e) => setCategory(e.target.value)} placeholder="Categoria" aria-label="Categoria da assegnare" />
      <button className="btn sm primary" disabled={busy || !category.trim()} onClick={() => void save({ category: category.trim() })}>
        Assegna categoria
      </button>
      <input className="input" style={{ width: 200 }} value={supplier} onChange={(e) => setSupplier(e.target.value)} placeholder="Fornitore" aria-label="Fornitore da assegnare" />
      <button className="btn sm" disabled={busy || !supplier.trim()} onClick={() => void save({ supplier: supplier.trim() })}>
        Assegna fornitore
      </button>
      <button className="btn sm" disabled={busy} onClick={() => void save({ resale: true })}>
        Segna come rivendita
      </button>
      <button className="btn sm" disabled={busy} onClick={() => void save({ resale: false })} title="Per i prodotti di una categoria di rivendita che invece usi come ingredienti">
        Non è rivendita
      </button>
      {ids.length >= 2 ? (
        <button className="btn sm" disabled={busy} onClick={() => setMerging(true)} title="Unisci i prodotti selezionati in uno solo">
          <Icon name="merge" /> Sono lo stesso prodotto
        </button>
      ) : null}
      <button className="btn sm ghost" onClick={onDone}>
        Deseleziona
      </button>
    </div>
      {merging ? (
        <MergeDrawer
          ids={ids}
          onClose={() => setMerging(false)}
          onDone={() => {
            setMerging(false)
            onDone()
          }}
        />
      ) : null}
    </>
  )
}
