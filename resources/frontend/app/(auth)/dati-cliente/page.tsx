'use client'

/** NUOVO (D43) — pagina pubblica «Cancella i miei dati», aperta dal pulsante nell'email di conferma della prenotazione. */
import { useState } from 'react'
import { useSearchParams } from 'next/navigation'
import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { BrandLogo } from '@/components/Brand'
import { Field, Skeleton, errorMessage } from '@/components/ui'

interface Info {
  restaurant: string
  city: string | null
  firstName: string
  reservations: number
  reasons: Array<{ value: string; label: string }>
}

export default function CustomerDataPage() {
  const token = useSearchParams().get('t') ?? ''
  const q = useQuery({
    queryKey: ['customer-data', token],
    queryFn: () => api.get<Info>(`/public/customer-data/${encodeURIComponent(token)}`),
    enabled: !!token,
    retry: false,
  })
  const [reason, setReason] = useState('')
  const [note, setNote] = useState('')
  const [sure, setSure] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [done, setDone] = useState<string | null>(null)

  const erase = async () => {
    setError('')
    if (!reason) return setError('Scegli il motivo.')
    if (!sure) return setError('Conferma che vuoi cancellare i tuoi dati.')
    setBusy(true)
    try {
      const r = await api.post<{ restaurant: string }>(`/public/customer-data/${encodeURIComponent(token)}/erase`, { reason, note: note.trim() || null, confirm: 'yes' })
      setDone(r.restaurant)
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="auth-wrap">
      <div className="auth-card stack">
        <BrandLogo height={34} />
        {done ? (
          <>
            <h1 style={{ fontSize: 22, margin: 0 }}>Dati cancellati</h1>
            <p className="muted" style={{ margin: 0 }}>
              {done} non ha più il tuo nome, i tuoi contatti né le informazioni sulle tue prenotazioni. Se in futuro prenoterai di nuovo, ti chiederanno i dati da capo.
            </p>
          </>
        ) : !token || q.error ? (
          <>
            <h1 style={{ fontSize: 22, margin: 0 }}>Link non valido</h1>
            <p className="muted" style={{ margin: 0 }}>
              I tuoi dati potrebbero essere già stati cancellati. Per qualsiasi dubbio contatta direttamente il locale.
            </p>
          </>
        ) : !q.data ? (
          <Skeleton rows={4} />
        ) : (
          <>
            <h1 style={{ fontSize: 22, margin: 0 }}>Cancella i tuoi dati</h1>
            <p className="muted" style={{ margin: 0 }}>
              Ciao {q.data.firstName}, {q.data.restaurant}
              {q.data.city ? ` (${q.data.city})` : ''} conserva il tuo nome, i tuoi contatti e le informazioni delle tue prenotazioni ({q.data.reservations}), comprese allergie ed esigenze.
              Confermando li cancella subito e per sempre.
            </p>
            <Field label="Perché vuoi cancellarli?" required htmlFor="cd-reason">
              <select id="cd-reason" className="input" value={reason} onChange={(e) => setReason(e.target.value)}>
                <option value="">— scegli —</option>
                {q.data.reasons.map((r) => (
                  <option key={r.value} value={r.value}>
                    {r.label}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Vuoi aggiungere qualcosa?" htmlFor="cd-note">
              <textarea id="cd-note" className="input" rows={2} maxLength={300} value={note} onChange={(e) => setNote(e.target.value)} />
            </Field>
            <label className="checkbox">
              <input type="checkbox" checked={sure} onChange={(e) => setSure(e.target.checked)} /> Sì, cancella i miei dati
            </label>
            {error ? (
              <div className="alert err" role="alert">
                {error}
              </div>
            ) : null}
            <button className="btn primary" style={{ width: '100%', justifyContent: 'center' }} disabled={busy} onClick={() => void erase()}>
              {busy ? <span className="spinner" /> : null} Conferma la cancellazione
            </button>
            <p className="small faint" style={{ margin: 0 }}>
              Le prenotazioni già fatte restano al locale solo come numeri (data, ora, persone), senza il tuo nome. Servizio fornito da Ricetta Quadra per conto del locale.
            </p>
          </>
        )}
      </div>
    </div>
  )
}
