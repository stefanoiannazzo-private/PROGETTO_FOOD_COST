'use client'

/**
 * NUOVO — Console → Licenze: modelli (durata, servizi, prezzo, visibili nella landing) e tolleranza generale dopo la scadenza.
 */
import { useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { euro } from '@/lib/num'
import { PageHead } from '@/components/AppShell'
import { Drawer, errorMessage, ErrorBox, Field, fieldErrors, Icon, Skeleton, useToast } from '@/components/ui'
import { durationLabel, ModulePicker, usePlans, type ModuleInfo, type Plan } from '@/components/LicenseAdmin'

const KIND: Record<Plan['kind'], string> = { paid: 'A pagamento', trial: 'Prova gratuita', founders: 'Fondatori' }

export default function LicensesPage() {
  const q = usePlans()
  const qc = useQueryClient()
  const toast = useToast()
  const [edit, setEdit] = useState<Plan | 'new' | null>(null)
  const d = q.data
  return (
    <>
      <PageHead
        title="Licenze"
        sub="I modelli che vendi: durata, servizi inclusi e prezzo. Li assegni alle aziende da «Aziende» → Licenza; la prova gratuita parte da sola con la registrazione."
        actions={
          <button className="btn primary" onClick={() => setEdit('new')}>
            <Icon name="plus" /> Nuovo modello
          </button>
        }
      />
      {q.error ? <ErrorBox error={q.error} retry={() => q.refetch()} /> : null}
      {!d ? (
        <Skeleton rows={6} />
      ) : (
        <div className="stack loose">
          <div className="card">
            <div className="card-body row wrap" style={{ gap: 10, alignItems: 'center' }}>
              <Icon name="alert" />
              <span className="grow">
                <strong>Tolleranza dopo la scadenza</strong>: per quanti giorni il portale resta in funzione (con l’avviso) dopo che una licenza o la prova è scaduta. Poi si blocca del tutto. Puoi cambiarla per singola azienda.
              </span>
              <select
                className="input"
                style={{ width: 170 }}
                value={String(d.graceDays)}
                onChange={async (e) => {
                  try {
                    await api.put('/platform/licenses/settings', { graceDays: Number(e.target.value) })
                    qc.invalidateQueries({ queryKey: ['platform'] })
                    toast('Tolleranza aggiornata.')
                  } catch (err) {
                    toast(errorMessage(err), 'err')
                  }
                }}
              >
                {[0, 3, 5, 7, 10, 15, 30].map((n) => (
                  <option key={n} value={n}>
                    {n === 0 ? 'Nessuna' : `${n} giorni`}
                  </option>
                ))}
              </select>
            </div>
          </div>
          <div className="plan-grid">
            {d.data.map((p) => (
              <div key={p.id} className={`card plan-card ${p.isActive ? '' : 'off'}`}>
                <div className="card-body stack tight">
                  <div className="row between" style={{ gap: 6 }}>
                    <span className={`badge ${p.kind === 'paid' ? 'ok' : p.kind === 'trial' ? 'info' : ''}`}>{KIND[p.kind]}</span>
                    <span className="row" style={{ gap: 4 }}>
                      {p.isPublic ? <span className="badge">nella landing</span> : null}
                      {!p.isActive ? <span className="badge warn">disattivato</span> : null}
                    </span>
                  </div>
                  <h3 style={{ margin: '4px 0 0' }}>{p.name}</h3>
                  <div className="plan-price">
                    {p.kind === 'paid' ? (
                      <>
                        <strong>{euro(p.price)}</strong> <span className="small faint">+ IVA {Number(p.vatPercent)}% · {durationLabel(p)}</span>
                      </>
                    ) : (
                      <span className="small">{p.kind === 'trial' ? `Gratis · ${durationLabel(p)}` : 'Gratis · senza scadenza'}</span>
                    )}
                  </div>
                  {p.description ? <p className="small muted" style={{ margin: 0 }}>{p.description}</p> : null}
                  <ul className="plan-mods">
                    {d.modules.map((m) => (
                      <li key={m.key} className={p.modules.includes(m.key) ? 'on' : ''}>
                        <Icon name={p.modules.includes(m.key) ? 'check' : 'x'} /> {m.label}
                      </li>
                    ))}
                  </ul>
                  <div className="row between" style={{ marginTop: 'auto' }}>
                    <span className="small faint">{p.companies === 1 ? '1 azienda attiva' : `${p.companies} aziende attive`}</span>
                    <button className="btn sm" onClick={() => setEdit(p)}>
                      <Icon name="edit" /> Modifica
                    </button>
                  </div>
                </div>
              </div>
            ))}
          </div>
        </div>
      )}
      {edit && d ? <PlanEditor plan={edit === 'new' ? null : edit} modules={d.modules} onClose={() => setEdit(null)} /> : null}
    </>
  )
}

function PlanEditor({ plan, modules, onClose }: { plan: Plan | null; modules: ModuleInfo[]; onClose: () => void }) {
  const qc = useQueryClient()
  const toast = useToast()
  const [v, setV] = useState({
    name: plan?.name ?? '',
    description: plan?.description ?? '',
    kind: plan?.kind ?? 'paid',
    unit: plan?.durationDays ? 'days' : 'months',
    amount: String(plan?.durationDays ?? plan?.durationMonths ?? 12),
    price: plan?.price ?? '',
    vatPercent: plan?.vatPercent ? String(Number(plan.vatPercent)) : '22',
    modules: plan?.modules ?? modules.map((m) => m.key),
    isPublic: plan?.isPublic ?? false,
    isActive: plan?.isActive ?? true,
  })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const save = async () => {
    setBusy(true)
    setErrors({})
    setError('')
    const body = {
      name: v.name,
      description: v.description || null,
      kind: v.kind,
      durationMonths: v.kind !== 'founders' && v.unit === 'months' ? Number(v.amount) : null,
      durationDays: v.kind !== 'founders' && v.unit === 'days' ? Number(v.amount) : null,
      price: v.kind === 'paid' ? String(v.price).replace(',', '.') || '0' : '0',
      vatPercent: v.vatPercent.replace(',', '.'),
      modules: v.modules,
      isPublic: v.isPublic,
      isActive: v.isActive,
    }
    try {
      if (plan) await api.put(`/platform/licenses/plans/${plan.id}`, body)
      else await api.post('/platform/licenses/plans', body)
      await qc.invalidateQueries({ queryKey: ['platform'] })
      toast(plan ? 'Modello aggiornato. Le aziende che lo hanno già mantengono i servizi e il prezzo concordati.' : 'Modello creato.')
      onClose()
    } catch (e) {
      setErrors(fieldErrors(e))
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  const total = Number(String(v.price).replace(',', '.')) * (1 + Number(v.vatPercent.replace(',', '.')) / 100)
  return (
    <Drawer
      title={plan ? `Modifica — ${plan.name}` : 'Nuovo modello di licenza'}
      onClose={onClose}
      footer={
        <>
          <button className="btn" onClick={onClose}>
            Annulla
          </button>
          <button className="btn primary" disabled={busy} onClick={() => void save()}>
            {busy ? <span className="spinner" /> : null} Salva
          </button>
        </>
      }
    >
      <div className="stack">
        <Field label="Nome" htmlFor="pl-name" error={errors.name}>
          <input id="pl-name" className="input" value={v.name} maxLength={80} placeholder="es. Food cost annuale" onChange={(e) => setV({ ...v, name: e.target.value })} />
        </Field>
        <Field label="Tipo" htmlFor="pl-kind">
          <select id="pl-kind" className="input" value={v.kind} onChange={(e) => setV({ ...v, kind: e.target.value as Plan['kind'], unit: e.target.value === 'trial' ? 'days' : v.unit, amount: e.target.value === 'trial' ? '30' : v.amount })}>
            <option value="paid">A pagamento</option>
            <option value="trial">Prova gratuita</option>
            <option value="founders">Fondatori (gratis, senza scadenza)</option>
          </select>
        </Field>
        {v.kind !== 'founders' ? (
          <Field label="Durata" error={errors.durationMonths}>
            <div className="row" style={{ gap: 8 }}>
              <input className="input" style={{ width: 90 }} inputMode="numeric" aria-label="Durata" value={v.amount} onChange={(e) => setV({ ...v, amount: e.target.value.replace(/\D/g, '') })} />
              <select className="input" style={{ width: 140 }} aria-label="Unità della durata" value={v.unit} onChange={(e) => setV({ ...v, unit: e.target.value })}>
                <option value="months">mesi</option>
                <option value="days">giorni</option>
              </select>
              <span className="row" style={{ gap: 4 }}>
                {(v.unit === 'months' ? ['1', '3', '6', '12'] : ['14', '30']).map((n) => (
                  <button key={n} type="button" className={`btn sm ${v.amount === n ? 'primary' : 'ghost'}`} onClick={() => setV({ ...v, amount: n })}>
                    {n}
                  </button>
                ))}
              </span>
            </div>
          </Field>
        ) : null}
        {v.kind === 'paid' ? (
          <div className="grid-2">
            <Field label="Prezzo (IVA esclusa)" htmlFor="pl-price" error={errors.price} hint={total > 0 ? `IVA compresa: ${euro(String(total))}` : undefined}>
              <input id="pl-price" className="input" inputMode="decimal" value={v.price} placeholder="es. 590" onChange={(e) => setV({ ...v, price: e.target.value })} />
            </Field>
            <Field label="IVA %" htmlFor="pl-vat">
              <input id="pl-vat" className="input" inputMode="decimal" value={v.vatPercent} onChange={(e) => setV({ ...v, vatPercent: e.target.value })} />
            </Field>
          </div>
        ) : null}
        <Field label="Servizi inclusi" error={errors.modules} hint="I servizi da cui ne dipende un altro si aggiungono da soli (es. Redditività richiede Food cost).">
          <ModulePicker modules={modules} value={v.modules} onChange={(m) => setV({ ...v, modules: m })} />
        </Field>
        <Field label="Descrizione" htmlFor="pl-desc" hint="Facoltativa: compare nella landing.">
          <textarea id="pl-desc" className="input" rows={2} maxLength={500} value={v.description} onChange={(e) => setV({ ...v, description: e.target.value })} />
        </Field>
        <label className="checkbox">
          <input type="checkbox" checked={v.isPublic} onChange={(e) => setV({ ...v, isPublic: e.target.checked })} /> Mostralo nella landing pubblica
        </label>
        <label className="checkbox">
          <input type="checkbox" checked={v.isActive} onChange={(e) => setV({ ...v, isActive: e.target.checked })} /> Attivo (assegnabile alle aziende)
        </label>
        {error && !Object.keys(errors).length ? <div className="alert err">{error}</div> : null}
      </div>
    </Drawer>
  )
}
