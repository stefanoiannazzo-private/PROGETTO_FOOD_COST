'use client'

import Link from 'next/link'
import { useEffect, useState } from 'react'
import { BrandLogo } from '@/components/Brand'
import { api } from '@/lib/api'
import { useQueryParam } from '@/lib/hooks'
import { tidyPromo, usePromoCheck } from '@/lib/promo'
import { errorMessage, Field, fieldErrors, Icon, PasswordInput, Skeleton } from '@/components/ui'
import { useSite } from '@/components/Landing'

/**
 * NUOVO — Richiesta di attivazione pubblica. Il link di un promotore (/registrati?promo=CODICE)
 * apre questa pagina con il codice già compilato; la richiesta arriva al superadmin che la approva.
 */
function SignupRequestPage() {
  const fromLink = tidyPromo(useQueryParam('promo') ?? '')
  const [v, setV] = useState({ businessName: '', contactName: '', email: '', phone: '', city: '', password: '', passwordConfirm: '', message: '', promoCode: fromLink, website: '' })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState(false)
  const check = usePromoCheck(v.promoCode)
  // il codice del link arriva dopo il primo disegno: lo inseriamo appena c'è (se il campo è ancora vuoto)
  useEffect(() => {
    if (fromLink) setV((x) => (x.promoCode ? x : { ...x, promoCode: fromLink }))
  }, [fromLink])

  if (done) {
    return (
      <div className="auth-wrap">
        <div className="auth-card card card-body stack">
          <div className="auth-brand">
            <BrandLogo height={56} />
          </div>
          <h1>Richiesta inviata</h1>
          <p>
            Grazie {v.contactName.split(' ')[0]}! Abbiamo ricevuto la richiesta per <strong>{v.businessName}</strong>. Appena la attiviamo ti scriviamo a{' '}
            <strong>{v.email}</strong>: da quel momento entri con questa email e la password che hai scelto.
          </p>
          <Link className="btn" href="/accedi">
            Torna all’accesso
          </Link>
        </div>
      </div>
    )
  }

  const set = (k: keyof typeof v) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => setV({ ...v, [k]: e.target.value })

  return (
    <div className="auth-wrap">
      <form
        className="auth-card card card-body stack"
        onSubmit={async (e) => {
          e.preventDefault()
          setBusy(true)
          setError('')
          setErrors({})
          // NUOVO (D40): password scelta subito, controllo che le due coincidano prima di inviare
          if (v.password !== v.passwordConfirm) {
            setErrors({ passwordConfirm: 'Le due password non coincidono.' })
            setBusy(false)
            return
          }
          try {
            await api.post('/public/signup-requests', { ...v, promoCode: v.promoCode.trim() || null, phone: v.phone.trim() || null, city: v.city.trim() || null, message: v.message.trim() || null })
            setDone(true)
          } catch (err) {
            const f = fieldErrors(err)
            setErrors(f)
            if (!Object.keys(f).length) setError(errorMessage(err))
          } finally {
            setBusy(false)
          }
        }}
      >
        <div className="auth-brand">
          <BrandLogo height={56} />
        </div>
        <h1>Prova Ricetta Quadra</h1>
        <p className="muted" style={{ marginTop: -6 }}>
          Lascia i dati del tuo locale e scegli la password: appena attiviamo l’account ti avvisiamo per email e puoi entrare.
        </p>
        {error ? (
          <div className="alert err" role="alert">
            {error}
          </div>
        ) : null}
        <Field label="Nome del locale" htmlFor="su-biz" required error={errors.businessName}>
          <input id="su-biz" className="input" value={v.businessName} onChange={set('businessName')} required autoComplete="organization" />
        </Field>
        <Field label="Nome e cognome" htmlFor="su-name" required error={errors.contactName}>
          <input id="su-name" className="input" value={v.contactName} onChange={set('contactName')} required autoComplete="name" />
        </Field>
        <Field label="Email" htmlFor="su-email" required error={errors.email}>
          <input id="su-email" type="email" className="input" value={v.email} onChange={set('email')} required autoComplete="email" />
        </Field>
        <div className="grid-2">
          <Field label="Password" htmlFor="su-rpw" required error={errors.password} hint="Almeno 10 caratteri">
            <PasswordInput id="su-rpw" className="input" autoComplete="new-password" value={v.password} onChange={set('password')} required minLength={10} />
          </Field>
          <Field label="Conferma password" htmlFor="su-rpw2" required error={errors.passwordConfirm}>
            <PasswordInput id="su-rpw2" className="input" autoComplete="new-password" value={v.passwordConfirm} onChange={set('passwordConfirm')} required minLength={10} />
          </Field>
        </div>
        <div className="grid-2">
          <Field label="Telefono" htmlFor="su-phone" error={errors.phone}>
            <input id="su-phone" type="tel" className="input" value={v.phone} onChange={set('phone')} autoComplete="tel" />
          </Field>
          <Field label="Città" htmlFor="su-city" error={errors.city}>
            <input id="su-city" className="input" value={v.city} onChange={set('city')} autoComplete="address-level2" />
          </Field>
        </div>
        <Field
          label="Codice promo"
          htmlFor="su-promo"
          error={errors.promoCode ?? (check.status === 'invalid' ? 'Codice non riconosciuto: controlla di averlo scritto giusto.' : undefined)}
          hint={check.status === 'valid' ? undefined : 'Facoltativo: il codice del collega che ti ha consigliato Ricetta Quadra.'}
        >
          <input
            id="su-promo"
            className="input mono"
            value={v.promoCode}
            onChange={(e) => setV({ ...v, promoCode: tidyPromo(e.target.value) })}
            autoCapitalize="characters"
            autoComplete="off"
            spellCheck={false}
            placeholder="es. MARIO24"
          />
          {check.status === 'valid' ? (
            <span className="small" style={{ color: 'var(--ok, #2f9a62)', display: 'inline-flex', gap: 4, alignItems: 'center', marginTop: 4 }}>
              <Icon name="check" size={14} /> Codice valido{check.official && check.official !== v.promoCode ? ` (${check.official})` : ''}
            </span>
          ) : null}
        </Field>
        <Field label="Messaggio" htmlFor="su-msg" error={errors.message}>
          <textarea id="su-msg" className="input" rows={3} value={v.message} onChange={set('message')} placeholder="Facoltativo: che tipo di locale hai, quando ci possiamo sentire…" />
        </Field>
        {/* trappola per i bot: nascosta alle persone */}
        <input type="text" name="website" value={v.website} onChange={set('website')} tabIndex={-1} autoComplete="off" aria-hidden="true" style={{ position: 'absolute', left: '-10000px', width: 1, height: 1, opacity: 0 }} />
        <button className="btn primary" type="submit" disabled={busy}>
          {busy ? <span className="spinner" /> : null} Invia la richiesta
        </button>
        <div className="row small" style={{ justifyContent: 'center' }}>
          Hai già un account?&nbsp;
          <Link className="link" href="/accedi">
            Accedi
          </Link>
        </div>
      </form>
    </div>
  )
}

/**
 * NUOVO — /registrati: se la registrazione automatica è aperta (console) si crea l'account e parte la prova
 * dopo la conferma dell'email; altrimenti resta la richiesta di attivazione che approva il superadmin.
 */
export default function SignupPage() {
  const site = useSite()
  if (!site.data) {
    return (
      <div className="auth-wrap">
        <div className="auth-card card card-body">
          <Skeleton rows={4} />
        </div>
      </div>
    )
  }
  return site.data.signupOpen ? <SelfSignup days={site.data.trialDays ?? 30} modules={site.data.modules.map((m) => m.label)} /> : <SignupRequestPage />
}

function SelfSignup({ days, modules }: { days: number; modules: string[] }) {
  const fromLink = tidyPromo(useQueryParam('promo') ?? '')
  const [v, setV] = useState({ businessName: '', contactName: '', city: '', email: '', phone: '', password: '', promoCode: fromLink, privacy: false, marketing: false, website: '' })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [sentTo, setSentTo] = useState('')
  const check = usePromoCheck(v.promoCode)
  useEffect(() => {
    if (fromLink) setV((x) => (x.promoCode ? x : { ...x, promoCode: fromLink }))
  }, [fromLink])
  const set = (k: keyof typeof v) => (e: React.ChangeEvent<HTMLInputElement>) => setV({ ...v, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value })
  const submit = async () => {
    setBusy(true)
    setError('')
    setErrors({})
    try {
      const r = await api.post<{ email: string }>('/public/signup', { ...v, city: v.city.trim() || null, promoCode: v.promoCode.trim() || null })
      setSentTo(r.email)
    } catch (e) {
      setErrors(fieldErrors(e))
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <div className="su-page">
      <aside className="su-side">
        <Link href="/" aria-label="Ricetta Quadra" className="su-logo">
          <BrandLogo height={40} />
        </Link>
        <h1>
          {days} giorni gratis,
          <br />
          tutti i servizi.
        </h1>
        <ul>
          {modules.map((m) => (
            <li key={m}>{m}</li>
          ))}
          <li>Nessuna carta di credito</li>
        </ul>
        <p className="su-quote">Alla fine della prova i tuoi dati restano: scegli la licenza e continui da dove eri rimasto.</p>
      </aside>
      <main className="su-main">
        {sentTo ? (
          <div className="stack">
            <h2>Controlla la tua email</h2>
            <div className="su-sent">
              <div className="su-ico">✉</div>
              <div>
                Abbiamo scritto a <strong>{sentTo}</strong>: apri il link per confermare e la prova parte subito. Il link vale 48 ore.
                <div className="small faint" style={{ marginTop: 6 }}>
                  Non la trovi? Guarda anche nello spam, oppure{' '}
                  <button type="button" className="link" style={{ background: 'none', border: 0, padding: 0, cursor: 'pointer' }} onClick={() => void submit()}>
                    inviala di nuovo
                  </button>
                  .
                </div>
              </div>
            </div>
          </div>
        ) : (
          <form
            className="stack"
            onSubmit={(e) => {
              e.preventDefault()
              void submit()
            }}
          >
            <div>
              <h2>Crea il tuo account</h2>
              <p className="muted" style={{ margin: '6px 0 0' }}>
                Hai già un account? <Link href="/accedi">Accedi</Link>
              </p>
            </div>
            <Field label="Nome del locale" htmlFor="su-b" error={errors.businessName}>
              <input id="su-b" className="input" autoComplete="organization" value={v.businessName} onChange={set('businessName')} placeholder="es. Pizzeria da Luigi" />
            </Field>
            <div className="grid-2">
              <Field label="Nome e cognome" htmlFor="su-n" error={errors.contactName}>
                <input id="su-n" className="input" autoComplete="name" value={v.contactName} onChange={set('contactName')} />
              </Field>
              <Field label="Città" htmlFor="su-c">
                <input id="su-c" className="input" autoComplete="address-level2" value={v.city} onChange={set('city')} />
              </Field>
            </div>
            <div className="grid-2">
              <Field label="Email" htmlFor="su-e" error={errors.email} hint="Ti mandiamo un link per confermarla">
                <input id="su-e" type="email" className="input" autoComplete="email" value={v.email} onChange={set('email')} />
              </Field>
              <Field label="Telefono" htmlFor="su-p" error={errors.phone}>
                <input id="su-p" type="tel" className="input" autoComplete="tel" value={v.phone} onChange={set('phone')} />
              </Field>
            </div>
            <Field label="Password" htmlFor="su-pw" error={errors.password} hint="Almeno 10 caratteri">
              <PasswordInput id="su-pw" className="input" autoComplete="new-password" value={v.password} onChange={set('password')} />
            </Field>
            <Field
              label="Codice promo (facoltativo)"
              htmlFor="su-promo"
              error={errors.promoCode ?? (check.status === 'invalid' ? 'Codice non riconosciuto: controlla di averlo scritto giusto.' : undefined)}
              hint={check.status === 'valid' ? undefined : 'Il codice del collega che ti ha consigliato Ricetta Quadra.'}
            >
              <input id="su-promo" className="input mono" value={v.promoCode} onChange={(e) => setV({ ...v, promoCode: e.target.value.toUpperCase() })} autoCapitalize="characters" />
              {check.status === 'valid' ? (
                <div className="small" style={{ color: 'var(--ok)', marginTop: 4 }}>
                  <Icon name="check" size={14} /> Codice valido
                </div>
              ) : null}
            </Field>
            <label className="checkbox" style={{ alignItems: 'flex-start' }}>
              <input type="checkbox" checked={v.privacy} onChange={set('privacy')} />
              <span>
                Ho letto e accetto le{' '}
                <a href="/condizioni" target="_blank" rel="noreferrer">
                  condizioni d’uso
                </a>{' '}
                e l’
                <a href="/privacy" target="_blank" rel="noreferrer">
                  informativa privacy
                </a>
              </span>
            </label>
            {errors.privacy ? <div className="small" style={{ color: 'var(--danger)' }}>{errors.privacy}</div> : null}
            <label className="checkbox">
              <input type="checkbox" checked={v.marketing} onChange={set('marketing')} /> Voglio ricevere novità e consigli da Ricetta Quadra (facoltativo)
            </label>
            <input type="text" name="website" value={v.website} onChange={set('website')} tabIndex={-1} autoComplete="off" aria-hidden="true" style={{ position: 'absolute', left: '-10000px', width: 1, height: 1, opacity: 0 }} />
            {error && !Object.keys(errors).length ? <div className="alert err">{error}</div> : null}
            <button className="btn primary su-submit" disabled={busy} type="submit">
              {busy ? <span className="spinner" /> : null} Crea l’account e inizia la prova
            </button>
          </form>
        )}
      </main>
    </div>
  )
}
