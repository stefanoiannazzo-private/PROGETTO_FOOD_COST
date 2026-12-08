'use client'

/** NUOVO — anagrafica del locale (D38): scheda azienda del superadmin e «Dati del locale» del titolare. */
import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { date, dateTime } from '@/lib/num'
import type { License } from '@/lib/session'
import { LicenseBadge } from '@/components/LicenseAdmin'
import { Drawer, ErrorBox, Icon, errorMessage, Field, fieldErrors, Skeleton, useToast } from '@/components/ui'

export interface CompanyProfileData {
  phone: string | null
  address: string | null
  city: string | null
  postalCode: string | null
  province: string | null
}

type Form = { name: string; phone: string; address: string; city: string; postalCode: string; province: string }

const toForm = (name: string, p: CompanyProfileData): Form => ({
  name,
  phone: p.phone ?? '',
  address: p.address ?? '',
  city: p.city ?? '',
  postalCode: p.postalCode ?? '',
  province: p.province ?? '',
})

/** Campi dell'anagrafica, uguali ovunque. */
export function ProfileFields({ v, set, errors, idp, withName = true }: { v: Form; set: (v: Form) => void; errors: Record<string, string>; idp: string; withName?: boolean }) {
  return (
    <>
      {withName ? (
        <Field label="Nome del locale" htmlFor={`${idp}-name`} required error={errors.name}>
          <input id={`${idp}-name`} className="input" value={v.name} onChange={(e) => set({ ...v, name: e.target.value })} />
        </Field>
      ) : null}
      <Field label="Telefono" htmlFor={`${idp}-phone`} error={errors.phone}>
        <input id={`${idp}-phone`} className="input" type="tel" autoComplete="tel" value={v.phone} onChange={(e) => set({ ...v, phone: e.target.value })} placeholder="es. 011 1234567" />
      </Field>
      <Field label="Indirizzo" htmlFor={`${idp}-addr`} error={errors.address}>
        <input id={`${idp}-addr`} className="input" autoComplete="street-address" value={v.address} onChange={(e) => set({ ...v, address: e.target.value })} placeholder="es. Via Roma 12" />
      </Field>
      <div className="grid-3-profile">
        <Field label="Città" htmlFor={`${idp}-city`} error={errors.city}>
          <input id={`${idp}-city`} className="input" value={v.city} onChange={(e) => set({ ...v, city: e.target.value })} />
        </Field>
        <Field label="CAP" htmlFor={`${idp}-cap`} error={errors.postalCode}>
          <input id={`${idp}-cap`} className="input" inputMode="numeric" value={v.postalCode} onChange={(e) => set({ ...v, postalCode: e.target.value })} />
        </Field>
        <Field label="Provincia" htmlFor={`${idp}-prov`} error={errors.province}>
          <input id={`${idp}-prov`} className="input" maxLength={4} value={v.province} onChange={(e) => set({ ...v, province: e.target.value.toUpperCase() })} placeholder="TO" />
        </Field>
      </div>
    </>
  )
}

interface CompanyCard {
  id: string
  name: string
  createdAt: string
  archived: boolean
  profile: CompanyProfileData
  profileUpdatedAt: string | null
  license: License | null
  users: number
  empty: boolean
  admins: { name: string; email: string; lastLoginAt: string | null }[]
  pendingAdminInvitations: { id: string; email: string; expired: boolean }[]
  promoter: { name: string; code: string; via: string | null } | null
  origin: {
    kind: 'self' | 'request'
    at: string
    contactName: string
    email: string
    phone: string | null
    city: string | null
    message: string | null
    promoCode: string | null
    marketing: boolean
    termsAcceptedAt: string | null
  } | null
}

/** Scheda azienda per il superadmin: anagrafica modificabile + riepilogo in sola lettura. */
export function CompanyCardDrawer({ companyId, onClose }: { companyId: string; onClose: () => void }) {
  const qc = useQueryClient()
  const toast = useToast()
  const q = useQuery({ queryKey: ['platform', 'company', companyId], queryFn: () => api.get<CompanyCard>(`/platform/companies/${companyId}`) })
  const [v, setV] = useState<Form | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    if (q.data && !v) setV(toForm(q.data.name, q.data.profile))
  }, [q.data, v])
  const c = q.data
  return (
    <Drawer
      title={c ? c.name : 'Scheda azienda'}
      onClose={onClose}
      footer={
        <>
          <button className="btn" onClick={onClose}>
            Chiudi
          </button>
          <button
            className="btn primary"
            disabled={busy || !v}
            onClick={async () => {
              if (!v) return
              setErrors({})
              setBusy(true)
              try {
                await api.patch(`/platform/companies/${companyId}`, v)
                await qc.invalidateQueries({ queryKey: ['platform'] })
                toast('Dati dell’azienda salvati.')
                onClose()
              } catch (e) {
                setErrors(fieldErrors(e))
                toast(errorMessage(e), 'err')
              } finally {
                setBusy(false)
              }
            }}
          >
            {busy ? <span className="spinner" /> : null} Salva
          </button>
        </>
      }
    >
      {q.error ? <ErrorBox error={q.error} /> : !c || !v ? <Skeleton /> : (
        <div className="stack">
          <div className="small muted">
            Cliente dal {date(c.createdAt)} · {c.users} {c.users === 1 ? 'utente' : 'utenti'} · <LicenseBadge l={c.license} />
            {c.archived ? <> · <span className="badge err">archiviata</span></> : null}
          </div>
          <div className="section-title">Dati del locale</div>
          <ProfileFields v={v} set={setV} errors={errors} idp="cc" />
          <p className="small faint">
            Li può modificare anche il titolare da Impostazioni.{c.profileUpdatedAt ? ` Ultima modifica: ${dateTime(c.profileUpdatedAt)}.` : ''}
          </p>

          <div className="section-title">Amministratori</div>
          {c.admins.length === 0 && c.pendingAdminInvitations.length === 0 ? <p className="small muted">Nessun amministratore.</p> : null}
          {c.admins.map((a) => (
            <div key={a.email} className="cc-row">
              <span>
                {a.name} <span className="faint">{a.email}</span>
              </span>
              <span className="small faint">{a.lastLoginAt ? `ultimo accesso ${dateTime(a.lastLoginAt)}` : 'mai entrato'}</span>
            </div>
          ))}
          {c.pendingAdminInvitations.map((i) => (
            <div key={i.id} className="cc-row">
              <span className="faint">{i.email}</span>
              <span className={`badge ${i.expired ? 'err' : 'info'}`}>{i.expired ? 'invito scaduto' : 'invito in attesa'}</span>
            </div>
          ))}

          <div className="section-title">Provenienza</div>
          <div className="small stack tight">
            {c.origin ? (
              <>
                <div>
                  {c.origin.kind === 'self' ? 'Registrazione dalla landing' : 'Richiesta di attivazione'} del {dateTime(c.origin.at)} · {c.origin.contactName} <span className="faint">{c.origin.email}</span>
                </div>
                {c.origin.message ? <div className="muted">Messaggio: «{c.origin.message}»</div> : null}
                {c.origin.termsAcceptedAt ? <div className="muted">Condizioni e privacy accettate il {dateTime(c.origin.termsAcceptedAt)} · novità: {c.origin.marketing ? 'sì' : 'no'}</div> : null}
              </>
            ) : (
              <div className="muted">Creata da te nella console.</div>
            )}
            <div className="muted">{c.promoter ? `Presentata da ${c.promoter.name} (codice ${c.promoter.code})` : 'Nessun promotore.'}</div>
          </div>
          {c.empty && !c.archived ? <DemoDataBox companyId={c.id} onDone={() => void qc.invalidateQueries({ queryKey: ['platform'] })} /> : null}
          {!c.archived ? <DemoMenuRecipesBox companyId={c.id} onDone={() => void qc.invalidateQueries({ queryKey: ['platform'] })} /> : null}
        </div>
      )}
    </Drawer>
  )
}

/** NUOVO (D42) — dati di esempio per un'azienda vuota (es. l'account dimostrativo per i revisori di Claude e ChatGPT). */
function DemoDataBox({ companyId, onDone }: { companyId: string; onDone: () => void }) {
  const toast = useToast()
  const [ask, setAsk] = useState(false)
  const [busy, setBusy] = useState(false)
  return (
    <>
      <div className="section-title">Dati di esempio</div>
      <p className="small muted" style={{ margin: 0 }}>
        L’azienda è vuota. Puoi riempirla con un listino di esempio (24 prodotti, 7 ricette tra pizze, primi e semilavorati, prezzi in menu e costi fissi): serve per le demo e per
        l’account di prova dei revisori dell’Assistente AI. Non usarlo per un cliente vero.
      </p>
      {!ask ? (
        <div>
          <button className="btn sm" onClick={() => setAsk(true)}>
            Riempi con dati di esempio
          </button>
        </div>
      ) : (
        <div className="row wrap" style={{ gap: 8 }}>
          <span className="small">Confermi? I dati si potranno poi modificare o archiviare come tutti gli altri.</span>
          <button className="btn sm" disabled={busy} onClick={() => setAsk(false)}>
            Annulla
          </button>
          <button
            className="btn sm primary"
            disabled={busy}
            onClick={async () => {
              setBusy(true)
              try {
                const r = await api.post<{ products: number; recipes: number; skipped: string[] }>(`/platform/companies/${companyId}/demo-data`, {})
                toast(`Creati ${r.products} prodotti e ${r.recipes} ricette.${r.skipped.length ? ` Saltato: ${r.skipped.join(', ')} (non incluso nella licenza).` : ''}`)
                setAsk(false)
                onDone()
              } catch (e) {
                toast(errorMessage(e), 'err')
              } finally {
                setBusy(false)
              }
            }}
          >
            {busy ? <span className="spinner" /> : null} Sì, riempi
          </button>
        </div>
      )}
    </>
  )
}

/** NUOVO (D45) — 16 ricette di prova per i menu degustazione (solo aggiunte: prodotti con lo stesso nome riusati, ricette già presenti saltate). */
function DemoMenuRecipesBox({ companyId, onDone }: { companyId: string; onDone: () => void }) {
  const toast = useToast()
  const [ask, setAsk] = useState(false)
  const [busy, setBusy] = useState(false)
  const [askDel, setAskDel] = useState(false)
  const remove = async () => {
    setBusy(true)
    try {
      const r = await api.del<{ deleted: number; archived: number; kept: string[]; products: number }>(`/platform/companies/${companyId}/demo-menu-recipes`)
      toast(
        `Eliminate ${r.deleted} ricette di prova e ${r.products} prodotti di prova.` +
          (r.archived ? ` ${r.archived} archiviate perché già usate (menu, comande o vendite).` : '') +
          (r.kept.length ? ` Lasciate ${r.kept.length} modificate dal cliente: ${r.kept.join(', ')}.` : ''),
      )
      setAskDel(false)
      onDone()
    } catch (e) {
      toast(errorMessage(e), 'err')
    } finally {
      setBusy(false)
    }
  }
  return (
    <>
      <div className="section-title">Ricette di prova per i menu</div>
      <p className="small muted" style={{ margin: 0 }}>
        Aggiunge 16 ricette attive (4 antipasti, 4 primi, 4 secondi, 4 dessert) con porzioni e prezzo in menu, e i prodotti che mancano con un prezzo di esempio. Non cancella e non modifica nulla:
        i prodotti con lo stesso nome vengono riusati, le ricette già presenti saltate. Solo per aziende di prova.
      </p>
      {askDel ? (
        <div className="alert warn" style={{ display: 'block' }}>
          <div className="small" style={{ marginBottom: 8 }}>
            Elimina le 16 ricette di prova <strong>rimaste come create</strong> e i prodotti di prova con il solo prezzo di esempio non usati altrove. Le ricette che il cliente ha modificato restano; quelle già usate nel
            menu, nelle comande o nelle vendite vengono archiviate. Le ricette e i prodotti del cliente non vengono toccati.
          </div>
          <div className="row wrap" style={{ gap: 8 }}>
            <button className="btn sm" disabled={busy} onClick={() => setAskDel(false)}>
              Annulla
            </button>
            <button className="btn sm danger" disabled={busy} onClick={() => void remove()}>
              {busy ? <span className="spinner" /> : null} Sì, elimina le ricette di prova
            </button>
          </div>
        </div>
      ) : !ask ? (
        <div className="row wrap" style={{ gap: 8 }}>
          <button className="btn sm" onClick={() => setAsk(true)}>
            Aggiungi le ricette di prova
          </button>
          <button className="btn sm ghost" onClick={() => setAskDel(true)}>
            <Icon name="trash" /> Elimina le ricette di prova
          </button>
        </div>
      ) : (
        <div className="row wrap" style={{ gap: 8 }}>
          <span className="small">Confermi? È un’azienda di prova?</span>
          <button className="btn sm" disabled={busy} onClick={() => setAsk(false)}>
            Annulla
          </button>
          <button
            className="btn sm primary"
            disabled={busy}
            onClick={async () => {
              setBusy(true)
              try {
                const r = await api.post<{ products: number; reused: number; recipes: number; skipped: string[] }>(`/platform/companies/${companyId}/demo-menu-recipes`, {})
                toast(`Create ${r.recipes} ricette e ${r.products} prodotti (${r.reused} già presenti riusati).${r.skipped.length ? ` Già presenti: ${r.skipped.length}.` : ''}`)
                setAsk(false)
                onDone()
              } catch (e) {
                toast(errorMessage(e), 'err')
              } finally {
                setBusy(false)
              }
            }}
          >
            {busy ? <span className="spinner" /> : null} Sì, aggiungi
          </button>
        </div>
      )}
    </>
  )
}

/** «Dati del locale» in Impostazioni, per il titolare. */
export function LocaleDataCard() {
  const qc = useQueryClient()
  const toast = useToast()
  const q = useQuery({ queryKey: ['company-current'], queryFn: () => api.get<{ id: string; name: string; profile: CompanyProfileData }>('/companies/current') })
  const [v, setV] = useState<Form | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    if (q.data && !v) setV(toForm(q.data.name, q.data.profile))
  }, [q.data, v])
  return (
    <form
      className="card"
      onSubmit={async (e) => {
        e.preventDefault()
        if (!v) return
        setErrors({})
        setBusy(true)
        try {
          await api.patch('/companies/current', v)
          await qc.invalidateQueries({ queryKey: ['me'] })
          await qc.invalidateQueries({ queryKey: ['company-current'] })
          toast('Dati del locale salvati.')
        } catch (err) {
          setErrors(fieldErrors(err))
          toast(errorMessage(err), 'err')
        } finally {
          setBusy(false)
        }
      }}
    >
      <div className="card-head">
        <h2>Dati del locale</h2>
      </div>
      <div className="card-body stack">
        {q.error ? <ErrorBox error={q.error} /> : !v ? <Skeleton /> : (
          <>
            <ProfileFields v={v} set={setV} errors={errors} idp="ld" />
            <p className="small faint">Servono a Ricetta Quadra per contattarti. Non compaiono nel menu digitale.</p>
            <div>
              <button className="btn primary" disabled={busy}>
                {busy ? <span className="spinner" /> : null} Salva
              </button>
            </div>
          </>
        )}
      </div>
    </form>
  )
}
