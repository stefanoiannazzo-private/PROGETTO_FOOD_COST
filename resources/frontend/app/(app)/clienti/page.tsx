'use client'

/** NUOVO (D43) — Clienti: anagrafica dell'Agenda con lo storico delle prenotazioni (allergie ed esigenze per ogni visita). */
import { useState } from 'react'
import Link from 'next/link'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { date, dateTime } from '@/lib/num'
import { useCan } from '@/lib/session'
import { PageHead } from '@/components/AppShell'
import { CustomerDrawer, Needs, STATUS_LABELS, allergenLabel, customerName, type Customer, type Reservation } from '@/components/Agenda'
import { Confirm, Drawer, Empty, ErrorBox, Icon, Skeleton, errorMessage, useDebounced, useToast } from '@/components/ui'

export default function CustomersPage() {
  const can = useCan()
  const [text, setText] = useState('')
  const q = useDebounced(text, 200)
  const [open, setOpen] = useState<string | null>(null)
  const [create, setCreate] = useState(false)
  const list = useQuery({
    queryKey: ['customers', q],
    queryFn: () => api.get<{ items: Customer[] }>('/customers', { q, limit: 200 }),
  })

  return (
    <>
      <PageHead
        title="Clienti"
        sub="Chi prenota da te: contatti, allergie ed esigenze, storico delle visite."
        actions={
          <>
            <Link className="btn" href="/agenda">
              ← Agenda
            </Link>
            {can('agenda.manage') ? (
              <button className="btn primary" onClick={() => setCreate(true)}>
                <Icon name="plus" /> Nuovo cliente
              </button>
            ) : null}
          </>
        }
      />
      <div className="row" style={{ marginBottom: 12 }}>
        <input className="input" type="search" placeholder="Cerca per nome, cognome, telefono o email" value={text} onChange={(e) => setText(e.target.value)} aria-label="Cerca clienti" />
      </div>
      {list.error ? <ErrorBox error={list.error} retry={() => list.refetch()} /> : null}
      {!list.data ? (
        <Skeleton rows={6} />
      ) : list.data.items.length === 0 ? (
        <Empty title={q ? 'Nessun cliente trovato' : 'Ancora nessun cliente'}>
          {q ? 'Prova con il numero di telefono o una parte del cognome.' : 'I clienti si aggiungono da qui o direttamente quando inserisci una prenotazione in Agenda.'}
        </Empty>
      ) : (
        <div className="table-wrap card">
          <table className="table">
            <thead>
              <tr>
                <th>Cliente</th>
                <th>Telefono</th>
                <th>Email</th>
                <th>Allergie</th>
                <th className="num">Visite</th>
                <th>Ultima</th>
              </tr>
            </thead>
            <tbody>
              {list.data.items.map((c) => (
                <tr key={c.id}>
                  <td data-mtitle>
                    <button className="cell-link" onClick={() => setOpen(c.id)}>
                      {customerName(c)}
                    </button>
                  </td>
                  <td>{c.phone ?? '—'}</td>
                  <td>{c.email ?? '—'}</td>
                  <td>{[...c.allergies.map(allergenLabel), c.allergyNotes].filter(Boolean).join(', ') || '—'}</td>
                  <td className="num">{c.visits}</td>
                  <td>{c.lastVisit ? date(c.lastVisit) : '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {open ? <CustomerCard id={open} onClose={() => setOpen(null)} /> : null}
      {create ? <CustomerDrawer onClose={() => setCreate(false)} onSaved={(c) => setOpen(c.id)} /> : null}
    </>
  )
}

function CustomerCard({ id, onClose }: { id: string; onClose: () => void }) {
  const can = useCan()
  const qc = useQueryClient()
  const toast = useToast()
  const q = useQuery({
    queryKey: ['customers', 'one', id],
    queryFn: () => api.get<Customer & { history: Reservation[] }>(`/customers/${id}`),
  })
  const [edit, setEdit] = useState(false)
  const [erase, setErase] = useState(false)
  const [busy, setBusy] = useState(false)
  const c = q.data

  const doErase = async () => {
    setBusy(true)
    try {
      await api.del(`/customers/${id}`)
      await qc.invalidateQueries({ queryKey: ['customers'] })
      qc.invalidateQueries({ queryKey: ['agenda'] })
      toast('Dati del cliente cancellati.')
      onClose()
    } catch (e) {
      toast(errorMessage(e), 'err')
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <Drawer title={c ? customerName(c) : 'Cliente'} onClose={onClose} wide>
        {q.error ? <ErrorBox error={q.error} retry={() => q.refetch()} /> : null}
        {!c ? (
          <Skeleton rows={6} />
        ) : (
          <div className="stack">
            <div className="grid-2">
              <div>
                <div className="section-title">Contatti</div>
                <div>{c.phone ? <a href={`tel:${c.phone.replace(/\s+/g, '')}`}>{c.phone}</a> : '—'}</div>
                <div>{c.email ? <a href={`mailto:${c.email}`}>{c.email}</a> : '—'}</div>
              </div>
              <div>
                <div className="section-title">Privacy</div>
                <div className="small">
                  Consenso dato a voce
                  {c.privacyAt ? ` il ${date(c.privacyAt)}` : ''}.
                </div>
                <div className="small faint">{c.lastEmailAt ? `Ultima email: ${dateTime(c.lastEmailAt)}` : 'Nessuna email inviata.'}</div>
              </div>
            </div>
            {c.notes ? <div className="small">{c.notes}</div> : null}
            <div className="row wrap">
              {can('agenda.manage') ? (
                <button className="btn sm" onClick={() => setEdit(true)}>
                  <Icon name="edit" /> Modifica
                </button>
              ) : null}
              {can('agenda.manage') ? (
                <button className="btn sm ghost danger" onClick={() => setErase(true)}>
                  <Icon name="trash" /> Cancella i dati
                </button>
              ) : null}
            </div>
            <div className="section-title">Storico prenotazioni ({c.history.length})</div>
            {c.history.length === 0 ? (
              <div className="small faint">Nessuna prenotazione.</div>
            ) : (
              <div className="card ag-list">
                {c.history.map((r) => (
                  <div key={r.id} className={`ag-row ${r.status}`}>
                    <div className="ag-row-main static">
                      <span className="ag-time">{date(r.date)}</span>
                      <span className="grow">
                        <span className="ag-name">
                          {r.time} · {r.people} {r.people === 1 ? 'persona' : 'persone'}
                        </span>
                        <span className="small muted ag-sub">{[r.deposit ? 'caparra' : null, r.notes].filter(Boolean).join(' · ')}</span>
                        <Needs r={r} />
                      </span>
                    </div>
                    <div className="ag-actions">{r.status !== 'confirmed' ? <span className="badge">{STATUS_LABELS[r.status]}</span> : null}</div>
                  </div>
                ))}
              </div>
            )}
          </div>
        )}
      </Drawer>
      {edit && c ? <CustomerDrawer initial={c} onClose={() => setEdit(false)} onSaved={() => qc.invalidateQueries({ queryKey: ['customers'] })} /> : null}
      {erase && c ? (
        <Confirm
          title="Cancellare i dati del cliente?"
          message={`Si cancellano nome, contatti, allergie ed esigenze di ${customerName(c)}. Le sue prenotazioni restano solo come numeri (data, ora, persone), senza nome. Non si può annullare.`}
          confirmLabel="Cancella i dati"
          danger
          busy={busy}
          onConfirm={() => void doErase()}
          onCancel={() => setErase(false)}
        />
      ) : null}
    </>
  )
}
