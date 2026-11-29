'use client'

/**
 * NUOVO — Console → Incassi: periodi di licenza a pagamento con stato dell'incasso (a mano), totali, licenze in scadenza, CSV.
 */
import Link from 'next/link'
import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { date, euro } from '@/lib/num'
import { PageHead } from '@/components/AppShell'
import { ErrorBox, Icon, Skeleton, useToast, errorMessage } from '@/components/ui'
import { CompanyLicenseDrawer, PaymentControls, STATUS_LABEL, type Period } from '@/components/LicenseAdmin'

interface Data {
  data: Period[]
  totals: { paidThisMonth: number; toCollect: number; overdue: number; paidThisYear: number }
  expiring: Period[]
}

export default function PaymentsPage() {
  const qc = useQueryClient()
  const toast = useToast()
  const [status, setStatus] = useState('')
  const [search, setSearch] = useState('')
  const [company, setCompany] = useState<string | null>(null)
  const q = useQuery({ queryKey: ['platform', 'payments', status, search], queryFn: () => api.get<Data>(`/platform/licenses/payments?status=${status}&q=${encodeURIComponent(search)}`) })
  const refresh = () => qc.invalidateQueries({ queryKey: ['platform'] })
  const d = q.data
  const today = new Date().toISOString().slice(0, 10)
  return (
    <>
      <PageHead
        title="Incassi"
        sub="Le licenze a pagamento e il loro stato: DA PAGARE quando le assegni, poi PAGATO, SCADUTO o RINNOVATO. Lo cambi tu; il portale si blocca solo in base alla scadenza (più la tolleranza)."
        actions={
          <a className="btn" href={`/api/platform/licenses/payments?format=csv&status=${status}&q=${encodeURIComponent(search)}`}>
            <Icon name="download" /> Esporta CSV
          </a>
        }
      />
      {q.error ? <ErrorBox error={q.error} retry={() => q.refetch()} /> : null}
      {!d ? (
        <Skeleton rows={8} />
      ) : (
        <div className="stack loose">
          <div className="kpis">
            <div className="kpi">
              <div className="k-label">Incassato questo mese</div>
              <div className="k-value">{euro(String(d.totals.paidThisMonth))}</div>
            </div>
            <div className="kpi">
              <div className="k-label">Da incassare</div>
              <div className="k-value">{euro(String(d.totals.toCollect))}</div>
            </div>
            <div className="kpi">
              <div className="k-label">Scaduto non pagato</div>
              <div className="k-value" style={{ color: d.totals.overdue > 0 ? 'var(--danger)' : undefined }}>
                {euro(String(d.totals.overdue))}
              </div>
            </div>
            <div className="kpi">
              <div className="k-label">Incassato nell’anno</div>
              <div className="k-value">{euro(String(d.totals.paidThisYear))}</div>
            </div>
          </div>

          {d.expiring.length ? (
            <div className="card">
              <div className="card-head">
                <h2>In scadenza o appena scadute</h2>
                <span className="small faint">prossimi 15 giorni e ultimi 30, senza rinnovo</span>
              </div>
              <ul className="exp-list">
                {d.expiring.map((p) => (
                  <li key={p.id}>
                    <span className="grow">
                      <strong>{p.companyName}</strong> <span className="small faint">{p.planName}</span>
                      <span className="small" style={{ display: 'block', color: p.endsOn! < today ? 'var(--danger)' : undefined }}>
                        {p.endsOn! < today ? `scaduta il ${date(p.endsOn)}` : `scade il ${date(p.endsOn)}`}
                        {p.state === 'blocked' ? ' · bloccata' : p.state === 'grace' ? ' · in tolleranza' : ''}
                      </span>
                    </span>
                    {p.kind === 'paid' || p.kind === 'trial' ? (
                      <button
                        className="btn sm"
                        onClick={async () => {
                          if (p.kind === 'trial') {
                            setCompany(p.companyId)
                            return
                          }
                          try {
                            const r = await api.post<{ startsOn: string }>(`/platform/licenses/${p.id}/renew`)
                            toast(`${p.companyName}: rinnovata dal ${date(r.startsOn)}.`)
                            refresh()
                          } catch (e) {
                            toast(errorMessage(e), 'err')
                          }
                        }}
                      >
                        {p.kind === 'trial' ? 'Assegna licenza' : 'Rinnova'}
                      </button>
                    ) : null}
                    <button className="btn ghost sm" onClick={() => setCompany(p.companyId)}>
                      Apri
                    </button>
                  </li>
                ))}
              </ul>
            </div>
          ) : null}

          <div className="card">
            <div className="card-body row wrap" style={{ gap: 8 }}>
              <div className="seg">
                {[['', 'Tutti'], ...Object.entries(STATUS_LABEL)].map(([k, l]) => (
                  <button key={k} type="button" aria-pressed={status === k} onClick={() => setStatus(k ?? '')}>
                    {l}
                  </button>
                ))}
              </div>
              <input className="input" style={{ maxWidth: 260 }} placeholder="Cerca azienda" value={search} onChange={(e) => setSearch(e.target.value)} />
            </div>
            {d.data.length === 0 ? (
              <div className="card-body muted small">Nessuna licenza a pagamento{status ? ' in questo stato' : ''}. Le assegni da «Aziende» → Licenza.</div>
            ) : (
              <div className="table-wrap">
                <table className="table">
                  <thead>
                    <tr>
                      <th>Azienda</th>
                      <th>Licenza</th>
                      <th>Periodo</th>
                      <th className="num">Totale</th>
                      <th>Incasso</th>
                    </tr>
                  </thead>
                  <tbody>
                    {d.data.map((p) => (
                      <tr key={p.id}>
                        <td>
                          <button className="link" style={{ background: 'none', border: 0, padding: 0, fontWeight: 600, cursor: 'pointer' }} onClick={() => setCompany(p.companyId)}>
                            {p.companyName}
                          </button>
                        </td>
                        <td className="small">{p.planName}</td>
                        <td className="small">
                          {date(p.startsOn)} → {date(p.endsOn)}
                        </td>
                        <td className="num">
                          <strong>{euro(p.total)}</strong>
                          <div className="small faint">{euro(p.price)} + IVA</div>
                        </td>
                        <td>
                          <PaymentControls p={p} onSaved={refresh} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>
          <p className="small faint">
            Le licenze si assegnano e si rinnovano anche dall’elenco <Link href="/piattaforma">Aziende</Link>.
          </p>
        </div>
      )}
      {company ? <CompanyLicenseDrawer companyId={company} onClose={() => setCompany(null)} /> : null}
    </>
  )
}
