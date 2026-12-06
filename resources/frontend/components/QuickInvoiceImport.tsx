'use client'

/**
 * NUOVO (D46) — Importazione rapida delle fatture: il sistema decide ogni riga (prodotto già noto, nuovo con categoria
 * proposta, omaggio, da ignorare) e tu confermi una volta. Le righe dubbie non vengono salvate: restano in sospeso
 * nella fattura, da controllare quando vuoi.
 */
import Link from 'next/link'
import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api, type AffectedRecipe } from '@/lib/api'
import { AffectedNotice, errorMessage, Icon, Skeleton, useToast } from './ui'

interface Plan {
  summary: { invoices: number; prices: number; new: number; ignored: number; free: number; held: number }
  held: Array<{ invoiceId: string; supplier: string; number: string; n: number; description: string; proposal: string; category: string | null; reasons: string[] }>
}

interface Result {
  invoices: number
  created: number
  prices: number
  ignored: number
  skipped: number
  held: number
  partial: Array<{ id: string; supplier: string; number: string; held: number }>
  withoutPrice: string[]
  errors: Array<{ id: string; supplier: string; number: string; message: string }>
  affectedRecipes: AffectedRecipe[]
}

export function QuickInvoiceImport({ ids, onClose }: { ids: string[]; onClose: () => void }) {
  const qc = useQueryClient()
  const toast = useToast()
  const plan = useQuery({ queryKey: ['invoice-quick-plan', ids], queryFn: () => api.post<Plan>('/supplier-invoices/quick/plan', { ids }), retry: false })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [done, setDone] = useState<Result | null>(null)
  const [showAll, setShowAll] = useState(false)

  const apply = async () => {
    setBusy(true)
    setError('')
    try {
      const r = await api.post<Result>('/supplier-invoices/quick/apply', { ids })
      setDone(r)
      toast(`${r.invoices} fatture importate: ${r.prices} prezzi registrati`)
      void qc.invalidateQueries({ queryKey: ['supplier-invoices'] })
      void qc.invalidateQueries({ queryKey: ['ingredients'] })
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  if (done) {
    return (
      <div className="card">
        <div className="card-body stack">
          <div className="alert ok">
            <Icon name="check" />
            <div>
              <strong>{done.invoices === 1 ? '1 fattura importata' : `${done.invoices} fatture importate`}.</strong> {done.prices} prezzi registrati · {done.created} prodotti nuovi · {done.ignored} righe ignorate
              {done.skipped ? ` · ${done.skipped} prezzi già presenti in quella data` : ''}.
            </div>
          </div>
          {done.held ? (
            <div className="alert warn">
              <Icon name="alert" />
              <div className="grow">
                <strong>{done.held === 1 ? '1 riga in sospeso' : `${done.held} righe in sospeso`}</strong>, non ancora salvate. Le trovi nelle fatture «Da controllare»:
                <ul style={{ margin: '6px 0 0', paddingLeft: 18 }}>
                  {done.partial.map((p) => (
                    <li key={p.id}>
                      <Link className="link" href={`/importazioni/fatture/${p.id}`}>
                        {p.supplier} n. {p.number}
                      </Link>{' '}
                      · {p.held} {p.held === 1 ? 'riga' : 'righe'}
                    </li>
                  ))}
                </ul>
              </div>
            </div>
          ) : null}
          {done.withoutPrice.length ? (
            <div className="alert warn">
              <Icon name="alert" />
              <div>Creati senza prezzo perché in omaggio: {done.withoutPrice.join(', ')}.</div>
            </div>
          ) : null}
          {done.errors.length ? (
            <div className="alert err">
              <div>
                Rimaste da abbinare a mano:{' '}
                {done.errors.map((x) => (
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
          <AffectedNotice recipes={done.affectedRecipes} />
          <div className="row wrap">
            <Link className="btn" href="/ingredienti?category=Da%20classificare">
              Prodotti da classificare
            </Link>
            <button className="btn" onClick={onClose}>
              Chiudi
            </button>
          </div>
        </div>
      </div>
    )
  }

  const p = plan.data
  const held = p?.held ?? []
  const visible = showAll ? held : held.slice(0, 12)
  return (
    <div className="card">
      <div className="card-head">
        <h2>Importazione rapida</h2>
        <button className="btn ghost icon sm" onClick={onClose} aria-label="Chiudi">
          <Icon name="x" />
        </button>
      </div>
      <div className="card-body stack">
        {plan.isLoading ? (
          <Skeleton rows={4} />
        ) : plan.error ? (
          <div className="alert err">{errorMessage(plan.error)}</div>
        ) : p ? (
          <>
            <p className="small muted" style={{ margin: 0 }}>
              {p.summary.invoices === 1 ? '1 fattura letta' : `${p.summary.invoices} fatture lette`}. I prodotti già noti si aggiornano, quelli nuovi si creano con formato e categoria proposti. Le righe dubbie non vengono salvate: restano da controllare nella fattura.
            </p>
            <div className="qi-metrics">
              <div>
                <span>Prezzi aggiornati</span>
                <b>{p.summary.prices}</b>
              </div>
              <div>
                <span>Prodotti nuovi</span>
                <b>{p.summary.new}</b>
              </div>
              <div>
                <span>Omaggi e ignorate</span>
                <b>{p.summary.free + p.summary.ignored}</b>
              </div>
              <div className={p.summary.held ? 'warn' : ''}>
                <span>Da controllare</span>
                <b>{p.summary.held}</b>
              </div>
            </div>
            {held.length ? (
              <div className="qi-held">
                <div className="small" style={{ fontWeight: 700, marginBottom: 6 }}>
                  Righe che restano in sospeso
                </div>
                {visible.map((h) => (
                  <div key={`${h.invoiceId}-${h.n}`} className="qi-row">
                    <div style={{ minWidth: 0 }}>
                      <div className="qi-desc">{h.description}</div>
                      <div className="small faint">
                        {h.supplier} n. {h.number} · {h.proposal}
                        {h.category ? ` · ${h.category}` : ''}
                      </div>
                    </div>
                    <div className="qi-reasons">
                      {h.reasons.map((r) => (
                        <span key={r} className="badge warn">
                          {r}
                        </span>
                      ))}
                    </div>
                  </div>
                ))}
                {held.length > visible.length ? (
                  <button className="btn sm ghost" onClick={() => setShowAll(true)}>
                    Mostra tutte ({held.length})
                  </button>
                ) : null}
              </div>
            ) : (
              <div className="alert ok">
                <Icon name="check" />
                <div>Nessuna riga dubbia: tutto pronto.</div>
              </div>
            )}
            {error ? <div className="alert err">{error}</div> : null}
            <div className="row wrap between">
              <button className="btn" onClick={onClose}>
                Annulla
              </button>
              <button className="btn primary" onClick={() => void apply()} disabled={busy || !p.summary.invoices}>
                {busy ? <span className="spinner" /> : <Icon name="check" />} Conferma e importa
              </button>
            </div>
          </>
        ) : null}
      </div>
    </div>
  )
}
