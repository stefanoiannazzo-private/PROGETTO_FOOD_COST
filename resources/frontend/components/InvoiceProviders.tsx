'use client'

import { useEffect, useState } from 'react'
import Link from 'next/link'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { dateTime } from '@/lib/num'
import { errorMessage, Field, Icon, PasswordInput, TextInput, useToast } from '@/components/ui'

/** NUOVO (D47) — ricezione automatica delle fatture dai provider di fatturazione elettronica. */
type ProviderKey = 'namirial' | 'aruba' | 'fic'

interface Connection {
  provider: ProviderKey
  label: string
  connected: boolean
  status: 'none' | 'pending' | 'active' | 'error' | 'paused'
  account: string | null
  syncFrom: string | null
  lastSyncAt: string | null
  lastOkAt: string | null
  lastError: string | null
  lastCount: number
  totalCount: number
  hints: Record<string, string>
  companies: Array<{ id: number; name: string }>
  companyId: number | null
  available: boolean
}

const NOTES: Record<ProviderKey, string> = {
  namirial: 'Codice cliente e password dei servizi web (non quella del portale)',
  aruba: 'Serve il piano Premium (o la delega a un Premium)',
  fic: 'Accedi a Fatture in Cloud e autorizza, senza password',
}

const RESULT: Record<string, { kind: 'ok' | 'err'; text: string }> = {
  ok: { kind: 'ok', text: 'Fatture in Cloud collegato: scarico le fatture…' },
  annullato: { kind: 'err', text: 'Autorizzazione annullata su Fatture in Cloud.' },
  scaduto: { kind: 'err', text: 'Il collegamento è scaduto: premi di nuovo «Collega».' },
  errore: { kind: 'err', text: 'Fatture in Cloud non ha confermato l’autorizzazione: riprova.' },
}

const monthAgo = () => new Date(Date.now() - 30 * 86400000).toISOString().slice(0, 10)

export function InvoiceProviders() {
  const qc = useQueryClient()
  const toast = useToast()
  const q = useQuery({ queryKey: ['einvoice-connections'], queryFn: () => api.get<{ data: Connection[]; canManage: boolean }>('/supplier-invoices/connections') })
  const [open, setOpen] = useState<ProviderKey | null>(null)

  // ritorno da Fatture in Cloud (?collegamento=fic&esito=…)
  useEffect(() => {
    const p = new URLSearchParams(window.location.search)
    const r = p.get('collegamento') === 'fic' ? RESULT[p.get('esito') ?? ''] : null
    if (r) {
      toast(r.text, r.kind)
      window.history.replaceState(null, '', window.location.pathname)
      if (p.get('esito') === 'ok')
        api
          .post<{ result: { created: number; error: string | null } }>('/supplier-invoices/connections/fic/sync')
          .then((x) => toast(x.result.error ?? (x.result.created ? `${x.result.created} fatture nuove da Fatture in Cloud` : 'Nessuna fattura nuova da Fatture in Cloud'), x.result.error ? 'err' : 'ok'))
          .catch(() => {})
          .finally(() => {
            qc.invalidateQueries({ queryKey: ['einvoice-connections'] })
            qc.invalidateQueries({ queryKey: ['supplier-invoices'] })
          })
    }
  }, [toast, qc])

  if (!q.data) return null
  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['einvoice-connections'] })
    qc.invalidateQueries({ queryKey: ['supplier-invoices'] })
  }

  return (
    <div className="card">
      <div className="card-head">
        <h2>Ricezione automatica delle fatture</h2>
      </div>
      <div className="card-body stack">
        <p className="small faint" style={{ margin: 0 }}>
          Collega il tuo provider: le fatture ricevute arrivano da sole tra quelle da importare, ogni ora. Nulla viene modificato sul provider.
        </p>
        <div>
          {q.data.data.map((c) => (
            <ProviderRow key={c.provider} c={c} canManage={q.data.canManage} open={open === c.provider} setOpen={(v) => setOpen(v ? c.provider : null)} onChange={refresh} />
          ))}
        </div>
        {!q.data.canManage ? <p className="small faint" style={{ margin: 0 }}>Solo l’amministratore del locale può collegare o scollegare un provider.</p> : null}
      </div>
    </div>
  )
}

function ProviderRow({ c, canManage, open, setOpen, onChange }: { c: Connection; canManage: boolean; open: boolean; setOpen: (v: boolean) => void; onChange: () => void }) {
  const toast = useToast()
  const [busy, setBusy] = useState(false)

  const syncNow = async () => {
    setBusy(true)
    try {
      const r = await api.post<{ result: { created: number; duplicates: number; more: boolean; error: string | null; auto: AutoImportResult | null } }>(`/supplier-invoices/connections/${c.provider}/sync`)
      if (r.result.error) toast(r.result.error, 'err')
      else {
        const n = r.result.created
        const head = n ? `${n === 1 ? '1 fattura nuova' : `${n} fatture nuove`} da ${c.label}` : `Nessuna fattura nuova da ${c.label}`
        const dup = r.result.duplicates ? ` · ${r.result.duplicates} già importate` : ''
        const a = r.result.auto
        const prod = a && a.invoices ? ` · ${a.products} prodotti caricati${a.flagged ? `, ${a.flagged} da completare` : ''}` : ''
        toast(head + prod + dup + (r.result.more ? ' · le altre arrivano nei prossimi minuti' : ''))
      }
      onChange()
    } catch (e) {
      toast(errorMessage(e), 'err')
    } finally {
      setBusy(false)
    }
  }

  const disconnect = async () => {
    if (!window.confirm(`Scollegare ${c.label}? Le fatture già arrivate restano.`)) return
    setBusy(true)
    try {
      await api.del(`/supplier-invoices/connections/${c.provider}`)
      onChange()
    } catch (e) {
      toast(errorMessage(e), 'err')
    } finally {
      setBusy(false)
    }
  }

  const badge =
    c.status === 'active' ? (
      <span className="badge ok">Collegato</span>
    ) : c.status === 'error' ? (
      <span className="badge err">Da ricollegare</span>
    ) : !c.available ? (
      <span className="badge">In arrivo</span>
    ) : (
      <span className="badge">Da collegare</span>
    )

  const sub = c.connected
    ? [c.account, c.lastSyncAt ? `ultima lettura ${dateTime(c.lastSyncAt)}` : 'prima lettura in corso', c.totalCount ? `${c.totalCount} arrivate` : null].filter(Boolean).join(' · ')
    : NOTES[c.provider]

  return (
    <div style={{ borderTop: '1px solid var(--border)', padding: '10px 0' }}>
      <div className="row" style={{ gap: 10, alignItems: 'center' }}>
        <div className="grow" style={{ minWidth: 0 }}>
          <div style={{ fontWeight: 600 }}>{c.label}</div>
          <div className="small faint">{sub}</div>
          {c.lastError ? <div className="small" style={{ color: 'var(--err)' }}>{c.lastError}</div> : null}
        </div>
        {badge}
        {c.connected ? (
          <button className="btn sm" onClick={syncNow} disabled={busy} title="Scarica adesso le fatture nuove">
            <Icon name="refresh" /> {busy ? 'Sincronizzo…' : 'Sincronizza ora'}
          </button>
        ) : null}
        {canManage && c.available && !open ? (
          c.provider === 'fic' && !c.connected ? (
            <FicConnect />
          ) : (
            <button className="btn sm" onClick={() => setOpen(true)} disabled={busy}>
              {c.connected ? 'Modifica' : 'Collega'}
            </button>
          )
        ) : null}
      </div>
      {open ? (
        <div className="stack" style={{ marginTop: 10 }}>
          {c.provider === 'fic' ? (
            <>
              <FicSettings c={c} onDone={() => { setOpen(false); onChange() }} />
              <div className="row" style={{ justifyContent: 'space-between' }}>
                <button className="btn sm danger" onClick={disconnect} disabled={busy}>
                  Scollega
                </button>
                <button className="btn sm" onClick={() => setOpen(false)}>
                  Chiudi
                </button>
              </div>
            </>
          ) : (
            <CredentialsForm
              c={c}
              onDone={() => { setOpen(false); syncNow() }}
              onCancel={() => setOpen(false)}
              extra={
                c.connected ? (
                  <button type="button" className="btn sm danger" onClick={disconnect} disabled={busy}>
                    Scollega
                  </button>
                ) : null
              }
            />
          )}
        </div>
      ) : null}
    </div>
  )
}

function CredentialsForm({ c, onDone, onCancel, extra }: { c: Connection; onDone: () => void; onCancel: () => void; extra?: React.ReactNode }) {
  const toast = useToast()
  const nam = c.provider === 'namirial'
  const [v, setV] = useState<Record<string, string>>({
    customerCode: c.hints.customerCode ?? '',
    officeCode: c.hints.officeCode ?? 'T04ZHR3',
    username: c.hints.username ?? '',
    vat: c.hints.vat ?? '',
    password: '',
    syncFrom: c.syncFrom ?? monthAgo(),
  })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement>) => setV((o) => ({ ...o, [k]: e.target.value }))

  const save = async (e: React.FormEvent) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const body = nam
        ? { customerCode: v.customerCode, password: v.password, officeCode: v.officeCode, syncFrom: v.syncFrom }
        : { username: v.username, password: v.password, vat: v.vat, syncFrom: v.syncFrom }
      await api.put(`/supplier-invoices/connections/${c.provider}`, body)
      toast(`${c.label} collegato: scarico le fatture…`)
      onDone()
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }

  const pwHint = c.connected ? 'Lascia vuoto per tenere quella salvata' : undefined
  return (
    <form className="stack" onSubmit={save}>
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: 12 }}>
        {nam ? (
          <>
            <Field label="Codice cliente" required>
              <TextInput value={v.customerCode} onChange={set('customerCode')} autoComplete="off" />
            </Field>
            <Field label="Password dei servizi" hint={pwHint ?? 'Ricevuta da Namirial all’attivazione'} required={!c.connected}>
              <PasswordInput className="input" value={v.password} onChange={set('password')} autoComplete="new-password" />
            </Field>
            <Field label="Codice ufficio" hint="Il codice destinatario">
              <TextInput value={v.officeCode} onChange={set('officeCode')} maxLength={7} />
            </Field>
          </>
        ) : (
          <>
            <Field label="Utente Aruba" required>
              <TextInput value={v.username} onChange={set('username')} autoComplete="off" />
            </Field>
            <Field label="Password" hint={pwHint} required={!c.connected}>
              <PasswordInput className="input" value={v.password} onChange={set('password')} autoComplete="new-password" />
            </Field>
            <Field label="Partita IVA del locale" required>
              <TextInput value={v.vat} onChange={set('vat')} inputMode="numeric" maxLength={13} />
            </Field>
          </>
        )}
        <Field label="Scarica le fatture dal">
          <TextInput type="date" value={v.syncFrom} onChange={set('syncFrom')} max={new Date().toISOString().slice(0, 10)} />
        </Field>
      </div>
      {error ? <div className="alert err">{error}</div> : null}
      <div className="row" style={{ gap: 8 }}>
        {extra}
        <span className="grow" />
        <button className="btn sm" type="button" onClick={onCancel}>
          Annulla
        </button>
        <button className="btn primary sm" type="submit" disabled={busy}>
          {busy ? 'Verifico…' : 'Prova e collega'}
        </button>
      </div>
    </form>
  )
}

function FicConnect({ syncFrom }: { syncFrom?: string }) {
  const toast = useToast()
  const [busy, setBusy] = useState(false)
  const go = async () => {
    setBusy(true)
    try {
      const r = await api.post<{ url: string }>('/supplier-invoices/connections/fic/authorize', { syncFrom: syncFrom ?? monthAgo() })
      window.location.href = r.url
    } catch (e) {
      toast(errorMessage(e), 'err')
      setBusy(false)
    }
  }
  return (
    <button className="btn sm" onClick={go} disabled={busy}>
      {busy ? 'Apro…' : 'Collega'}
    </button>
  )
}

function FicSettings({ c, onDone }: { c: Connection; onDone: () => void }) {
  const toast = useToast()
  const [busy, setBusy] = useState(false)
  const pick = async (id: number) => {
    setBusy(true)
    try {
      await api.put('/supplier-invoices/connections/fic/company', { companyId: id })
      onDone()
    } catch (e) {
      toast(errorMessage(e), 'err')
      setBusy(false)
    }
  }
  return (
    <div className="stack">
      {c.companies.length > 1 ? (
        <Field label="Azienda da leggere">
          <select value={c.companyId ?? ''} onChange={(e) => pick(Number(e.target.value))} disabled={busy}>
            {c.companies.map((x) => (
              <option key={x.id} value={x.id}>
                {x.name}
              </option>
            ))}
          </select>
        </Field>
      ) : null}
      <div className="row">
        <span className="small faint grow">Per cambiare account o rinnovare l’autorizzazione:</span>
        <FicConnect syncFrom={c.syncFrom ?? undefined} />
      </div>
    </div>
  )
}

/** NUOVO (D48) — esito dell'importazione automatica (caricamento a mano o dal provider). */
export interface AutoImportResult {
  invoices: number
  products: number
  created: number
  prices: number
  ignored: number
  flagged: number
  errors: Array<{ id: string; supplier: string; number: string; message: string }>
}

export function AutoImportSummary({ r }: { r: AutoImportResult }) {
  return (
    <div className="stack">
      {r.invoices ? (
        <>
          <div className="row" style={{ gap: 8, alignItems: 'center' }}>
            <Icon name="check" />
            <strong>{r.invoices === 1 ? '1 fattura importata' : `${r.invoices} fatture importate`}</strong>
          </div>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: 10 }}>
            <div className="alert" style={{ display: 'block', background: 'var(--surface-2, transparent)', border: '1px solid var(--border)' }}>
              <div className="small faint">Prodotti caricati</div>
              <div style={{ fontSize: 24, fontWeight: 600 }}>{r.products}</div>
              <div className="small faint">
                {r.created} nuovi · {r.prices} prezzi registrati
              </div>
            </div>
            <div className={`alert ${r.flagged ? 'warn' : 'ok'}`} style={{ display: 'block' }}>
              <div className="small">Con dati da completare</div>
              <div style={{ fontSize: 24, fontWeight: 600 }}>{r.flagged}</div>
              <div className="small">{r.flagged ? 'quando vuoi: non blocca nulla' : 'tutto completo'}</div>
            </div>
          </div>
          {r.flagged ? (
            <div className="row">
              <Link className="btn sm" href="/ingredienti?review=1">
                Vedi {r.flagged === 1 ? 'il prodotto' : `i ${r.flagged}`} da completare
              </Link>
            </div>
          ) : null}
        </>
      ) : null}
      {r.errors.length ? (
        <div className="alert err">
          <div>
            Rimaste in bozza (da abbinare a mano):{' '}
            {r.errors.map((x) => (
              <span key={x.id}>
                <Link className="link" href={`/importazioni/fatture/${x.id}`}>
                  {x.supplier} n. {x.number}
                </Link>{' '}
                ({x.message}){' '}
              </span>
            ))}
          </div>
        </div>
      ) : null}
    </div>
  )
}
