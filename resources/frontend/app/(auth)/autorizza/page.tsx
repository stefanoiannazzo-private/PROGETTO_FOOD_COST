'use client'

/**
 * NUOVO (D41) — consenso per l'Assistente AI: Claude, ChatGPT o un'altra app MCP chiede di usare Ricetta Quadra.
 * La persona accede (se serve), sceglie il locale e consente o annulla; poi si torna all'app che ha chiesto.
 */
import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { BrandLogo } from '@/components/Brand'
import { api, ApiError } from '@/lib/api'
import { useQueryParam } from '@/lib/hooks'
import { errorMessage, Icon, Skeleton } from '@/components/ui'

interface ConsentInfo {
  id: string
  client: { name: string; uri: string | null; redirectHost: string }
  user: { name: string; email: string }
  companies: { id: string; name: string; role: string; roleLabel: string; available: boolean; reason: string | null }[]
  activeCompanyId: string | null
}

export default function AuthorizePage() {
  const r = useQueryParam('r')
  const q = useQuery({ queryKey: ['oauth-request', r], queryFn: () => api.get<ConsentInfo>(`/oauth/requests/${r}`), enabled: !!r, retry: false })
  const [companyId, setCompanyId] = useState<string>('')
  const [busy, setBusy] = useState<'' | 'ok' | 'no'>('')
  const [error, setError] = useState('')

  // senza accesso: prima si entra, poi si torna qui
  useEffect(() => {
    if (q.error instanceof ApiError && q.error.status === 401) {
      window.location.replace(`/accedi?next=${encodeURIComponent(`/autorizza?r=${r}`)}`)
    }
  }, [q.error, r])
  useEffect(() => {
    if (!q.data || companyId) return
    const ok = q.data.companies.filter((c) => c.available)
    const pick = ok.find((c) => c.id === q.data.activeCompanyId) ?? ok[0]
    if (pick) setCompanyId(pick.id)
  }, [q.data, companyId])

  const go = async (what: 'approve' | 'deny') => {
    setBusy(what === 'approve' ? 'ok' : 'no')
    setError('')
    try {
      const out = await api.post<{ redirect: string }>(`/oauth/requests/${r}/${what}`, what === 'approve' ? { companyId } : {})
      window.location.assign(out.redirect)
    } catch (e) {
      setError(errorMessage(e))
      setBusy('')
    }
  }

  const d = q.data
  const company = d?.companies.find((c) => c.id === companyId)
  return (
    <div className="auth-wrap">
      <div className="auth-card card card-body stack">
        <div className="auth-brand">
          <BrandLogo height={56} />
        </div>
        {!r ? (
          <div className="alert err">Collegamento non valido: ricomincia dall’app che vuoi collegare.</div>
        ) : q.error && !(q.error instanceof ApiError && q.error.status === 401) ? (
          <div className="alert err" role="alert">
            {errorMessage(q.error)}
          </div>
        ) : !d ? (
          <Skeleton rows={5} />
        ) : (
          <>
            <h1 style={{ marginBottom: 0 }}>Collegare {d.client.name}?</h1>
            <p className="muted" style={{ margin: 0 }}>
              <strong>{d.client.name}</strong> ({d.client.redirectHost}) chiede di usare Ricetta Quadra al posto tuo.
            </p>
            <div className="oa-box stack tight">
              <div className="oa-row">
                <Icon name="check" size={16} />
                <span>Cercare prodotti e ricette, vedere costi, prezzi e margini (solo quelli che vedi anche tu)</span>
              </div>
              <div className="oa-row">
                <Icon name="check" size={16} />
                <span>Fare simulazioni, per esempio «se il guanciale aumenta del 10%»</span>
              </div>
              <div className="oa-row">
                <Icon name="check" size={16} />
                <span>Creare ricette, registrare prezzi e caricare fatture, <strong>solo dopo la tua conferma</strong></span>
              </div>
              <div className="oa-row muted">
                <Icon name="lock" size={16} />
                <span>Non vedrà mai la tua password. Puoi scollegarlo quando vuoi da Impostazioni → Assistente AI.</span>
              </div>
            </div>
            {d.companies.length === 0 ? (
              <div className="alert err">Il tuo account non fa parte di nessun locale attivo.</div>
            ) : (
              <fieldset className="stack tight" style={{ border: 0, padding: 0, margin: 0 }}>
                <legend className="small" style={{ fontWeight: 600, marginBottom: 6 }}>
                  {d.companies.length > 1 ? 'Quale locale?' : 'Locale'}
                </legend>
                {d.companies.map((c) => (
                  <label key={c.id} className={`oa-company${c.available ? '' : ' off'}${companyId === c.id ? ' on' : ''}`}>
                    <input type="radio" name="company" value={c.id} checked={companyId === c.id} disabled={!c.available} onChange={() => setCompanyId(c.id)} />
                    <span className="grow">
                      <strong>{c.name}</strong>
                      <span className="small faint"> · {c.roleLabel}</span>
                      {c.reason ? <span className="small" style={{ display: 'block', color: 'var(--danger, #b42318)' }}>{c.reason}</span> : null}
                    </span>
                  </label>
                ))}
              </fieldset>
            )}
            {error ? (
              <div className="alert err" role="alert">
                {error}
              </div>
            ) : null}
            <div className="row" style={{ gap: 10, flexWrap: 'wrap' }}>
              <button className="btn primary" disabled={!company?.available || !!busy} onClick={() => go('approve')}>
                {busy === 'ok' ? <span className="spinner" /> : null} Consenti
              </button>
              <button className="btn" disabled={!!busy} onClick={() => go('deny')}>
                {busy === 'no' ? <span className="spinner" /> : null} Annulla
              </button>
            </div>
            <p className="small faint" style={{ margin: 0 }}>
              Accesso come {d.user.name} ({d.user.email}).{' '}
              <a
                className="link"
                href="#"
                onClick={async (e) => {
                  e.preventDefault()
                  await api.post('/auth/logout', {}).catch(() => null)
                  window.location.replace(`/accedi?next=${encodeURIComponent(`/autorizza?r=${r}`)}`)
                }}
              >
                Non sei tu?
              </a>
            </p>
          </>
        )}
      </div>
    </div>
  )
}
