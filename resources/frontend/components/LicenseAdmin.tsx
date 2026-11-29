'use client'

/**
 * NUOVO — licenze lato superadmin: tipi comuni, badge dello stato e pannello della licenza di un'azienda
 * (assegna un modello, rinnova, cambia servizi e date, incasso, tolleranza).
 */
import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { date, euro } from '@/lib/num'
import type { License } from '@/lib/session'
import { Drawer, errorMessage, Field, Icon, Skeleton, useToast } from '@/components/ui'

export interface ModuleInfo {
  key: string
  label: string
  description: string
  requires: string[]
}
export interface Plan {
  id: string
  name: string
  description: string | null
  kind: 'paid' | 'trial' | 'founders'
  durationMonths: number | null
  durationDays: number | null
  price: string
  vatPercent: string
  modules: string[]
  isPublic: boolean
  isActive: boolean
  companies: number
}
export interface Period {
  id: string
  companyId: string
  companyName?: string
  planId: string | null
  planName: string
  kind: string
  modules: string[]
  startsOn: string
  endsOn: string | null
  price: string
  vatPercent: string
  total: string
  paymentStatus: 'da_pagare' | 'pagato' | 'scaduto' | 'rinnovato' | null
  paidOn: string | null
  paymentMethod: string | null
  paymentNote: string | null
  cancelled: boolean
  state?: string
}
export const STATUS_LABEL: Record<string, string> = { da_pagare: 'Da pagare', pagato: 'Pagato', scaduto: 'Scaduto', rinnovato: 'Rinnovato' }
export const STATUS_CLASS: Record<string, string> = { da_pagare: 'warn', pagato: 'ok', scaduto: 'err', rinnovato: 'info' }
export const METHODS = ['Bonifico', 'Carta', 'Contanti', 'RID / SEPA', 'Altro']

export function usePlans() {
  return useQuery({
    queryKey: ['platform', 'license-plans'],
    queryFn: () => api.get<{ data: Plan[]; modules: ModuleInfo[]; graceDays: number; statuses: Record<string, string> }>('/platform/licenses/plans'),
  })
}

export function durationLabel(p: { durationMonths: number | null; durationDays: number | null; kind: string }) {
  if (p.durationDays) return `${p.durationDays} giorni`
  if (p.durationMonths) return p.durationMonths === 12 ? '1 anno' : p.durationMonths === 1 ? '1 mese' : `${p.durationMonths} mesi`
  return 'senza scadenza'
}

/** Stato della licenza in corso (badge per gli elenchi). */
export function LicenseBadge({ l }: { l: License | null | undefined }) {
  if (!l || l.status === 'none') return <span className="badge err">nessuna licenza</span>
  const cls = l.status === 'blocked' ? 'err' : l.status === 'grace' ? 'err' : l.status === 'expiring' ? 'warn' : l.kind === 'trial' ? 'info' : 'ok'
  const label =
    l.status === 'blocked'
      ? 'bloccata'
      : l.status === 'grace'
        ? 'scaduta (tolleranza)'
        : l.status === 'expiring'
          ? `scade tra ${l.daysLeft} gg`
          : l.endsOn
            ? `fino al ${date(l.endsOn)}`
            : 'senza scadenza'
  return (
    <span className="lic-badge">
      <span className={`badge ${cls}`}>{label}</span>
      <span className="small faint">{l.planName}</span>
    </span>
  )
}

export function ModulePicker({ modules, value, onChange }: { modules: ModuleInfo[]; value: string[]; onChange: (v: string[]) => void }) {
  // spuntando un servizio si aggiungono quelli da cui dipende; togliendolo si tolgono quelli che dipendono da lui
  const toggle = (k: string, on: boolean) => {
    let next = new Set(value)
    if (on) {
      const add = (m: string) => {
        next.add(m)
        modules.find((x) => x.key === m)?.requires.forEach(add)
      }
      add(k)
    } else {
      next.delete(k)
      let changed = true
      while (changed) {
        changed = false
        for (const m of modules) if (next.has(m.key) && m.requires.some((r) => !next.has(r))) {
          next.delete(m.key)
          changed = true
        }
      }
    }
    next = new Set(modules.map((m) => m.key).filter((k2) => next.has(k2)))
    onChange([...next])
  }
  return (
    <div className="mod-list">
      {modules.map((m) => (
        <label key={m.key} className={`mod-item ${value.includes(m.key) ? 'on' : ''}`}>
          <input type="checkbox" checked={value.includes(m.key)} onChange={(e) => toggle(m.key, e.target.checked)} />
          <span>
            <strong>{m.label}</strong>
            <span className="small faint" style={{ display: 'block' }}>
              {m.description}
              {m.requires.length ? ` Richiede ${m.requires.map((r) => modules.find((x) => x.key === r)?.label ?? r).join(', ')}.` : ''}
            </span>
          </span>
        </label>
      ))}
    </div>
  )
}

/** Riga di un periodo: incasso modificabile al volo. */
export function PaymentControls({ p, onSaved }: { p: Period; onSaved: () => void }) {
  const toast = useToast()
  const save = async (body: Record<string, unknown>) => {
    try {
      await api.put(`/platform/licenses/${p.id}`, body)
      onSaved()
    } catch (e) {
      toast(errorMessage(e), 'err')
    }
  }
  if (p.paymentStatus === null) return <span className="small faint">gratuita</span>
  return (
    <div className="row" style={{ gap: 6, flexWrap: 'wrap' }}>
      <select className={`input pay-select ${STATUS_CLASS[p.paymentStatus] ?? ''}`} aria-label="Stato dell’incasso" value={p.paymentStatus} onChange={(e) => void save({ paymentStatus: e.target.value })}>
        {Object.entries(STATUS_LABEL).map(([k, l]) => (
          <option key={k} value={k}>
            {l}
          </option>
        ))}
      </select>
      {p.paymentStatus === 'pagato' || p.paymentStatus === 'rinnovato' ? (
        <>
          <input className="input" type="date" style={{ width: 150 }} aria-label="Pagato il" value={p.paidOn ?? ''} onChange={(e) => void save({ paidOn: e.target.value || null })} />
          <select className="input" style={{ width: 130 }} aria-label="Metodo" value={p.paymentMethod ?? ''} onChange={(e) => void save({ paymentMethod: e.target.value || null })}>
            <option value="">Metodo…</option>
            {METHODS.map((m) => (
              <option key={m}>{m}</option>
            ))}
          </select>
        </>
      ) : null}
    </div>
  )
}

/** Pannello della licenza di un'azienda. */
export function CompanyLicenseDrawer({ companyId, onClose }: { companyId: string; onClose: () => void }) {
  const qc = useQueryClient()
  const toast = useToast()
  const plans = usePlans()
  const q = useQuery({
    queryKey: ['platform', 'company-license', companyId],
    queryFn: () =>
      api.get<{ company: { id: string; name: string; graceDays: number | null }; state: License; graceDays: number; periods: Period[] }>(`/platform/companies/${companyId}/licenses`),
  })
  const [assign, setAssign] = useState(false)
  const [edit, setEdit] = useState<Period | null>(null)
  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['platform'] })
  }
  const d = q.data
  const current = d?.periods.find((p) => !p.cancelled && p.startsOn <= new Date().toISOString().slice(0, 10)) ?? null
  const labelOf = (k: string) => plans.data?.modules.find((m) => m.key === k)?.label ?? k
  return (
    <Drawer wide title={d ? `Licenza — ${d.company.name}` : 'Licenza'} onClose={onClose}>
      {!d || !plans.data ? (
        <Skeleton rows={6} />
      ) : (
        <div className="stack">
          <div className="card">
            <div className="card-body stack tight">
              <div className="row between wrap" style={{ gap: 8 }}>
                <LicenseBadge l={d.state} />
                <div className="row" style={{ gap: 6 }}>
                  {current ? (
                    <button
                      className="btn sm"
                      onClick={async () => {
                        try {
                          const r = await api.post<{ startsOn: string }>(`/platform/licenses/${current.id}/renew`)
                          toast(`Rinnovata: il nuovo periodo parte dal ${date(r.startsOn)}.`)
                          refresh()
                        } catch (e) {
                          toast(errorMessage(e), 'err')
                        }
                      }}
                      disabled={!current.planId || current.kind === 'founders' || !current.endsOn}
                      title={!current.endsOn ? 'Senza scadenza: non serve rinnovare' : 'Crea il periodo successivo con lo stesso modello, servizi e prezzo'}
                    >
                      <Icon name="refresh" /> Rinnova
                    </button>
                  ) : null}
                  <button className="btn sm primary" onClick={() => setAssign(true)}>
                    <Icon name="plus" /> Assegna licenza
                  </button>
                </div>
              </div>
              {d.state.status !== 'none' ? (
                <div className="small">
                  Servizi: <strong>{d.state.modules.map(labelOf).join(', ') || '—'}</strong>
                  {d.state.endsOn ? (
                    <>
                      {' '}
                      · scade il <strong>{date(d.state.endsOn)}</strong>, tolleranza fino al {date(d.state.graceUntil)}
                    </>
                  ) : null}
                  {d.state.nextStartsOn ? <> · rinnovo dal {date(d.state.nextStartsOn)}</> : null}
                </div>
              ) : null}
              <div className="row small" style={{ gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                <span>Tolleranza dopo la scadenza:</span>
                <select
                  className="input"
                  style={{ width: 210 }}
                  value={d.company.graceDays === null ? '' : String(d.company.graceDays)}
                  onChange={async (e) => {
                    try {
                      await api.put(`/platform/companies/${companyId}/license-grace`, { graceDays: e.target.value === '' ? null : Number(e.target.value) })
                      refresh()
                    } catch (err) {
                      toast(errorMessage(err), 'err')
                    }
                  }}
                >
                  <option value="">Generale ({plans.data.graceDays} giorni)</option>
                  {[0, 3, 7, 10, 15, 30, 60].map((n) => (
                    <option key={n} value={n}>
                      {n === 0 ? 'Nessuna: blocco subito' : `${n} giorni`}
                    </option>
                  ))}
                </select>
              </div>
            </div>
          </div>
          <h3 style={{ margin: '4px 0 0' }}>Periodi</h3>
          {d.periods.length === 0 ? <p className="muted small">Nessuna licenza assegnata.</p> : null}
          {d.periods.map((p) => (
            <div key={p.id} className={`card lic-period ${p.cancelled ? 'off' : ''}`}>
              <div className="card-body stack tight">
                <div className="row between wrap" style={{ gap: 6 }}>
                  <div>
                    <strong>{p.planName}</strong>{' '}
                    <span className="small faint">
                      {date(p.startsOn)} → {p.endsOn ? date(p.endsOn) : 'senza scadenza'}
                    </span>
                    {p.cancelled ? <span className="badge"> annullata</span> : null}
                  </div>
                  <div className="row" style={{ gap: 6 }}>
                    {p.paymentStatus !== null ? (
                      <span className="small">
                        {euro(p.price)} + IVA = <strong>{euro(p.total)}</strong>
                      </span>
                    ) : null}
                    {!p.cancelled ? (
                      <button className="btn ghost sm" onClick={() => setEdit(p)}>
                        <Icon name="edit" /> Modifica
                      </button>
                    ) : null}
                  </div>
                </div>
                <div className="small faint">{p.modules.map(labelOf).join(' · ')}</div>
                {!p.cancelled ? <PaymentControls p={p} onSaved={refresh} /> : null}
              </div>
            </div>
          ))}
        </div>
      )}
      {assign && plans.data ? <AssignLicense companyId={companyId} plans={plans.data.data} modules={plans.data.modules} onClose={() => setAssign(false)} onDone={refresh} /> : null}
      {edit && plans.data ? <EditPeriod p={edit} modules={plans.data.modules} onClose={() => setEdit(null)} onDone={refresh} /> : null}
    </Drawer>
  )
}

function AssignLicense({ companyId, plans, modules, onClose, onDone }: { companyId: string; plans: Plan[]; modules: ModuleInfo[]; onClose: () => void; onDone: () => void }) {
  const active = plans.filter((p) => p.isActive)
  const [planId, setPlanId] = useState(active.find((p) => p.kind === 'paid')?.id ?? active[0]?.id ?? '')
  const plan = plans.find((p) => p.id === planId)
  const [startsOn, setStartsOn] = useState(new Date().toISOString().slice(0, 10))
  const [price, setPrice] = useState('')
  const [mods, setMods] = useState<string[] | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const toast = useToast()
  return (
    <Drawer
      title="Assegna licenza"
      onClose={onClose}
      footer={
        <>
          <button className="btn" onClick={onClose}>
            Annulla
          </button>
          <button
            className="btn primary"
            disabled={busy || !plan}
            onClick={async () => {
              setBusy(true)
              setError('')
              try {
                await api.post(`/platform/companies/${companyId}/licenses`, { planId, startsOn, price: price.trim() ? price.replace(',', '.') : null, modules: mods })
                toast('Licenza assegnata.')
                onDone()
                onClose()
              } catch (e) {
                setError(errorMessage(e))
              } finally {
                setBusy(false)
              }
            }}
          >
            Assegna
          </button>
        </>
      }
    >
      <div className="stack">
        <Field label="Modello" htmlFor="as-plan">
          <select
            id="as-plan"
            className="input"
            value={planId}
            onChange={(e) => {
              setPlanId(e.target.value)
              setMods(null)
            }}
          >
            {active.map((p) => (
              <option key={p.id} value={p.id}>
                {p.name} — {durationLabel(p)}
                {p.kind === 'paid' ? ` — ${euro(p.price)} + IVA` : ''}
              </option>
            ))}
          </select>
        </Field>
        <Field label="Dal giorno" htmlFor="as-start" hint={plan ? `Durata: ${durationLabel(plan)}. Se l’azienda ha già una licenza, questa prende il suo posto da questa data.` : undefined}>
          <input id="as-start" type="date" className="input" value={startsOn} onChange={(e) => setStartsOn(e.target.value)} />
        </Field>
        {plan?.kind === 'paid' ? (
          <Field label="Prezzo concordato (IVA esclusa)" htmlFor="as-price" hint={`Vuoto = prezzo del modello (${euro(plan.price)}).`}>
            <input id="as-price" className="input" inputMode="decimal" placeholder={plan.price} value={price} onChange={(e) => setPrice(e.target.value)} />
          </Field>
        ) : null}
        {plan ? (
          <Field label="Servizi" hint="Quelli del modello: puoi cambiarli solo per questa azienda.">
            <ModulePicker modules={modules} value={mods ?? plan.modules} onChange={setMods} />
          </Field>
        ) : null}
        {error ? <div className="alert err">{error}</div> : null}
      </div>
    </Drawer>
  )
}

function EditPeriod({ p, modules, onClose, onDone }: { p: Period; modules: ModuleInfo[]; onClose: () => void; onDone: () => void }) {
  const [v, setV] = useState({ startsOn: p.startsOn, endsOn: p.endsOn ?? '', price: p.price, modules: p.modules, paymentNote: p.paymentNote ?? '' })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const toast = useToast()
  return (
    <Drawer
      title={`Modifica — ${p.planName}`}
      onClose={onClose}
      footer={
        <>
          <button
            className="btn ghost"
            style={{ marginRight: 'auto', color: 'var(--danger)' }}
            onClick={async () => {
              if (!window.confirm('Annullare questo periodo di licenza? Se è quello in corso, l’azienda torna al periodo precedente o resta senza licenza.')) return
              try {
                await api.post(`/platform/licenses/${p.id}/cancel`)
                onDone()
                onClose()
              } catch (e) {
                toast(errorMessage(e), 'err')
              }
            }}
          >
            Annulla periodo
          </button>
          <button className="btn" onClick={onClose}>
            Chiudi
          </button>
          <button
            className="btn primary"
            disabled={busy}
            onClick={async () => {
              setBusy(true)
              setError('')
              try {
                await api.put(`/platform/licenses/${p.id}`, {
                  startsOn: v.startsOn,
                  endsOn: v.endsOn || null,
                  price: String(v.price).replace(',', '.'),
                  modules: v.modules,
                  paymentNote: v.paymentNote || null,
                })
                toast('Licenza aggiornata.')
                onDone()
                onClose()
              } catch (e) {
                setError(errorMessage(e))
              } finally {
                setBusy(false)
              }
            }}
          >
            Salva
          </button>
        </>
      }
    >
      <div className="stack">
        <div className="grid-2">
          <Field label="Inizio" htmlFor="ep-s">
            <input id="ep-s" type="date" className="input" value={v.startsOn} onChange={(e) => setV({ ...v, startsOn: e.target.value })} />
          </Field>
          <Field label="Scadenza" htmlFor="ep-e" hint="Vuota = senza scadenza.">
            <input id="ep-e" type="date" className="input" value={v.endsOn} onChange={(e) => setV({ ...v, endsOn: e.target.value })} />
          </Field>
        </div>
        {p.paymentStatus !== null ? (
          <Field label="Prezzo (IVA esclusa)" htmlFor="ep-p">
            <input id="ep-p" className="input" inputMode="decimal" value={v.price} onChange={(e) => setV({ ...v, price: e.target.value })} />
          </Field>
        ) : null}
        <Field label="Servizi">
          <ModulePicker modules={modules} value={v.modules} onChange={(m) => setV({ ...v, modules: m })} />
        </Field>
        <Field label="Nota sull’incasso" htmlFor="ep-n">
          <textarea id="ep-n" className="input" rows={2} value={v.paymentNote} onChange={(e) => setV({ ...v, paymentNote: e.target.value })} />
        </Field>
        {error ? <div className="alert err">{error}</div> : null}
      </div>
    </Drawer>
  )
}
