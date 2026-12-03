'use client'

/** NUOVO (D44) — console: registro delle email inviate negli ultimi 90 giorni (inviti, conferme, avvisi). */
import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { dateTime } from '@/lib/num'
import { PageHead } from '@/components/AppShell'
import { Empty, ErrorBox, Skeleton, useDebounced } from '@/components/ui'

interface Log {
  configured: boolean
  from: string
  week: { sent: number; failed: number }
  items: Array<{ id: string; to: string; subject: string; status: 'sent' | 'failed' | 'outbox'; error: string | null; at: string }>
}

const LABEL = { sent: 'Consegnata al server di posta', failed: 'Non partita', outbox: 'Non inviata (posta non configurata)' }

export default function MailLogPage() {
  const [text, setText] = useState('')
  const [status, setStatus] = useState('')
  const q = useDebounced(text, 250)
  const log = useQuery({ queryKey: ['platform', 'mail-log', q, status], queryFn: () => api.get<Log>('/platform/mail-log', { q, status: status || undefined }) })
  return (
    <>
      <PageHead title="Email inviate" sub="Ogni email che il portale prova a mandare, negli ultimi 90 giorni. «Consegnata» vuol dire accettata dal server di posta di Aruba: se il destinatario non la trova, di solito è nello Spam." />
      {log.data ? (
        <div className="grid-3" style={{ marginBottom: 14 }}>
          <div className="card">
            <div className="card-body">
              <div className="muted small">Server di posta</div>
              <strong>{log.data.configured ? `attivo · mittente ${log.data.from}` : 'non configurato'}</strong>
            </div>
          </div>
          <div className="card">
            <div className="card-body">
              <div className="muted small">Consegnate negli ultimi 7 giorni</div>
              <strong>{log.data.week.sent}</strong>
            </div>
          </div>
          <div className="card">
            <div className="card-body">
              <div className="muted small">Non partite negli ultimi 7 giorni</div>
              <strong style={{ color: log.data.week.failed ? 'var(--err)' : undefined }}>{log.data.week.failed}</strong>
            </div>
          </div>
        </div>
      ) : null}
      <div className="row wrap" style={{ gap: 8, marginBottom: 12 }}>
        <input className="input" type="search" placeholder="Cerca per indirizzo email" value={text} onChange={(e) => setText(e.target.value)} aria-label="Cerca per indirizzo" style={{ maxWidth: 360 }} />
        <select className="input" value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Esito" style={{ width: 'auto' }}>
          <option value="">Tutti gli esiti</option>
          <option value="sent">Consegnate</option>
          <option value="failed">Non partite</option>
          <option value="outbox">Non inviate</option>
        </select>
      </div>
      {log.error ? <ErrorBox error={log.error} retry={() => log.refetch()} /> : null}
      {!log.data ? (
        <Skeleton rows={6} />
      ) : log.data.items.length === 0 ? (
        <Empty title="Nessuna email">Le email compaiono qui da quando è attivo il registro (3 dicembre 2026).</Empty>
      ) : (
        <div className="table-wrap card">
          <table className="table">
            <thead>
              <tr>
                <th>Quando</th>
                <th>A</th>
                <th>Oggetto</th>
                <th>Esito</th>
              </tr>
            </thead>
            <tbody>
              {log.data.items.map((m) => (
                <tr key={m.id}>
                  <td className="small">{dateTime(m.at)}</td>
                  <td data-mtitle>{m.to}</td>
                  <td>{m.subject}</td>
                  <td>
                    <span className={`badge ${m.status === 'sent' ? 'ok' : m.status === 'failed' ? 'err' : ''}`}>{LABEL[m.status]}</span>
                    {m.error ? <div className="small faint">{m.error}</div> : null}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  )
}
