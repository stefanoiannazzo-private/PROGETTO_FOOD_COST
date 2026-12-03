'use client'

/** NUOVO (D45) — Menu degustazione: editor (portate con ricette, bevande e costi extra) e riepilogo del costo a persona. */
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query'
import { useRouter } from 'next/navigation'
import { useEffect, useMemo, useState } from 'react'
import { api } from '@/lib/api'
import { euro, num, percent } from '@/lib/num'
import { useCan } from '@/lib/session'
import { AsyncPicker, type PickerOption } from './AsyncPicker'
import { UNITS } from './IngredientForm'
import { Confirm, Drawer, Field, Icon, NumberInput, errorMessage, fieldErrors, useDebounced, useToast } from './ui'

let seq = 0
const key = () => `m${Date.now().toString(36)}${(seq++).toString(36)}`

export type MenuKind = 'restaurant' | 'catering' | 'shop'

export const KIND_LABELS: Record<MenuKind, string> = { restaurant: 'Ristorante', catering: 'Catering', shop: 'Gastronomia e macelleria' }

const KIND_HINTS: Record<MenuKind, string> = {
  restaurant: 'Festività (Natale, Pasqua…) e tavolate: lo stesso menu per tutti i commensali.',
  catering: 'Preventivo completo per un gruppo, con bevande e costi dell’evento (trasporto, allestimento, personale).',
  shop: 'Spesa unica a persona per le feste (es. antipasto, secondo e contorno a prezzo fisso).',
}

const DEFAULT_COURSES: Record<MenuKind, string[]> = {
  restaurant: ['Antipasti', 'Primi', 'Secondi e contorni', 'Dolci'],
  catering: ['Aperitivo', 'Antipasti', 'Primi', 'Secondi e contorni', 'Dolci', 'Bevande'],
  shop: ['Antipasto', 'Secondo con contorno', 'Dolce'],
}

export interface MenuItemRow {
  key: string
  course: string
  kind: 'recipe' | 'ingredient' | 'extra'
  recipeId: string | null
  ingredientId: string | null
  label: string
  note: string
  quantity: string | null
  unit: string | null
  amount: string | null
  per: 'person' | 'event'
  showInPdf: boolean
  ref: { name: string; code?: string | null; archived?: boolean } | null
}

export interface MenuState {
  name: string
  kind: MenuKind
  description: string
  pricePerPerson: string | null
  vatPercent: string | null
  minGuests: string | null
  defaultGuests: string | null
  validFrom: string
  validTo: string
  pdfNotes: string
  courses: string[]
  items: MenuItemRow[]
}

interface Costs {
  guests: number
  perPerson: { ingredients: string; energy: string; labor: string; extras: string; total: string }
  lines: Array<{ index: number; cost: string | null; unitCost: string | null; issue: string | null }>
  complete: boolean
  issues: string[]
  price: { gross: string; net: string; vat: string; margin: string; costPercent: string | null; foodCostPercent: string | null } | null
  totalForGuests: { cost: string; revenue: string | null; revenueNet: string | null; margin: string | null }
}

export const EXTRA_COURSE = 'Costi extra'

export function emptyMenu(kind: MenuKind = 'restaurant'): MenuState {
  return {
    name: '',
    kind,
    description: '',
    pricePerPerson: null,
    vatPercent: '10',
    minGuests: null,
    defaultGuests: null,
    validFrom: '',
    validTo: '',
    pdfNotes: '',
    courses: [...DEFAULT_COURSES[kind]],
    items: [],
  }
}

/* eslint-disable @typescript-eslint/no-explicit-any */
export function menuFromApi(m: any): MenuState {
  const items: MenuItemRow[] = (m.items ?? []).map((i: any) => ({
    key: key(),
    course: i.kind === 'extra' ? EXTRA_COURSE : i.course,
    kind: i.kind,
    recipeId: i.recipeId,
    ingredientId: i.ingredientId,
    label: i.label ?? '',
    note: i.note ?? '',
    quantity: i.quantity,
    unit: i.unit,
    amount: i.amount,
    per: i.per === 'event' ? 'event' : 'person',
    showInPdf: i.showInPdf,
    ref: i.ref,
  }))
  const courses: string[] = []
  for (const i of items) if (i.kind !== 'extra' && !courses.includes(i.course)) courses.push(i.course)
  return {
    name: m.name,
    kind: m.kind,
    description: m.description ?? '',
    pricePerPerson: m.pricePerPerson,
    vatPercent: m.vatPercent,
    minGuests: m.minGuests != null ? String(m.minGuests) : null,
    defaultGuests: m.defaultGuests != null ? String(m.defaultGuests) : null,
    validFrom: m.validFrom ?? '',
    validTo: m.validTo ?? '',
    pdfNotes: m.pdfNotes ?? '',
    courses: courses.length ? courses : [...DEFAULT_COURSES[m.kind as MenuKind]],
    items,
  }
}
/* eslint-enable @typescript-eslint/no-explicit-any */

function payload(s: MenuState) {
  // le righe seguono l'ordine delle portate; i costi extra in fondo
  const ordered = [...s.courses.flatMap((c) => s.items.filter((i) => i.kind !== 'extra' && i.course === c)), ...s.items.filter((i) => i.kind === 'extra')]
  return {
    name: s.name.trim(),
    kind: s.kind,
    description: s.description.trim() || null,
    pricePerPerson: s.pricePerPerson,
    vatPercent: s.vatPercent,
    minGuests: s.minGuests ? Number(s.minGuests) : null,
    defaultGuests: s.defaultGuests ? Number(s.defaultGuests) : null,
    validFrom: s.validFrom || null,
    validTo: s.validTo || null,
    pdfNotes: s.pdfNotes.trim() || null,
    items: ordered.map((i) => ({
      course: i.kind === 'extra' ? EXTRA_COURSE : i.course,
      kind: i.kind,
      recipeId: i.recipeId,
      ingredientId: i.ingredientId,
      label: i.label.trim() || null,
      note: i.note.trim() || null,
      quantity: i.kind === 'extra' ? null : i.quantity,
      unit: i.kind === 'ingredient' ? i.unit : null,
      amount: i.kind === 'extra' ? i.amount : null,
      per: i.kind === 'extra' ? i.per : null,
      showInPdf: i.showInPdf,
    })),
    ordered,
  }
}

export function MenuEditor({ menuId, initial, reservations = 0 }: { menuId: string | null; initial: MenuState; reservations?: number }) {
  const router = useRouter()
  const qc = useQueryClient()
  const toast = useToast()
  const can = useCan()
  const canEdit = can('recipes.manage')
  const costsVisible = can('costs.read')
  const [s, setS] = useState<MenuState>(initial)
  const [dirty, setDirty] = useState(false)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [fieldErr, setFieldErr] = useState<Record<string, string>>({})
  const [guests, setGuests] = useState<string | null>(initial.defaultGuests ?? initial.minGuests ?? '10')
  const [summaryOpen, setSummaryOpen] = useState(false)
  const [confirm, setConfirm] = useState<null | 'archive' | 'delete'>(null)
  const [newCourse, setNewCourse] = useState(false)

  useEffect(() => {
    document.body.classList.add('edit-strip')
    return () => document.body.classList.remove('edit-strip')
  }, [])

  const update = (patch: Partial<MenuState> | ((x: MenuState) => MenuState)) => {
    setS((x) => (typeof patch === 'function' ? patch(x) : { ...x, ...patch }))
    setDirty(true)
  }

  /* ---------------- riepilogo costi (anteprima sul server) ---------------- */
  const body = useMemo(() => payload(s), [s])
  const debounced = useDebounced(JSON.stringify({ ...body, ordered: undefined, guests: Number(guests) || undefined, name: body.name || 'Menu' }), 400)
  const preview = useQuery({
    queryKey: ['menu-preview', debounced],
    queryFn: () => api.post<Costs>('/menus/preview', JSON.parse(debounced)),
    enabled: costsVisible,
    placeholderData: keepPreviousData,
    retry: false,
  })
  const cost = preview.data
  const stale = preview.isFetching
  // costo di una riga: le righe dell'anteprima sono nell'ordine di «ordered»
  const lineCost = (row: MenuItemRow) => {
    const idx = body.ordered.indexOf(row)
    return idx >= 0 ? (cost?.lines[idx] ?? null) : null
  }

  /* ---------------- righe ---------------- */
  const setItem = (k: string, p: Partial<MenuItemRow>) => update((x) => ({ ...x, items: x.items.map((i) => (i.key === k ? { ...i, ...p } : i)) }))
  const removeItem = (k: string) => update((x) => ({ ...x, items: x.items.filter((i) => i.key !== k) }))
  const moveItem = (k: string, d: number) =>
    update((x) => {
      const row = x.items.find((i) => i.key === k)!
      const same = x.items.filter((i) => i.course === row.course && i.kind !== 'extra')
      const j = same.indexOf(row) + d
      if (j < 0 || j >= same.length) return x
      const other = same[j]!
      const a = x.items.indexOf(row)
      const b = x.items.indexOf(other)
      const items = [...x.items]
      ;[items[a], items[b]] = [items[b]!, items[a]!]
      return { ...x, items }
    })
  const addRecipe = (course: string, o: PickerOption) =>
    update((x) => ({ ...x, items: [...x.items, { key: key(), course, kind: 'recipe', recipeId: o.id, ingredientId: null, label: '', note: '', quantity: '1', unit: null, amount: null, per: 'person', showInPdf: true, ref: { name: o.label, code: o.sub } }] }))
  const addProduct = (course: string, o: PickerOption & { unit?: string }) =>
    update((x) => ({
      ...x,
      items: [
        ...x.items,
        { key: key(), course, kind: 'ingredient', recipeId: null, ingredientId: o.id, label: '', note: '', quantity: null, unit: o.unit === 'ml' ? 'l' : (o.unit ?? 'pz'), amount: null, per: 'person', showInPdf: true, ref: { name: o.label, code: o.sub } },
      ],
    }))
  const addExtra = () => update((x) => ({ ...x, items: [...x.items, { key: key(), course: EXTRA_COURSE, kind: 'extra', recipeId: null, ingredientId: null, label: '', note: '', quantity: null, unit: null, amount: null, per: s.kind === 'catering' ? 'event' : 'person', showInPdf: false, ref: null }] }))

  /* ---------------- portate ---------------- */
  const renameCourse = (i: number, name: string) =>
    update((x) => {
      const old = x.courses[i]!
      const courses = x.courses.map((c, j) => (j === i ? name : c))
      return { ...x, courses, items: x.items.map((it) => (it.kind !== 'extra' && it.course === old ? { ...it, course: name } : it)) }
    })
  const moveCourse = (i: number, d: number) =>
    update((x) => {
      const j = i + d
      if (j < 0 || j >= x.courses.length) return x
      const c = [...x.courses]
      ;[c[i], c[j]] = [c[j]!, c[i]!]
      return { ...x, courses: c }
    })
  const removeCourse = (i: number) => update((x) => ({ ...x, courses: x.courses.filter((_, j) => j !== i), items: x.items.filter((it) => it.kind === 'extra' || it.course !== x.courses[i]) }))
  const setKind = (kind: MenuKind) =>
    update((x) => ({
      ...x,
      kind,
      // portate proposte solo se il menu è ancora vuoto
      courses: x.items.some((i) => i.kind !== 'extra') ? x.courses : [...DEFAULT_COURSES[kind]],
    }))

  /* ---------------- ricerca ---------------- */
  const recipeOptions = async (q: string, signal?: AbortSignal): Promise<PickerOption[]> => {
    const r = await api.get<{ data: Array<{ id: string; code: string; title: string; status: string }> }>('/recipes/options', { q }, signal)
    return r.data.map((x) => ({ id: x.id, label: x.title, sub: x.code, right: x.status === 'draft' ? 'bozza' : undefined }))
  }
  const productOptions = async (q: string, signal?: AbortSignal): Promise<PickerOption[]> => {
    const r = await api.get<{ data: Array<{ id: string; code: string; name: string; usageUnit: string; price: { unitPrice: string; baseUnit: string; status: string } | null }> }>('/ingredients', { q, pageSize: 20, sort: 'picker' }, signal)
    return r.data.map((i) => ({ id: i.id, label: i.name, sub: i.code, unit: i.usageUnit, right: i.price ? (i.price.status === 'missing' ? 'senza prezzo' : `${euro(i.price.unitPrice, 2)}/${i.price.baseUnit}`) : undefined }))
  }

  /* ---------------- salvataggio ---------------- */
  const save = async () => {
    setError('')
    setFieldErr({})
    setSaving(true)
    try {
      const { ordered: _o, ...data } = body // eslint-disable-line @typescript-eslint/no-unused-vars
      if (menuId) {
        await api.put(`/menus/${menuId}`, data)
        toast('Menu salvato.')
        setDirty(false)
        await qc.invalidateQueries({ queryKey: ['menu', menuId] })
      } else {
        const r = await api.post<{ id: string }>('/menus', data)
        toast('Menu creato.')
        setDirty(false)
        router.replace(`/menu-degustazione/${r.id}`)
      }
      void qc.invalidateQueries({ queryKey: ['menus'] })
    } catch (e) {
      setFieldErr(fieldErrors(e))
      setError(errorMessage(e))
      window.scrollTo({ top: 0, behavior: 'smooth' })
    } finally {
      setSaving(false)
    }
  }
  const action = async (what: 'duplicate' | 'archive' | 'delete') => {
    setSaving(true)
    try {
      if (what === 'duplicate') {
        const r = await api.post<{ id: string }>(`/menus/${menuId}/duplicate`)
        toast('Copia creata.')
        router.push(`/menu-degustazione/${r.id}`)
      } else if (what === 'archive') {
        await api.post(`/menus/${menuId}/archive`)
        toast('Menu archiviato.')
        router.push('/menu-degustazione')
      } else {
        await api.del(`/menus/${menuId}`)
        toast('Menu eliminato.')
        router.push('/menu-degustazione')
      }
      void qc.invalidateQueries({ queryKey: ['menus'] })
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setSaving(false)
      setConfirm(null)
    }
  }

  const extras = s.items.filter((i) => i.kind === 'extra')
  const ro = !canEdit

  const itemRow = (it: MenuItemRow, first: boolean, last: boolean) => {
    const lc = lineCost(it)
    return (
      <div key={it.key} className="line-row mn-row">
        <div className="stack" style={{ minWidth: 0, gap: 4 }}>
          <div className="row" style={{ gap: 6 }}>
            <span className={`badge ${it.kind === 'recipe' ? 'accent' : ''}`}>{it.kind === 'recipe' ? 'Ricetta' : 'Prodotto'}</span>
            <strong className="mn-name">{it.ref?.name ?? '—'}</strong>
            {it.ref?.archived ? <span className="badge warn">archiviat{it.kind === 'recipe' ? 'a' : 'o'}</span> : null}
          </div>
          <input className="input sm" value={it.label} onChange={(e) => setItem(it.key, { label: e.target.value })} placeholder={`Nome nel menu (vuoto = ${it.ref?.name ?? 'nome'})`} aria-label="Nome nel menu" maxLength={160} disabled={ro} />
          <input className="input sm" value={it.note} onChange={(e) => setItem(it.key, { note: e.target.value })} placeholder="Descrizione nel PDF (facoltativa)" aria-label="Descrizione nel PDF" maxLength={300} disabled={ro} />
          {lc?.issue ? (
            <div className="small" style={{ color: 'var(--warn)' }}>
              {lc.issue}
            </div>
          ) : null}
        </div>
        <div className="stack" style={{ gap: 4 }}>
          {it.kind === 'recipe' ? (
            <NumberInput value={it.quantity} onChange={(x) => setItem(it.key, { quantity: x })} suffix="porz." ariaLabel={`Porzioni a persona di ${it.ref?.name}`} invalid={!it.quantity} disabled={ro} />
          ) : (
            <div className="row" style={{ gap: 4 }}>
              <NumberInput value={it.quantity} onChange={(x) => setItem(it.key, { quantity: x })} ariaLabel={`Quantità a persona di ${it.ref?.name}`} invalid={!it.quantity} placeholder="q.tà" disabled={ro} />
              <select className="input" style={{ width: 70 }} value={it.unit ?? 'pz'} onChange={(e) => setItem(it.key, { unit: e.target.value })} aria-label="Unità" disabled={ro}>
                {UNITS.map((u) => (
                  <option key={u.value}>{u.value}</option>
                ))}
              </select>
            </div>
          )}
          <span className="faint small">a persona</span>
        </div>
        <span className="num small">{costsVisible ? (lc?.cost ? euro(lc.cost) : '—') : ''}</span>
        <div className="row" style={{ gap: 0 }}>
          <button className={`btn ghost icon sm${it.showInPdf ? '' : ' off'}`} onClick={() => setItem(it.key, { showInPdf: !it.showInPdf })} aria-pressed={it.showInPdf} title={it.showInPdf ? 'Compare nel PDF' : 'Nascosto nel PDF (conta solo nel costo)'} aria-label="Mostra nel PDF" disabled={ro}>
            <Icon name="eye" />
          </button>
          <button className="btn ghost icon sm" onClick={() => moveItem(it.key, -1)} disabled={ro || first} aria-label="Sposta su">
            <Icon name="up" />
          </button>
          <button className="btn ghost icon sm" onClick={() => moveItem(it.key, 1)} disabled={ro || last} aria-label="Sposta giù">
            <Icon name="down" />
          </button>
          <button className="btn ghost icon sm" onClick={() => removeItem(it.key)} aria-label={`Rimuovi ${it.ref?.name}`} disabled={ro}>
            <Icon name="x" />
          </button>
        </div>
      </div>
    )
  }

  return (
    <div className="editor">
      <div className="stack loose">
        {error ? (
          <div className="alert err" role="alert">
            <Icon name="alert" />
            <div>{error}</div>
          </div>
        ) : null}

        {/* -------- dati del menu -------- */}
        <section className="card">
          <div className="card-head">
            <h2>Dati del menu</h2>
          </div>
          <div className="card-body stack">
            <div className="field">
              <span className="label">Per chi è</span>
              <div className="seg" role="radiogroup" aria-label="Tipo di menu">
                {(Object.keys(KIND_LABELS) as MenuKind[]).map((k) => (
                  <button key={k} type="button" role="radio" aria-checked={s.kind === k} aria-pressed={s.kind === k} onClick={() => setKind(k)} disabled={ro}>
                    {k === 'shop' ? 'Gastronomia' : KIND_LABELS[k]}
                  </button>
                ))}
              </div>
              <span className="hint">{KIND_HINTS[s.kind]}</span>
            </div>
            <Field label="Nome del menu" htmlFor="mn-name" required error={fieldErr.name}>
              <input id="mn-name" className="input" value={s.name} onChange={(e) => update({ name: e.target.value })} placeholder={s.kind === 'catering' ? 'es. Matrimonio · menu completo' : s.kind === 'shop' ? 'es. Spesa di Natale' : 'es. Menu di Natale'} maxLength={160} autoFocus={!menuId} disabled={ro} />
            </Field>
            <Field label="Descrizione" htmlFor="mn-desc" hint="Compare sotto il titolo nel PDF.">
              <textarea id="mn-desc" className="input" rows={2} value={s.description} onChange={(e) => update({ description: e.target.value })} maxLength={2000} disabled={ro} />
            </Field>
            <div className="grid-3">
              <Field label="Prezzo a persona" hint="IVA inclusa" error={fieldErr.pricePerPerson}>
                <NumberInput value={s.pricePerPerson} onChange={(x) => update({ pricePerPerson: x })} suffix={<span className="addon">€</span>} ariaLabel="Prezzo a persona" disabled={ro} />
              </Field>
              <Field label="IVA" error={fieldErr.vatPercent}>
                <NumberInput value={s.vatPercent} onChange={(x) => update({ vatPercent: x })} suffix={<span className="addon">%</span>} ariaLabel="IVA" disabled={ro} />
              </Field>
              <Field label="Minimo persone" hint={s.kind === 'restaurant' ? 'es. tavolate da 10' : undefined}>
                <NumberInput value={s.minGuests} onChange={(x) => update({ minGuests: x })} ariaLabel="Minimo persone" disabled={ro} />
              </Field>
            </div>
            <div className="grid-3">
              <Field label="Valido dal" htmlFor="mn-from">
                <input id="mn-from" className="input" type="date" value={s.validFrom} onChange={(e) => update({ validFrom: e.target.value })} disabled={ro} />
              </Field>
              <Field label="al" htmlFor="mn-to" error={fieldErr.validTo}>
                <input id="mn-to" className="input" type="date" value={s.validTo} onChange={(e) => update({ validTo: e.target.value })} disabled={ro} />
              </Field>
              <Field label="Persone di riferimento" hint="Per dividere i costi a evento">
                <NumberInput value={s.defaultGuests} onChange={(x) => update({ defaultGuests: x })} ariaLabel="Persone di riferimento" disabled={ro} />
              </Field>
            </div>
          </div>
        </section>

        {/* -------- portate -------- */}
        {s.courses.map((c, ci) => {
          const rows = s.items.filter((i) => i.kind !== 'extra' && i.course === c)
          return (
            <section className="card" key={ci}>
              <div className="card-head mn-course-head">
                <input className="input mn-course" value={c} onChange={(e) => renameCourse(ci, e.target.value)} aria-label="Nome della portata" maxLength={60} disabled={ro} />
                <span className="row" style={{ gap: 0 }}>
                  <button className="btn ghost icon sm" onClick={() => moveCourse(ci, -1)} disabled={ro || ci === 0} aria-label="Sposta la portata su">
                    <Icon name="up" />
                  </button>
                  <button className="btn ghost icon sm" onClick={() => moveCourse(ci, 1)} disabled={ro || ci === s.courses.length - 1} aria-label="Sposta la portata giù">
                    <Icon name="down" />
                  </button>
                  <button className="btn ghost icon sm" onClick={() => removeCourse(ci)} disabled={ro} aria-label={`Rimuovi la portata ${c}`} title={rows.length ? 'Rimuove la portata e i suoi piatti' : 'Rimuovi la portata'}>
                    <Icon name="trash" />
                  </button>
                </span>
              </div>
              <div className="card-body">
                {rows.length === 0 ? <p className="muted small" style={{ marginBottom: 10 }}>Aggiungi una ricetta (anche con i suoi semilavorati) o un prodotto venduto così com’è, come il vino.</p> : null}
                {rows.map((it, i) => itemRow(it, i === 0, i === rows.length - 1))}
                {!ro ? (
                  <div className="grid-2" style={{ marginTop: 10 }}>
                    <AsyncPicker queryKey="menu-recipes" fetchOptions={recipeOptions} value={null} onSelect={(o) => addRecipe(c, o)} placeholder="+ Aggiungi ricetta…" ariaLabel={`Aggiungi ricetta a ${c}`} />
                    <AsyncPicker queryKey="menu-products" fetchOptions={productOptions} value={null} onSelect={(o) => addProduct(c, o as PickerOption & { unit?: string })} placeholder="+ Bevanda o prodotto…" ariaLabel={`Aggiungi prodotto a ${c}`} />
                  </div>
                ) : null}
              </div>
            </section>
          )
        })}
        {!ro ? (
          newCourse ? (
            <NewCourse
              onCancel={() => setNewCourse(false)}
              onAdd={(n) => {
                update((x) => ({ ...x, courses: x.courses.includes(n) ? x.courses : [...x.courses, n] }))
                setNewCourse(false)
              }}
            />
          ) : (
            <button className="btn" style={{ alignSelf: 'flex-start' }} onClick={() => setNewCourse(true)}>
              <Icon name="plus" /> Aggiungi portata
            </button>
          )
        ) : null}

        {/* -------- costi extra -------- */}
        <section className="card">
          <div className="card-head">
            <h2>Costi extra</h2>
            <span className="faint small">non compaiono nel PDF</span>
          </div>
          <div className="card-body">
            {extras.length === 0 ? <p className="muted small" style={{ marginBottom: 10 }}>Trasporto, allestimento, noleggio, personale di sala dell’evento, confezioni regalo…</p> : null}
            {extras.map((it) => {
              const lc = lineCost(it)
              return (
                <div key={it.key} className="line-row mn-extra">
                  <input className="input" value={it.label} onChange={(e) => setItem(it.key, { label: e.target.value })} placeholder="es. Trasporto e allestimento" aria-label="Voce" maxLength={160} disabled={ro} />
                  <NumberInput value={it.amount} onChange={(x) => setItem(it.key, { amount: x })} suffix={<span className="addon">€</span>} ariaLabel="Importo" disabled={ro} />
                  <select className="input" value={it.per} onChange={(e) => setItem(it.key, { per: e.target.value as 'person' | 'event' })} aria-label="Come si conta" disabled={ro}>
                    <option value="person">a persona</option>
                    <option value="event">a evento</option>
                  </select>
                  <span className="num small">{costsVisible && lc?.cost ? `${euro(lc.cost)}/pers.` : ''}</span>
                  <button className="btn ghost icon sm" onClick={() => removeItem(it.key)} aria-label="Rimuovi costo extra" disabled={ro}>
                    <Icon name="x" />
                  </button>
                </div>
              )
            })}
            {!ro ? (
              <button className="btn sm" style={{ marginTop: 8 }} onClick={addExtra}>
                <Icon name="plus" /> Costo extra
              </button>
            ) : null}
          </div>
        </section>

        {/* -------- note del PDF -------- */}
        <section className="card">
          <div className="card-head">
            <h2>Note in fondo al PDF</h2>
          </div>
          <div className="card-body">
            <textarea className="input" rows={2} value={s.pdfNotes} onChange={(e) => update({ pdfNotes: e.target.value })} maxLength={1000} placeholder="es. Acqua, vino della casa e caffè inclusi. Menu bambini su richiesta." aria-label="Note in fondo al PDF" disabled={ro} />
          </div>
        </section>

        <div className="card card-pad row wrap between save-bar">
          <div className="row wrap">
            {menuId ? (
              <a className="btn" href={`/api/menus/${menuId}/pdf`} target="_blank" rel="noreferrer">
                <Icon name="download" /> PDF
              </a>
            ) : null}
            {menuId && canEdit ? (
              <>
                <button className="btn ghost" onClick={() => void action('duplicate')} disabled={saving}>
                  <Icon name="copy" /> Duplica
                </button>
                <button className="btn ghost" onClick={() => setConfirm(reservations ? 'archive' : 'delete')} disabled={saving}>
                  <Icon name={reservations ? 'archive' : 'trash'} /> {reservations ? 'Archivia' : 'Elimina'}
                </button>
              </>
            ) : null}
          </div>
          {canEdit ? (
            <div className="row">
              {dirty ? <span className="faint small">Modifiche non salvate{menuId ? ' (il PDF scaricabile è quello salvato)' : ''}</span> : null}
              <button className="btn" onClick={() => router.back()}>
                Annulla
              </button>
              <button className="btn primary" onClick={() => void save()} disabled={saving || !s.name.trim()}>
                {saving ? <span className="spinner" /> : null} {menuId ? 'Salva' : 'Crea menu'}
              </button>
            </div>
          ) : null}
        </div>
      </div>

      {/* -------- riepilogo -------- */}
      {costsVisible ? (
        <>
          <aside className="card summary-panel" data-open={summaryOpen} aria-label="Riepilogo costi del menu">
            <div className="card-head">
              <h2>Costo del menu</h2>
              <span className="row small faint">
                {stale ? <span className="spinner" aria-label="Aggiornamento" /> : <Icon name="check" size={14} />}
                <button className="btn ghost icon sm summary-close" onClick={() => setSummaryOpen(false)} aria-label="Chiudi riepilogo" style={{ display: summaryOpen ? undefined : 'none' }}>
                  <Icon name="x" />
                </button>
              </span>
            </div>
            <div className="card-body stack">
              {preview.error ? <div className="alert warn small">{errorMessage(preview.error)}</div> : null}
              {cost ? <MenuSummary cost={cost} guests={guests} setGuests={setGuests} /> : <div className="muted small">Il costo compare mentre aggiungi i piatti.</div>}
            </div>
          </aside>
          <button className="btn primary summary-mobile-btn" onClick={() => setSummaryOpen(true)}>
            Costo a persona · {cost ? euro(cost.perPerson.total) : '—'}
          </button>
        </>
      ) : null}

      <button type="button" className="edit-cancel" onClick={() => router.back()}>
        ‹ Indietro
      </button>
      <div className="edit-strip-bar">
        {costsVisible ? (
          <button type="button" className="es-cost" onClick={() => setSummaryOpen(true)} aria-label="Apri il riepilogo dei costi">
            <small>{cost && !cost.complete ? 'Costo incompleto' : 'Costo a persona'} ▴ riepilogo</small>
            <b>{cost ? euro(cost.perPerson.total) : '—'}</b>
          </button>
        ) : (
          <span className="es-cost">
            <small>{dirty ? 'Modifiche non salvate' : menuId ? 'Nessuna modifica' : 'Nuovo menu'}</small>
          </span>
        )}
        {menuId ? (
          <a className="btn" href={`/api/menus/${menuId}/pdf`} target="_blank" rel="noreferrer" aria-label="Scarica il PDF">
            <Icon name="download" />
          </a>
        ) : null}
        {canEdit ? (
          <button className="btn primary" onClick={() => void save()} disabled={saving || !s.name.trim()}>
            {saving ? <span className="spinner" /> : null} {menuId ? 'Salva' : 'Crea menu'}
          </button>
        ) : null}
      </div>

      {confirm ? (
        <Confirm
          title={confirm === 'archive' ? 'Archiviare il menu?' : 'Eliminare il menu?'}
          message={confirm === 'archive' ? `Il menu è collegato a ${reservations} prenotazion${reservations === 1 ? 'e' : 'i'}: resta nello storico ma non si può più proporre.` : 'Il menu viene eliminato. Le ricette non cambiano.'}
          confirmLabel={confirm === 'archive' ? 'Archivia' : 'Elimina'}
          danger={confirm === 'delete'}
          busy={saving}
          onCancel={() => setConfirm(null)}
          onConfirm={() => void action(confirm)}
        />
      ) : null}
    </div>
  )
}

function NewCourse({ onAdd, onCancel }: { onAdd: (name: string) => void; onCancel: () => void }) {
  const [n, setN] = useState('')
  return (
    <div className="card card-pad row wrap">
      <input className="input grow" value={n} onChange={(e) => setN(e.target.value)} placeholder="es. Frutta e panettone" aria-label="Nome della nuova portata" maxLength={60} autoFocus onKeyDown={(e) => e.key === 'Enter' && n.trim() && onAdd(n.trim())} />
      <button className="btn" onClick={onCancel}>
        Annulla
      </button>
      <button className="btn primary" onClick={() => n.trim() && onAdd(n.trim())} disabled={!n.trim()}>
        Aggiungi
      </button>
    </div>
  )
}

function MenuSummary({ cost, guests, setGuests }: { cost: Costs; guests: string | null; setGuests: (v: string | null) => void }) {
  const p = cost.perPerson
  const rows: Array<[string, string]> = [
    ['Ingredienti e bevande', p.ingredients],
    ['Energia', p.energy],
    ['Manodopera', p.labor],
    ['Costi extra', p.extras],
  ]
  return (
    <>
      <div>
        <div className="faint small">Costo a persona</div>
        <div className="mn-big">{euro(p.total)}</div>
      </div>
      <table className="mn-sum">
        <tbody>
          {rows
            .filter(([, v]) => Number(v) !== 0)
            .map(([k, v]) => (
              <tr key={k}>
                <td>{k}</td>
                <td className="num">{euro(v)}</td>
              </tr>
            ))}
        </tbody>
      </table>
      {cost.price ? (
        <table className="mn-sum">
          <tbody>
            <tr>
              <td>Prezzo senza IVA</td>
              <td className="num">{euro(cost.price.net)}</td>
            </tr>
            <tr>
              <td>Margine a persona</td>
              <td className="num" style={{ color: Number(cost.price.margin) < 0 ? 'var(--err)' : 'var(--ok)' }}>
                <b>{euro(cost.price.margin)}</b>
              </td>
            </tr>
            <tr>
              <td>Incidenza del costo</td>
              <td className="num">{cost.price.costPercent ? percent(cost.price.costPercent) : '—'}</td>
            </tr>
            <tr>
              <td>Food cost (solo ingredienti)</td>
              <td className="num">{cost.price.foodCostPercent ? percent(cost.price.foodCostPercent) : '—'}</td>
            </tr>
          </tbody>
        </table>
      ) : (
        <div className="small faint">Inserisci il prezzo a persona per vedere margine e incidenza.</div>
      )}
      <div className="mn-guests">
        <Field label="Simula per">
          <NumberInput value={guests} onChange={setGuests} suffix={<span className="addon">persone</span>} ariaLabel="Persone per la simulazione" />
        </Field>
        <table className="mn-sum">
          <tbody>
            <tr>
              <td>Costo totale</td>
              <td className="num">{euro(cost.totalForGuests.cost)}</td>
            </tr>
            {cost.totalForGuests.revenue ? (
              <>
                <tr>
                  <td>Incasso (IVA inclusa)</td>
                  <td className="num">{euro(cost.totalForGuests.revenue)}</td>
                </tr>
                <tr>
                  <td>Margine totale</td>
                  <td className="num">
                    <b>{euro(cost.totalForGuests.margin)}</b>
                  </td>
                </tr>
              </>
            ) : null}
          </tbody>
        </table>
        <div className="small faint">I costi «a evento» sono divisi per {num(cost.guests)} persone.</div>
      </div>
      {cost.issues.length ? (
        <div className="alert warn small">
          <div>
            <b>Costo incompleto</b>
            <ul style={{ margin: '4px 0 0', paddingLeft: 18 }}>
              {cost.issues.map((x, i) => (
                <li key={i}>{x}</li>
              ))}
            </ul>
          </div>
        </div>
      ) : null}
    </>
  )
}

/* ------------------------- logo per i PDF ------------------------- */

export function BrandingDrawer({ onClose }: { onClose: () => void }) {
  const toast = useToast()
  const qc = useQueryClient()
  const can = useCan()
  const q = useQuery({ queryKey: ['menus', 'branding'], queryFn: () => api.get<{ logo: string | null }>('/menus/branding') })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const save = async (logo: string | null) => {
    setBusy(true)
    setError('')
    try {
      await api.put('/menus/branding', { logo })
      await qc.invalidateQueries({ queryKey: ['menus', 'branding'] })
      toast(logo ? 'Logo salvato: compare in testata a tutti i PDF.' : 'Logo rimosso.')
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  const pick = (f: File | undefined) => {
    if (!f) return
    if (f.size > 3 * 1024 * 1024) {
      setError('Il logo supera 3 MB: usa un’immagine più leggera.')
      return
    }
    const r = new FileReader()
    r.onload = () => void save(String(r.result))
    r.readAsDataURL(f)
  }
  return (
    <Drawer
      title="Logo per i PDF dei menu"
      onClose={onClose}
      footer={
        <>
          <span className="grow" />
          <button className="btn" onClick={onClose}>
            Chiudi
          </button>
        </>
      }
    >
      <div className="stack">
        <p className="small muted">Il logo compare in testata a ogni menu in PDF, anche in quelli allegati alle conferme delle prenotazioni. Senza logo, in testata c’è il nome del locale.</p>
        <div className="mn-logo">{q.data?.logo ? <img src={q.data.logo} alt="Logo attuale" /> : <span className="faint small">Nessun logo</span>}</div>
        {can('recipes.manage') ? (
          <div className="row wrap">
            <label className="btn primary">
              {busy ? <span className="spinner" /> : <Icon name="upload" />} {q.data?.logo ? 'Cambia logo' : 'Carica logo'}
              <input type="file" accept="image/png,image/jpeg,image/webp" hidden onChange={(e) => pick(e.target.files?.[0])} />
            </label>
            {q.data?.logo ? (
              <button className="btn ghost danger" onClick={() => void save(null)} disabled={busy}>
                Rimuovi
              </button>
            ) : null}
          </div>
        ) : null}
        <p className="small faint">PNG o JPEG fino a 3 MB. Le parti trasparenti diventano bianche.</p>
        {error ? (
          <div className="alert err" role="alert">
            {error}
          </div>
        ) : null}
      </div>
    </Drawer>
  )
}
