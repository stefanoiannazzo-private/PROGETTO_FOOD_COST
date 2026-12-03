'use client'

/** NUOVO (D43) — Agenda: il giorno con pranzo e cena, posti occupati, prenotazioni e settimana a colpo d'occhio. */
import { useMemo, useState } from 'react'
import Link from 'next/link'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { todayIso } from '@/lib/num'
import { useCan, useMe } from '@/lib/session'
import { useQuickAction } from '@/lib/quick'
import { PageHead } from '@/components/AppShell'
import { AgendaSettingsDrawer, Needs, ReservationDrawer, STATUS_LABELS, customerName, type AgendaSettings, type Reservation } from '@/components/Agenda'
import { Empty, ErrorBox, Icon, Skeleton, errorMessage, useToast } from '@/components/ui'

interface Day {
  date: string
  settings: AgendaSettings
  services: Array<{
    service: 'lunch' | 'dinner'
    label: string
    from: string
    to: string
    seats: number
    booked: number
    closed: boolean
  }>
  reservations: Reservation[]
}

interface Range {
  seats: { lunch: number; dinner: number }
  closed: string[]
  days: Record<string, Partial<Record<'lunch' | 'dinner', { people: number; reservations: number }>>>
}

const addDays = (iso: string, n: number) => {
  const d = new Date(`${iso}T12:00:00`)
  d.setDate(d.getDate() + n)
  return d.toISOString().slice(0, 10)
}
const weekStart = (iso: string) => {
  const d = new Date(`${iso}T12:00:00`)
  return addDays(iso, -((d.getDay() + 6) % 7))
}
const longDate = (iso: string) =>
  new Date(`${iso}T12:00:00`).toLocaleDateString('it-IT', {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
  })
const shortDay = (iso: string) =>
  new Date(`${iso}T12:00:00`).toLocaleDateString('it-IT', {
    weekday: 'short',
    day: 'numeric',
  })

export default function AgendaPage() {
  const can = useCan()
  const me = useMe()
  const qc = useQueryClient()
  const toast = useToast()
  const [date, setDate] = useState(todayIso())
  const [edit, setEdit] = useState<Reservation | null | 'new'>(null)
  const [settings, setSettings] = useState(false)
  const [showCancelled, setShowCancelled] = useState(false)
  const day = useQuery({
    queryKey: ['agenda', 'day', date],
    queryFn: () => api.get<Day>('/agenda/day', { date }),
  })
  const ws = weekStart(date)
  const week = useQuery({
    queryKey: ['agenda', 'range', ws],
    queryFn: () => api.get<Range>('/agenda/range', { from: ws, to: addDays(ws, 6) }),
  })
  useQuickAction('nuova-prenotazione', () => setEdit('new'))
  const isAdmin = me.data?.role === 'admin' || !!me.data?.user?.isPlatformAdmin
  const refresh = () => qc.invalidateQueries({ queryKey: ['agenda'] })

  const status = async (r: Reservation, s: Reservation['status']) => {
    try {
      await api.patch(`/agenda/reservations/${r.id}`, { status: s })
      refresh()
    } catch (e) {
      toast(errorMessage(e), 'err')
    }
  }

  const groups = useMemo(() => {
    const list = (day.data?.reservations ?? []).filter((r) => showCancelled || r.status !== 'cancelled')
    return (['lunch', 'dinner'] as const).map((s) => ({
      service: s,
      items: list.filter((r) => r.service === s),
    }))
  }, [day.data, showCancelled])
  const cancelled = (day.data?.reservations ?? []).filter((r) => r.status === 'cancelled').length

  return (
    <>
      <PageHead
        title="Agenda"
        sub="Prenotazioni di pranzo e cena con i posti disponibili."
        actions={
          <>
            <Link className="btn" href="/clienti">
              <Icon name="users" /> Clienti
            </Link>
            {isAdmin ? (
              <button className="btn" onClick={() => setSettings(true)}>
                <Icon name="settings" /> Orari e posti
              </button>
            ) : null}
            {can('agenda.manage') ? (
              <button className="btn primary" onClick={() => setEdit('new')}>
                <Icon name="plus" /> Prenotazione
              </button>
            ) : null}
          </>
        }
      />

      <div className="card ag-head">
        <div className="card-body stack">
          <div className="row wrap" style={{ gap: 8 }}>
            <button className="btn icon ag-prev" aria-label="Giorno prima" onClick={() => setDate(addDays(date, -1))}>
              <Icon name="chevron" />
            </button>
            <input className="input" type="date" value={date} onChange={(e) => e.target.value && setDate(e.target.value)} aria-label="Giorno" style={{ width: 'auto' }} />
            <button className="btn icon ag-next" aria-label="Giorno dopo" onClick={() => setDate(addDays(date, 1))}>
              <Icon name="chevron" />
            </button>
            <strong className="ag-date">{longDate(date)}</strong>
            {date !== todayIso() ? (
              <button className="btn ghost sm" onClick={() => setDate(todayIso())}>
                Oggi
              </button>
            ) : null}
          </div>
          <div className="ag-week" role="group" aria-label="Settimana">
            {Array.from({ length: 7 }, (_, i) => addDays(ws, i)).map((d) => {
              const w = week.data?.days[d]
              const people = (w?.lunch?.people ?? 0) + (w?.dinner?.people ?? 0)
              return (
                <button key={d} type="button" className="ag-day" aria-pressed={d === date} onClick={() => setDate(d)}>
                  <span className="small">{shortDay(d)}</span>
                  <span className="ag-day-n">
                    {people ? (
                      <>
                        {people}
                        <span className="ag-day-u"> pers.</span>
                      </>
                    ) : (
                      '—'
                    )}
                  </span>
                </button>
              )
            })}
          </div>
        </div>
      </div>

      {day.error ? <ErrorBox error={day.error} retry={() => day.refetch()} /> : null}
      {!day.data ? (
        <Skeleton rows={6} />
      ) : (
        <>
          <div className="ag-services">
            {day.data.services.map((s) => {
              const pct = s.seats ? Math.min(100, Math.round((s.booked / s.seats) * 100)) : 0
              return (
                <div key={s.service} className="card">
                  <div className="card-body stack tight">
                    <div className="row between">
                      <span className="muted">
                        {s.label} {s.from}–{s.to}
                      </span>
                      {s.closed ? <span className="badge">chiuso</span> : null}
                    </div>
                    <div className="ag-seats">
                      {s.booked}
                      <span className="muted"> / {s.seats ? `${s.seats} posti` : 'posti non impostati'}</span>
                    </div>
                    {s.seats ? (
                      <div
                        className={`ag-bar ${pct >= 100 ? 'full' : pct >= 85 ? 'warn' : ''}`}
                        role="progressbar"
                        aria-valuenow={s.booked}
                        aria-valuemax={s.seats}
                        aria-label={`${s.label}: posti occupati`}
                      >
                        <span style={{ width: `${pct}%` }} />
                      </div>
                    ) : null}
                    {s.seats ? <span className="small faint">{s.booked >= s.seats ? 'Al completo' : `Restano ${s.seats - s.booked} posti`}</span> : null}
                  </div>
                </div>
              )
            })}
          </div>

          {day.data.reservations.length === 0 ? (
            <Empty
              title="Nessuna prenotazione per questo giorno"
              action={
                can('agenda.manage') ? (
                  <button className="btn primary" onClick={() => setEdit('new')}>
                    Aggiungi una prenotazione
                  </button>
                ) : undefined
              }
            >
              Le prenotazioni di pranzo e cena compaiono qui, con allergie ed esigenze dei clienti.
            </Empty>
          ) : (
            <div className="stack">
              {groups.map((g) =>
                g.items.length ? (
                  <div key={g.service} className="stack tight">
                    <div className="section-title">{g.service === 'lunch' ? 'Pranzo' : 'Cena'}</div>
                    <div className="card ag-list">
                      {g.items.map((r) => (
                        <div key={r.id} className={`ag-row ${r.status}`}>
                          <button
                            type="button"
                            className="ag-row-main"
                            onClick={() => can('agenda.manage') && setEdit(r)}
                            aria-label={`Apri la prenotazione di ${customerName(r.customer)} alle ${r.time}`}
                          >
                            <span className="ag-time">{r.time}</span>
                            <span className="grow">
                              <span className="ag-name">
                                {customerName(r.customer)} · {r.people}
                              </span>
                              <span className="small muted ag-sub">
                                {[
                                  r.customer?.phone,
                                  r.deposit ? `caparra${r.depositAmount ? ` ${Number(r.depositAmount).toLocaleString('it-IT')} €` : ''}` : null,
                                  r.customer?.visits ? `${r.customer.visits} ${r.customer.visits === 1 ? 'visita' : 'visite'}` : null,
                                  r.notes,
                                ]
                                  .filter(Boolean)
                                  .join(' · ')}
                              </span>
                              <Needs r={r} />
                            </span>
                          </button>
                          <div className="ag-actions">
                            {r.overCapacity ? <span className="badge warn">oltre i posti</span> : null}
                            {r.status !== 'confirmed' ? <span className={`badge ${r.status === 'arrived' ? 'ok' : r.status === 'no_show' ? 'err' : ''}`}>{STATUS_LABELS[r.status]}</span> : null}
                            {can('agenda.manage') && r.status === 'confirmed' ? (
                              <>
                                <button className="btn sm" onClick={() => void status(r, 'arrived')}>
                                  Arrivati
                                </button>
                                <button className="btn sm ghost" onClick={() => void status(r, 'no_show')}>
                                  Non venuti
                                </button>
                              </>
                            ) : null}
                            {can('agenda.manage') && r.status !== 'confirmed' ? (
                              <button className="btn sm ghost" onClick={() => void status(r, 'confirmed')}>
                                Ripristina
                              </button>
                            ) : null}
                          </div>
                        </div>
                      ))}
                    </div>
                  </div>
                ) : null,
              )}
              {cancelled ? (
                <button className="btn ghost sm" style={{ alignSelf: 'flex-start' }} onClick={() => setShowCancelled(!showCancelled)}>
                  {showCancelled ? 'Nascondi le annullate' : `Mostra le annullate (${cancelled})`}
                </button>
              ) : null}
            </div>
          )}
        </>
      )}

      {edit ? <ReservationDrawer date={date} initial={edit === 'new' ? null : edit} onClose={() => setEdit(null)} onSaved={refresh} /> : null}
      {settings && day.data ? <SettingsLoader onClose={() => setSettings(false)} onSaved={refresh} /> : null}
    </>
  )
}

function SettingsLoader({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const q = useQuery({
    queryKey: ['agenda', 'settings'],
    queryFn: () => api.get<AgendaSettings>('/agenda/settings'),
  })
  if (!q.data) return null
  return <AgendaSettingsDrawer initial={q.data} onClose={onClose} onSaved={onSaved} />
}
