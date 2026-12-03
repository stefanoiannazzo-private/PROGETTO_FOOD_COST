'use client'

/**
 * NUOVO — Console → Licenze: modelli (durata, servizi, prezzo, visibili nella landing) e tolleranza generale dopo la scadenza.
 */
import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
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
            {/* NUOVO: titolo, spiegazione e scelta uno sotto l'altro (leggibile anche su smartphone) */}
            <div className="card-body stack">
              <div className="row" style={{ gap: 8, alignItems: 'center' }}>
                <Icon name="alert" />
                <strong>Tolleranza dopo la scadenza</strong>
              </div>
              <p className="small muted" style={{ margin: 0 }}>
                Per quanti giorni il portale resta in funzione (con l’avviso) dopo che una licenza o la prova è scaduta. Poi si blocca del tutto. Puoi cambiarla per singola azienda.
              </p>
              <label className="small" htmlFor="grace-days" style={{ fontWeight: 600 }}>
                Giorni di tolleranza
              </label>
              <select
                id="grace-days"
                className="input"
                style={{ width: '100%', maxWidth: 240 }}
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
          <SiteSettings />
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

/** NUOVO — landing e registrazione automatica: interruttore, testi legali, dati del piè di pagina. */
function SiteSettings() {
  const toast = useToast()
  const q = useQuery({ queryKey: ['platform', 'site-settings'], queryFn: () => api.get<{ signupOpen: boolean; effectiveOpen: boolean; footer: string; privacy: string; terms: string; supportEmail: string; openaiChallenge: string }>('/platform/site-settings') })
  const [edit, setEdit] = useState<null | 'privacy' | 'terms'>(null)
  const [footer, setFooter] = useState<string | null>(null)
  const [mail, setMail] = useState<string | null>(null)
  const [tok, setTok] = useState<string | null>(null)
  const d = q.data
  if (!d) return null
  const save = async (body: Record<string, unknown>, msg: string) => {
    try {
      await api.put('/platform/site-settings', body)
      await q.refetch()
      toast(msg)
    } catch (e) {
      toast(errorMessage(e), 'err')
    }
  }
  const missing = [!d.privacy.trim() ? 'informativa privacy' : '', !d.terms.trim() ? 'condizioni d’uso' : ''].filter(Boolean)
  return (
    <div className="card">
      <div className="card-head">
        <h2>Landing e registrazione</h2>
        <a className="btn sm" href="/scopri" target="_blank" rel="noreferrer">
          Apri la landing
        </a>
      </div>
      <div className="card-body stack">
        <label className="checkbox" style={{ alignItems: 'flex-start' }}>
          <input type="checkbox" checked={d.signupOpen} disabled={!d.signupOpen && missing.length > 0} onChange={(e) => void save({ signupOpen: e.target.checked }, e.target.checked ? 'Registrazione automatica aperta.' : 'Registrazione automatica chiusa.')} />
          <span>
            <strong>Registrazione automatica alla prova gratuita</strong>
            <span className="small muted" style={{ display: 'block' }}>
              {d.effectiveOpen
                ? 'Aperta: dalla landing il ristoratore crea l’account, conferma l’email e la prova parte da sola. Ricevi un’email per ogni nuova prova.'
                : missing.length
                  ? `Chiusa: per aprirla servono i testi di ${missing.join(' e ')}. Intanto «Prova gratis» porta alla richiesta di attivazione, che approvi tu.`
                  : 'Chiusa: «Prova gratis» porta alla richiesta di attivazione, che approvi tu.'}
            </span>
          </span>
        </label>
        <div className="row wrap" style={{ gap: 8 }}>
          <button className="btn sm" onClick={() => setEdit('privacy')}>
            <Icon name="edit" /> Informativa privacy {d.privacy.trim() ? '' : '(da scrivere)'}
          </button>
          <button className="btn sm" onClick={() => setEdit('terms')}>
            <Icon name="edit" /> Condizioni d’uso {d.terms.trim() ? '' : '(da scrivere)'}
          </button>
        </div>
        <Field label="Dati nel piè di pagina" htmlFor="site-footer" hint="Ragione sociale, sede, partita IVA: compaiono in fondo alla landing e alle pagine legali.">
          <div className="row" style={{ gap: 8 }}>
            <input id="site-footer" className="input" maxLength={500} value={footer ?? d.footer} placeholder="es. Ricetta Quadra srl · via Roma 1, Bari · P.IVA 01234567890" onChange={(e) => setFooter(e.target.value)} />
            <button className="btn sm" disabled={footer === null || footer === d.footer} onClick={() => void save({ footer: footer ?? '' }, 'Piè di pagina salvato.').then(() => setFooter(null))}>
              Salva
            </button>
          </div>
        </Field>
        <Field label="Email dell’assistenza" htmlFor="site-support" hint="Pubblica: compare nella pagina /supporto e nelle schede dell’Assistente AI su Claude e ChatGPT.">
          <div className="row" style={{ gap: 8 }}>
            <input id="site-support" className="input" type="email" maxLength={160} value={mail ?? d.supportEmail} placeholder="es. assistenza@ricettaquadra.it" onChange={(e) => setMail(e.target.value)} />
            <button className="btn sm" disabled={mail === null || mail === d.supportEmail} onClick={() => void save({ supportEmail: mail ?? '' }, 'Email dell’assistenza salvata.').then(() => setMail(null))}>
              Salva
            </button>
          </div>
        </Field>
        <Field label="Codice di verifica del dominio per ChatGPT" htmlFor="site-openai" hint="Lo dà OpenAI quando pubblichi l’Assistente AI: incollalo qui e il sito lo mostra all’indirizzo /.well-known/openai-apps-challenge. Dopo la verifica puoi lasciarlo.">
          <div className="row" style={{ gap: 8 }}>
            <input id="site-openai" className="input" maxLength={500} value={tok ?? d.openaiChallenge} placeholder="incolla il codice" autoComplete="off" spellCheck={false} onChange={(e) => setTok(e.target.value.trim())} />
            <button className="btn sm" disabled={tok === null || tok === d.openaiChallenge} onClick={() => void save({ openaiChallenge: tok ?? '' }, 'Codice salvato.').then(() => setTok(null))}>
              Salva
            </button>
          </div>
        </Field>
      </div>
      {edit ? (
        <LegalEditor
          title={edit === 'privacy' ? 'Informativa privacy' : 'Condizioni d’uso'}
          value={edit === 'privacy' ? d.privacy : d.terms}
          onClose={() => setEdit(null)}
          onSave={async (text) => {
            await save(edit === 'privacy' ? { privacy: text } : { terms: text }, 'Testo salvato.')
            setEdit(null)
          }}
        />
      ) : null}
    </div>
  )
}

function LegalEditor({ title, value, onClose, onSave }: { title: string; value: string; onClose: () => void; onSave: (t: string) => Promise<void> }) {
  const [t, setT] = useState(value)
  const [busy, setBusy] = useState(false)
  return (
    <Drawer
      wide
      title={title}
      onClose={onClose}
      footer={
        <>
          <button className="btn" onClick={onClose}>
            Annulla
          </button>
          <button
            className="btn primary"
            disabled={busy}
            onClick={async () => {
              setBusy(true)
              await onSave(t)
              setBusy(false)
            }}
          >
            Salva
          </button>
        </>
      }
    >
      <div className="stack">
        <p className="small muted" style={{ margin: 0 }}>
          Testo semplice: gli a capo restano come li scrivi. È pubblicato su {title === 'Informativa privacy' ? '/privacy' : '/condizioni'} e collegato al modulo di registrazione. Fallo verificare da un legale prima di aprire la registrazione.
        </p>
        <textarea className="input" style={{ minHeight: 480, fontFamily: 'inherit' }} value={t} onChange={(e) => setT(e.target.value)} />
      </div>
    </Drawer>
  )
}
