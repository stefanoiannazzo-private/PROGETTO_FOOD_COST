'use client'

/** NUOVO (D43) — Agenda: tipi, pannello prenotazione, pannello cliente, scelta allergeni, impostazioni. */
import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api, ApiError } from '@/lib/api'
import { hasModule } from '@/lib/modules'
import { euro } from '@/lib/num'
import { useMe } from '@/lib/session'
import { AsyncPicker, type PickerOption } from './AsyncPicker'
import { Drawer, Field, Icon, NumberInput, errorMessage, fieldErrors, useToast } from './ui'

export const ALLERGENS: Array<[string, string]> = [
  ['gluten', 'Glutine'],
  ['milk', 'Latte e lattosio'],
  ['eggs', 'Uova'],
  ['nuts', 'Frutta a guscio'],
  ['peanuts', 'Arachidi'],
  ['fish', 'Pesce'],
  ['crustaceans', 'Crostacei'],
  ['molluscs', 'Molluschi'],
  ['soy', 'Soia'],
  ['celery', 'Sedano'],
  ['mustard', 'Senape'],
  ['sesame', 'Sesamo'],
  ['sulphites', 'Solfiti'],
  ['lupin', 'Lupini'],
]
export const allergenLabel = (k: string) => (ALLERGENS.find(([a]) => a === k)?.[1] ?? k).toLowerCase()

export interface Customer {
  id: string
  firstName: string
  lastName: string | null
  phone: string | null
  email: string | null
  allergies: string[]
  allergyNotes: string | null
  notes: string | null
  privacy: string
  privacyAt: string | null
  lastEmailAt: string | null
  visits: number
  lastVisit: string | null
}

export interface Reservation {
  id: string
  date: string
  time: string
  service: 'lunch' | 'dinner'
  people: number
  children: number
  dog: boolean
  disability: boolean
  allergies: string[]
  allergyNotes: string | null
  deposit: boolean
  depositAmount: string | null
  notes: string | null
  status: 'confirmed' | 'arrived' | 'no_show' | 'cancelled'
  overCapacity: boolean
  emailSentAt: string | null
  /** NUOVO (D45): menu degustazione proposto (nome e prezzo come concordati) */
  menu: { id: string; name: string; pricePerPerson: string | null } | null
  customer: {
    id: string
    firstName: string | null
    lastName: string | null
    phone: string | null
    email: string | null
    visits: number | null
  } | null
}

export const STATUS_LABELS: Record<Reservation['status'], string> = {
  confirmed: 'Confermata',
  arrived: 'Arrivati',
  no_show: 'Non presentati',
  cancelled: 'Annullata',
}

export const customerName = (c: { firstName: string | null; lastName: string | null } | null) => (c ? [c.lastName, c.firstName].filter(Boolean).join(' ') : 'Cliente cancellato')

/** Etichette di allergie ed esigenze di una prenotazione. */
export function Needs({ r }: { r: Pick<Reservation, 'allergies' | 'allergyNotes' | 'children' | 'dog' | 'disability'> & { menu?: Reservation['menu'] } }) {
  const items: Array<[string, string]> = [
    ...r.allergies.map((a) => ['err', allergenLabel(a)] as [string, string]),
    ...(r.allergyNotes ? [['err', r.allergyNotes] as [string, string]] : []),
    ...(r.children ? [['info', r.children === 1 ? '1 bambino' : `${r.children} bambini`] as [string, string]] : []),
    ...(r.dog ? [['', 'cane'] as [string, string]] : []),
    ...(r.disability ? [['', 'disabilità'] as [string, string]] : []),
    ...('menu' in r && r.menu ? [['accent', `menu: ${r.menu.name}`] as [string, string]] : []),
  ]
  if (!items.length) return null
  return (
    <span className="ag-needs">
      {items.map(([k, t], i) => (
        <span key={i} className={`badge ${k}`}>
          {t}
        </span>
      ))}
    </span>
  )
}

function AllergyPicker({ value, notes, onChange }: { value: string[]; notes: string; onChange: (v: string[], notes: string) => void }) {
  return (
    <div className="stack tight">
      <div className="chips" role="group" aria-label="Allergie e intolleranze">
        {ALLERGENS.map(([k, l]) => (
          <button key={k} type="button" className="chip" aria-pressed={value.includes(k)} onClick={() => onChange(value.includes(k) ? value.filter((x) => x !== k) : [...value, k], notes)}>
            {l}
          </button>
        ))}
      </div>
      <input
        className="input"
        maxLength={300}
        placeholder="Altro (es. niente funghi, vegano)"
        value={notes}
        onChange={(e) => onChange(value, e.target.value)}
        aria-label="Altre allergie o intolleranze"
      />
    </div>
  )
}

/* ------------------------------- cliente ------------------------------- */

export function CustomerDrawer({ initial, initialName, onClose, onSaved }: { initial?: Customer | null; initialName?: string; onClose: () => void; onSaved: (c: Customer) => void }) {
  const qc = useQueryClient()
  const toast = useToast()
  const guess = (initialName ?? '').trim()
  const digits = /^[+\d][\d\s.]{4,}$/.test(guess)
  const words = digits ? [] : guess.split(/\s+/)
  const [v, setV] = useState({
    firstName: initial?.firstName ?? (words.length > 1 ? words.slice(1).join(' ') : (words[0] ?? '')),
    lastName: initial?.lastName ?? (words.length > 1 ? words[0]! : ''),
    phone: initial?.phone ?? (digits ? guess : ''),
    email: initial?.email ?? '',
    notes: initial?.notes ?? '',
  })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const set = (p: Partial<typeof v>) => setV((x) => ({ ...x, ...p }))

  const save = async () => {
    setBusy(true)
    setError('')
    setErrors({})
    const body = {
      firstName: v.firstName.trim(),
      lastName: v.lastName.trim() || null,
      phone: v.phone.trim() || null,
      email: v.email.trim() || null,
      notes: v.notes.trim() || null,
    }
    try {
      let saved: Customer
      if (initial) {
        await api.patch(`/customers/${initial.id}`, body)
        saved = { ...initial, ...body } as Customer
      } else {
        saved = await api.post<Customer>('/customers', body)
      }
      await qc.invalidateQueries({ queryKey: ['customers'] })
      qc.invalidateQueries({ queryKey: ['picker', 'customers'] })
      toast(initial ? 'Cliente aggiornato.' : `Cliente ${customerName(saved)} aggiunto.`)
      onSaved(saved)
      onClose()
    } catch (e) {
      setErrors(fieldErrors(e))
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <Drawer
      title={initial ? 'Modifica cliente' : 'Nuovo cliente'}
      onClose={onClose}
      footer={
        <>
          <button className="btn" onClick={onClose}>
            Annulla
          </button>
          <button className="btn primary" disabled={busy} onClick={() => void save()}>
            {busy ? <span className="spinner" /> : null} Salva cliente
          </button>
        </>
      }
    >
      <div className="stack">
        <div className="grid-2">
          <Field label="Nome" required htmlFor="cu-first" error={errors.firstName}>
            <input id="cu-first" className="input" autoFocus maxLength={80} value={v.firstName} onChange={(e) => set({ firstName: e.target.value })} />
          </Field>
          <Field label="Cognome" htmlFor="cu-last" error={errors.lastName}>
            <input id="cu-last" className="input" maxLength={80} value={v.lastName} onChange={(e) => set({ lastName: e.target.value })} />
          </Field>
        </div>
        <div className="grid-2">
          <Field label="Telefono" htmlFor="cu-phone" error={errors.phone} hint="Serve almeno il telefono o l’email">
            <input id="cu-phone" className="input" type="tel" inputMode="tel" maxLength={40} value={v.phone} onChange={(e) => set({ phone: e.target.value })} />
          </Field>
          <Field label="Email" htmlFor="cu-email" error={errors.email} hint="Riceve la conferma di ogni prenotazione">
            <input id="cu-email" className="input" type="email" maxLength={160} value={v.email} onChange={(e) => set({ email: e.target.value })} />
          </Field>
        </div>
        <Field label="Note sul cliente" htmlFor="cu-notes" hint="es. preferisce il tavolo vicino alla finestra">
          <textarea id="cu-notes" className="input" rows={2} maxLength={1000} value={v.notes} onChange={(e) => set({ notes: e.target.value })} />
        </Field>
        {!initial ? (
          <div className="alert info">
            <Icon name="lock" />
            <div className="small">
              Salvando confermi di aver chiesto al cliente, a voce, il consenso a conservare i suoi dati (anche allergie ed esigenze) per gestire le prenotazioni. Nell’email di conferma trova il
              pulsante per farli cancellare.
            </div>
          </div>
        ) : null}
        {error ? (
          <div className="alert err" role="alert">
            {error}
          </div>
        ) : null}
      </div>
    </Drawer>
  )
}

/* ----------------------------- prenotazione ----------------------------- */

const pickCustomers = async (q: string, signal?: AbortSignal): Promise<PickerOption[]> => {
  const r = await api.get<{ items: Customer[] }>('/customers', { q, limit: 15 }, signal)
  return r.items.map((c) => ({
    id: c.id,
    label: customerName(c),
    detail: [
      c.phone,
      c.visits ? `${c.visits} ${c.visits === 1 ? 'visita' : 'visite'}` : 'nuovo',
      c.allergies.length || c.allergyNotes ? `allergie: ${[...c.allergies.map(allergenLabel), c.allergyNotes].filter(Boolean).join(', ')}` : null,
    ]
      .filter(Boolean)
      .join(' · '),
    customer: c,
  }))
}

export function ReservationDrawer({ date, initial, onClose, onSaved }: { date: string; initial?: Reservation | null; onClose: () => void; onSaved: () => void }) {
  const toast = useToast()
  const [customer, setCustomer] = useState<{
    id: string
    label: string
    email: string | null
  } | null>(
    initial?.customer
      ? {
          id: initial.customer.id,
          label: customerName(initial.customer),
          email: initial.customer.email,
        }
      : null,
  )
  const [newCustomer, setNewCustomer] = useState<string | null>(null)
  const [v, setV] = useState({
    date: initial?.date ?? date,
    time: initial?.time ?? '20:00',
    people: initial ? String(initial.people) : '2',
    children: initial ? String(initial.children) : '0',
    dog: initial?.dog ?? false,
    disability: initial?.disability ?? false,
    allergies: initial?.allergies ?? ([] as string[]),
    allergyNotes: initial?.allergyNotes ?? '',
    deposit: initial?.deposit ?? false,
    depositAmount: initial?.depositAmount ?? (null as string | null),
    notes: initial?.notes ?? '',
    sendEmail: !initial,
    // NUOVO (D45): menu degustazione proposto, con il PDF allegato alla conferma
    withMenu: !!initial?.menu,
    menuId: initial?.menu?.id ?? (null as string | null),
    attachMenu: true,
    resendEmail: false,
  })
  const { data: me } = useMe()
  const menusOn = hasModule(me, 'menus')
  const menus = useQuery({ queryKey: ['menus', 'options'], queryFn: () => api.get<{ data: MenuOption[] }>('/menus/options'), enabled: menusOn, staleTime: 60_000 })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState('')
  const [ask, setAsk] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const set = (p: Partial<typeof v>) => setV((x) => ({ ...x, ...p }))

  const choose = (c: Customer) => {
    setCustomer({ id: c.id, label: customerName(c), email: c.email })
    // allergie ed esigenze dell'ultima volta, da confermare
    if (!initial) set({ allergies: c.allergies, allergyNotes: c.allergyNotes ?? '' })
  }

  const save = async (force = false) => {
    setError('')
    setErrors({})
    if (!customer) {
      setErrors({ customerId: 'Scegli il cliente o aggiungilo.' })
      return
    }
    setBusy(true)
    const body = {
      customerId: customer.id,
      date: v.date,
      time: v.time,
      people: Number(v.people),
      children: Number(v.children || 0),
      dog: v.dog,
      disability: v.disability,
      allergies: v.allergies,
      allergyNotes: v.allergyNotes.trim() || null,
      deposit: v.deposit,
      depositAmount: v.deposit ? v.depositAmount : null,
      notes: v.notes.trim() || null,
      force,
      sendEmail: v.sendEmail && !!customer.email,
      ...(menusOn || initial?.menu ? { menuId: v.withMenu ? v.menuId : null, attachMenu: v.attachMenu, resendEmail: v.resendEmail && !!customer.email } : {}),
    }
    if (v.withMenu && !v.menuId) {
      setBusy(false)
      setErrors({ menuId: 'Scegli il menu da proporre.' })
      return
    }
    try {
      if (initial) {
        const r = await api.patch<{ email: string | null }>(`/agenda/reservations/${initial.id}`, body)
        toast(r.email === 'sent' || r.email === 'outbox' ? 'Prenotazione aggiornata, conferma inviata di nuovo.' : 'Prenotazione aggiornata.')
      } else {
        const r = await api.post<{ email: string }>('/agenda/reservations', body)
        toast(r.email === 'sent' || r.email === 'outbox' ? 'Prenotazione salvata, email di conferma inviata.' : 'Prenotazione salvata.')
      }
      onSaved()
      onClose()
    } catch (e) {
      if (e instanceof ApiError && e.status === 409 && ['over_capacity', 'service_closed'].includes(e.code ?? '')) {
        setAsk(e.message)
      } else {
        setErrors(fieldErrors(e))
        setError(errorMessage(e))
      }
    } finally {
      setBusy(false)
    }
  }

  const cancel = async () => {
    if (!initial) return
    setBusy(true)
    try {
      await api.patch(`/agenda/reservations/${initial.id}`, {
        status: 'cancelled',
      })
      toast('Prenotazione annullata.')
      onSaved()
      onClose()
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  const resend = async () => {
    if (!initial) return
    setBusy(true)
    try {
      const r = await api.post<{ email: string }>(`/agenda/reservations/${initial.id}/email`, {})
      toast(r.email === 'failed' ? 'Email non inviata: riprova più tardi.' : 'Email di conferma inviata di nuovo.', r.email === 'failed' ? 'err' : 'ok')
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <Drawer
        title={initial ? 'Modifica prenotazione' : 'Nuova prenotazione'}
        onClose={onClose}
        footer={
          ask ? (
            <>
              <span className="small grow" style={{ color: 'var(--warn)' }}>
                {ask}
              </span>
              <button className="btn" onClick={() => setAsk(null)}>
                No
              </button>
              <button className="btn primary" disabled={busy} onClick={() => void save(true).then(() => setAsk(null))}>
                Salva lo stesso
              </button>
            </>
          ) : (
            <>
              {initial && initial.status !== 'cancelled' ? (
                <button className="btn ghost danger" disabled={busy} onClick={() => void cancel()}>
                  Annulla la prenotazione
                </button>
              ) : null}
              {initial?.customer?.email ? (
                <button className="btn ghost" disabled={busy} onClick={() => void resend()}>
                  Rinvia email
                </button>
              ) : null}
              <span className="grow" />
              <button className="btn" onClick={onClose}>
                Chiudi
              </button>
              <button className="btn primary" disabled={busy} onClick={() => void save()}>
                {busy ? <span className="spinner" /> : null} {initial ? 'Salva' : v.sendEmail && customer?.email ? 'Salva e invia email' : 'Salva'}
              </button>
            </>
          )
        }
      >
        <div className="stack">
          <Field label="Cliente" required error={errors.customerId}>
            <AsyncPicker
              queryKey="customers"
              fetchOptions={pickCustomers}
              value={customer}
              onSelect={(o) => choose(o.customer as Customer)}
              placeholder="Cerca per cognome, nome o telefono"
              createLabel={(q) => (q ? `Aggiungi «${q}» come nuovo cliente` : 'Aggiungi un nuovo cliente')}
              onCreate={(q) => setNewCustomer(q)}
              invalid={!!errors.customerId}
              ariaLabel="Cliente"
              autoFocus={!initial}
            />
          </Field>
          <div className="grid-3">
            <Field label="Data" required htmlFor="rs-date" error={errors.date}>
              <input id="rs-date" className="input" type="date" value={v.date} onChange={(e) => set({ date: e.target.value })} />
            </Field>
            <Field label="Ora" required htmlFor="rs-time" error={errors.time}>
              <input id="rs-time" className="input" type="time" step={900} value={v.time} onChange={(e) => set({ time: e.target.value })} />
            </Field>
            <Field label="Persone" required htmlFor="rs-people" error={errors.people}>
              <NumberInput id="rs-people" value={v.people} onChange={(x) => set({ people: x ?? '' })} invalid={!!errors.people} />
            </Field>
          </div>
          <div className="grid-2">
            <Field label="Di cui bambini" htmlFor="rs-children" error={errors.children}>
              <NumberInput id="rs-children" value={v.children} onChange={(x) => set({ children: x ?? '0' })} invalid={!!errors.children} />
            </Field>
            <div className="field">
              <label>Esigenze</label>
              <div className="row wrap" style={{ gap: 14, minHeight: 40 }}>
                <label className="checkbox">
                  <input type="checkbox" checked={v.dog} onChange={(e) => set({ dog: e.target.checked })} /> Cane
                </label>
                <label className="checkbox">
                  <input
                    type="checkbox"
                    checked={v.disability}
                    onChange={(e) =>
                      set({
                        disability: e.target.checked,
                      })
                    }
                  />{' '}
                  Persona con disabilità
                </label>
              </div>
            </div>
          </div>
          <Field label="Allergie e intolleranze" hint={customer && !initial && v.allergies.length ? 'Proposte dall’ultima prenotazione: controllale con il cliente.' : undefined}>
            <AllergyPicker value={v.allergies} notes={v.allergyNotes} onChange={(a, n) => set({ allergies: a, allergyNotes: n })} />
          </Field>
          <div className="field">
            <label>Caparra</label>
            <div className="row wrap" style={{ gap: 10 }}>
              <div className="seg" role="group" aria-label="Caparra">
                <button type="button" aria-pressed={!v.deposit} onClick={() => set({ deposit: false })}>
                  No
                </button>
                <button type="button" aria-pressed={v.deposit} onClick={() => set({ deposit: true })}>
                  Sì
                </button>
              </div>
              {v.deposit ? (
                <div style={{ width: 160 }}>
                  <NumberInput id="rs-dep" value={v.depositAmount} onChange={(x) => set({ depositAmount: x })} suffix={<span className="addon">€</span>} invalid={!!errors.depositAmount} />
                </div>
              ) : null}
            </div>
            {errors.depositAmount ? <span className="error">{errors.depositAmount}</span> : null}
          </div>
          {menusOn || initial?.menu ? (
            <MenuChoice
              options={menus.data?.data ?? []}
              loading={menus.isLoading}
              current={initial?.menu ?? null}
              people={Number(v.people) || 0}
              value={v}
              error={errors.menuId}
              onChange={(p) => set(p)}
            />
          ) : null}
          <Field label="Note" htmlFor="rs-notes">
            <textarea id="rs-notes" className="input" rows={2} maxLength={1000} value={v.notes} onChange={(e) => set({ notes: e.target.value })} />
          </Field>
          {!initial ? (
            customer?.email ? (
              <div className="stack" style={{ gap: 6 }}>
                <label className="checkbox small">
                  <input type="checkbox" checked={v.sendEmail} onChange={(e) => set({ sendEmail: e.target.checked })} /> Invia la conferma a {customer.email}
                </label>
                {v.withMenu && v.menuId && v.sendEmail ? (
                  <label className="checkbox small">
                    <input type="checkbox" checked={v.attachMenu} onChange={(e) => set({ attachMenu: e.target.checked })} /> Allega il menu in PDF
                  </label>
                ) : null}
              </div>
            ) : customer ? (
              <div className="small faint">Il cliente non ha l’email: nessuna conferma automatica.</div>
            ) : null
          ) : customer?.email ? (
            <label className="checkbox small">
              <input type="checkbox" checked={v.resendEmail} onChange={(e) => set({ resendEmail: e.target.checked })} /> Dopo il salvataggio invia di nuovo la conferma a {customer.email}
              {v.withMenu && v.menuId ? ' con il menu in PDF' : ''}
            </label>
          ) : null}
          {error ? (
            <div className="alert err" role="alert">
              {error}
            </div>
          ) : null}
        </div>
      </Drawer>
      {newCustomer !== null ? <CustomerDrawer initialName={newCustomer} onClose={() => setNewCustomer(null)} onSaved={(c) => choose(c)} /> : null}
    </>
  )
}

/* -------------------- NUOVO (D45): menu degustazione proposto -------------------- */

export interface MenuOption {
  id: string
  name: string
  kind: string
  kindLabel: string
  pricePerPerson: string | null
  minGuests: number | null
  validFrom: string | null
  validTo: string | null
  current: boolean
}

function MenuChoice({
  options,
  loading,
  current,
  people,
  value,
  error,
  onChange,
}: {
  options: MenuOption[]
  loading: boolean
  current: Reservation['menu']
  people: number
  value: { withMenu: boolean; menuId: string | null }
  error?: string
  onChange: (p: { withMenu?: boolean; menuId?: string | null }) => void
}) {
  // il menu già concordato resta scelto con il suo prezzo anche se nel frattempo è cambiato o è stato archiviato
  const list = current && !options.some((o) => o.id === current.id) ? [{ id: current.id, name: current.name, pricePerPerson: current.pricePerPerson, minGuests: null, current: true } as MenuOption, ...options] : options
  const chosen = list.find((o) => o.id === value.menuId) ?? null
  const price = chosen?.id === current?.id ? (current?.pricePerPerson ?? null) : (chosen?.pricePerPerson ?? null)
  return (
    <div className="field">
      <label>Menu degustazione</label>
      <div className="row wrap" style={{ gap: 10 }}>
        <div className="seg" role="group" aria-label="Proporre un menu">
          <button type="button" aria-pressed={!value.withMenu} onClick={() => onChange({ withMenu: false })}>
            No
          </button>
          <button type="button" aria-pressed={value.withMenu} onClick={() => onChange({ withMenu: true, menuId: value.menuId ?? (list.length === 1 ? list[0]!.id : null) })}>
            Sì
          </button>
        </div>
        {value.withMenu ? (
          <select className="input" style={{ flex: '1 1 220px', width: 'auto' }} value={value.menuId ?? ''} onChange={(e) => onChange({ menuId: e.target.value || null })} aria-label="Menu" aria-invalid={!!error}>
            <option value="">{loading ? 'Caricamento…' : list.length ? 'Scegli il menu…' : 'Nessun menu pronto'}</option>
            {list.map((o) => (
              <option key={o.id} value={o.id}>
                {o.name}
                {(o.id === current?.id ? current.pricePerPerson : o.pricePerPerson) ? ` · ${euro(o.id === current?.id ? current.pricePerPerson : o.pricePerPerson)} a persona` : ''}
                {!o.current ? ' (fuori periodo)' : ''}
              </option>
            ))}
          </select>
        ) : null}
      </div>
      {error ? <span className="error">{error}</span> : null}
      {value.withMenu && chosen ? (
        <div className="small faint" style={{ marginTop: 6 }}>
          {price && people > 0 ? `${people} × ${euro(price)} = ${euro(Number(price) * people)} · ` : ''}
          {chosen.minGuests && people > 0 && people < chosen.minGuests ? <span style={{ color: 'var(--warn)' }}>il menu è pensato per almeno {chosen.minGuests} persone · </span> : null}
          <a className="link" href={`/api/menus/${chosen.id}/pdf`} target="_blank" rel="noreferrer">
            Vedi il PDF
          </a>
        </div>
      ) : null}
      {value.withMenu && !loading && !list.length ? (
        <div className="small faint" style={{ marginTop: 6 }}>
          Prepara i menu in <a className="link" href="/menu-degustazione">Menu degustazione</a>.
        </div>
      ) : null}
    </div>
  )
}

/* ------------------------------ impostazioni ------------------------------ */

export interface AgendaSettings {
  lunchFrom: string
  lunchTo: string
  dinnerFrom: string
  dinnerTo: string
  lunchSeats: number | null
  dinnerSeats: number | null
  closedServices: string[]
  tableSeats?: number
}

const DAYS = ['Lun', 'Mar', 'Mer', 'Gio', 'Ven', 'Sab', 'Dom']

export function AgendaSettingsDrawer({ initial, onClose, onSaved }: { initial: AgendaSettings; onClose: () => void; onSaved: () => void }) {
  const toast = useToast()
  const [v, setV] = useState({
    ...initial,
    lunchSeats: initial.lunchSeats === null ? '' : String(initial.lunchSeats),
    dinnerSeats: initial.dinnerSeats === null ? '' : String(initial.dinnerSeats),
  })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const set = (p: Partial<typeof v>) => setV((x) => ({ ...x, ...p }))
  const toggle = (k: string) =>
    set({
      closedServices: v.closedServices.includes(k) ? v.closedServices.filter((x) => x !== k) : [...v.closedServices, k],
    })
  const save = async () => {
    setBusy(true)
    setError('')
    try {
      await api.put('/agenda/settings', {
        ...v,
        lunchSeats: v.lunchSeats === '' ? null : Number(v.lunchSeats),
        dinnerSeats: v.dinnerSeats === '' ? null : Number(v.dinnerSeats),
      })
      toast('Impostazioni dell’agenda salvate.')
      onSaved()
      onClose()
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  const seatsHint = initial.tableSeats ? `Vuoto = posti dei tavoli attivi di Sala e tavoli (${initial.tableSeats})` : 'Vuoto = nessun limite (non ci sono tavoli in Sala e tavoli)'
  return (
    <Drawer
      title="Orari e posti"
      onClose={onClose}
      footer={
        <>
          <button className="btn" onClick={onClose}>
            Annulla
          </button>
          <button className="btn primary" disabled={busy} onClick={() => void save()}>
            Salva
          </button>
        </>
      }
    >
      <div className="stack">
        {(['lunch', 'dinner'] as const).map((s) => (
          <div key={s} className="stack tight">
            <div className="section-title">{s === 'lunch' ? 'Pranzo' : 'Cena'}</div>
            <div className="grid-3">
              <Field label="Dalle" htmlFor={`st-${s}-f`}>
                <input
                  id={`st-${s}-f`}
                  className="input"
                  type="time"
                  value={v[`${s}From`]}
                  onChange={(e) =>
                    set({
                      [`${s}From`]: e.target.value,
                    } as Partial<typeof v>)
                  }
                />
              </Field>
              <Field label="Alle" htmlFor={`st-${s}-t`}>
                <input
                  id={`st-${s}-t`}
                  className="input"
                  type="time"
                  value={v[`${s}To`]}
                  onChange={(e) =>
                    set({
                      [`${s}To`]: e.target.value,
                    } as Partial<typeof v>)
                  }
                />
              </Field>
              <Field label="Posti" htmlFor={`st-${s}-s`}>
                <input
                  id={`st-${s}-s`}
                  className="input"
                  inputMode="numeric"
                  placeholder={String(initial.tableSeats || '—')}
                  value={v[`${s}Seats`]}
                  onChange={(e) =>
                    set({
                      [`${s}Seats`]: e.target.value.replace(/\D/g, ''),
                    } as Partial<typeof v>)
                  }
                />
              </Field>
            </div>
          </div>
        ))}
        <div className="small faint">{seatsHint}.</div>
        <div className="section-title">Servizi chiusi</div>
        <div className="ag-closed">
          <span />
          <span className="small faint">Pranzo</span>
          <span className="small faint">Cena</span>
          {DAYS.map((d, i) => (
            <FragmentRow key={d} day={d} n={i + 1} closed={v.closedServices} toggle={toggle} />
          ))}
        </div>
        {error ? (
          <div className="alert err" role="alert">
            {error}
          </div>
        ) : null}
      </div>
    </Drawer>
  )
}

function FragmentRow({ day, n, closed, toggle }: { day: string; n: number; closed: string[]; toggle: (k: string) => void }) {
  return (
    <>
      <span className="small">{day}</span>
      {(['lunch', 'dinner'] as const).map((s) => (
        <label key={s} className="checkbox" aria-label={`${day} ${s === 'lunch' ? 'pranzo' : 'cena'} chiuso`}>
          <input type="checkbox" checked={closed.includes(`${n}-${s}`)} onChange={() => toggle(`${n}-${s}`)} /> chiuso
        </label>
      ))}
    </>
  )
}
