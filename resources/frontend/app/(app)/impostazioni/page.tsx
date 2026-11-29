'use client'

import { useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { useCan, useMe } from '@/lib/session'
import { useQuery } from '@tanstack/react-query'
import { date, euro } from '@/lib/num'
import type { License } from '@/lib/session'
import { PageHead } from '@/components/AppShell'
import { errorMessage, Field, fieldErrors, useToast, PasswordInput } from '@/components/ui'

export default function SettingsPage() {
  const { data: me } = useMe()
  const can = useCan()
  const qc = useQueryClient()
  const toast = useToast()
  const [company, setCompany] = useState(me?.company?.name ?? '')
  const [pw, setPw] = useState({ currentPassword: '', newPassword: '' })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [newCompany, setNewCompany] = useState('')
  return (
    <>
      <PageHead title="Impostazioni" />
      {/* NUOVO: licenza dell'azienda */}
      {me?.company && !me.serviceDevice ? <MyLicense /> : null}
      <div className="stack loose" style={{ maxWidth: 720 }}>
        <div className="card">
          <div className="card-head">
            <h2>Convenzioni di calcolo</h2>
          </div>
          <div className="card-body stack small">
            <p>Valuta: euro. Tutti i prezzi, le tariffe e i costi sono intesi al netto dell’IVA, come inseriti.</p>
            <p>Numeri in formato italiano: virgola per i decimali, punto per le migliaia (es. 1.250,50).</p>
            <p>Il “Costo di produzione” somma ingredienti, energia e manodopera configurati; non comprende costi generali, ammortamenti o margini.</p>
          </div>
        </div>
        {can('users.manage') ? (
          <form
            className="card"
            onSubmit={async (e) => {
              e.preventDefault()
              try {
                await api.patch('/companies/current', { name: company })
                await qc.invalidateQueries({ queryKey: ['me'] })
                toast('Nome azienda aggiornato.')
              } catch (err) {
                toast(errorMessage(err), 'err')
              }
            }}
          >
            <div className="card-head">
              <h2>Azienda</h2>
            </div>
            <div className="card-body row">
              <input className="input grow" value={company} onChange={(e) => setCompany(e.target.value)} aria-label="Nome azienda" />
              <button className="btn primary">Salva</button>
            </div>
          </form>
        ) : null}
        <form
          className="card"
          onSubmit={async (e) => {
            e.preventDefault()
            setErrors({})
            try {
              await api.post('/auth/password/change', pw)
              setPw({ currentPassword: '', newPassword: '' })
              toast('Password aggiornata; le altre sessioni sono state chiuse.')
            } catch (err) {
              setErrors(fieldErrors(err))
              toast(errorMessage(err), 'err')
            }
          }}
        >
          <div className="card-head">
            <h2>Cambia password</h2>
          </div>
          <div className="card-body stack">
            <div className="grid-2">
              <Field label="Password attuale" htmlFor="pw-c" error={errors.currentPassword}>
                <PasswordInput id="pw-c" className="input" autoComplete="current-password" value={pw.currentPassword} onChange={(e) => setPw({ ...pw, currentPassword: e.target.value })} />
              </Field>
              <Field label="Nuova password" htmlFor="pw-n" hint="Almeno 10 caratteri" error={errors.newPassword}>
                <PasswordInput id="pw-n" className="input" autoComplete="new-password" value={pw.newPassword} onChange={(e) => setPw({ ...pw, newPassword: e.target.value })} />
              </Field>
            </div>
            <div>
              <button className="btn primary">Aggiorna password</button>
            </div>
          </div>
        </form>
        {me?.user?.isPlatformAdmin ? (
          <form
            className="card"
            onSubmit={async (e) => {
              e.preventDefault()
              try {
                await api.post('/companies', { name: newCompany })
                setNewCompany('')
                await qc.invalidateQueries({ queryKey: ['me'] })
                toast('Azienda creata: la trovi nel selettore in alto.')
              } catch (err) {
                toast(errorMessage(err), 'err')
              }
            }}
          >
            <div className="card-head">
              <h2>Nuova azienda cliente</h2>
              <span className="faint small">amministrazione piattaforma</span>
            </div>
            <div className="card-body row">
              <input className="input grow" placeholder="Ragione sociale" value={newCompany} onChange={(e) => setNewCompany(e.target.value)} aria-label="Nome nuova azienda" />
              <button className="btn primary">Crea</button>
            </div>
          </form>
        ) : null}
      </div>
    </>
  )
}

/** NUOVO — la licenza dell'azienda: servizi inclusi, scadenza e (per il titolare) i periodi. */
function MyLicense() {
  const q = useQuery({
    queryKey: ['license'],
    queryFn: () =>
      api.get<{
        state: License
        graceDays: number
        modules: Array<{ key: string; label: string; description: string }>
        periods: Array<{ planName: string; kind: string; startsOn: string; endsOn: string | null; price: string; vatPercent: string; paymentStatus: string | null }>
      }>('/license'),
  })
  const d = q.data
  if (!d) return null
  const s = d.state
  const STATUS: Record<string, string> = { da_pagare: 'da pagare', pagato: 'pagato', scaduto: 'scaduto', rinnovato: 'rinnovato' }
  return (
    <div className="card" style={{ marginBottom: 16 }}>
      <div className="card-head">
        <h2>La tua licenza</h2>
        <span className={`badge ${s.status === 'active' ? 'ok' : s.status === 'expiring' ? 'warn' : s.status === 'none' ? '' : 'err'}`}>
          {s.status === 'active' ? 'attiva' : s.status === 'expiring' ? 'in scadenza' : s.status === 'grace' ? 'scaduta, in tolleranza' : s.status === 'blocked' ? 'scaduta' : 'non attiva'}
        </span>
      </div>
      <div className="card-body stack">
        <div>
          <strong>{s.planName ?? '—'}</strong>
          <span className="small muted">
            {s.endsOn ? ` · dal ${date(s.startsOn)} al ${date(s.endsOn)}` : s.startsOn ? ` · dal ${date(s.startsOn)}, senza scadenza` : ''}
            {s.nextStartsOn ? ` · rinnovata dal ${date(s.nextStartsOn)}` : ''}
          </span>
        </div>
        <ul className="plan-mods">
          {d.modules.map((m) => (
            <li key={m.key} className={s.modules.includes(m.key) ? 'on' : ''} title={m.description}>
              {s.modules.includes(m.key) ? '✓' : '✕'} {m.label}
              {!s.modules.includes(m.key) ? <span className="small faint"> — non incluso</span> : null}
            </li>
          ))}
        </ul>
        {d.periods.length ? (
          <details>
            <summary className="small">Storico della licenza</summary>
            <ul className="small" style={{ margin: '8px 0 0', paddingLeft: 18 }}>
              {d.periods.map((p, i) => (
                <li key={i}>
                  {p.planName}: {date(p.startsOn)} → {p.endsOn ? date(p.endsOn) : 'senza scadenza'}
                  {p.paymentStatus ? ` · ${euro(String(Number(p.price) * (1 + Number(p.vatPercent) / 100)))} IVA compresa · ${STATUS[p.paymentStatus]}` : ''}
                </li>
              ))}
            </ul>
          </details>
        ) : null}
        <p className="small faint" style={{ margin: 0 }}>Per rinnovare o aggiungere servizi contatta Ricetta Quadra dalla pagina Assistenza.</p>
      </div>
    </div>
  )
}
