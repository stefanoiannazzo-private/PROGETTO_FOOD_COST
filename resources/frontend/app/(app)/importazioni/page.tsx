'use client'

import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useRef, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { date, dateTime, euro, num } from '@/lib/num'
import { useCan } from '@/lib/session'
import { IMPORT_STATUS as STATUS_LABEL } from '@/lib/labels'
import { PageHead } from '@/components/AppShell'
import { Empty, errorMessage, Icon, Skeleton } from '@/components/ui'
import { useQuickAction } from '@/lib/quick'
import { QuickInvoiceImport } from '@/components/QuickInvoiceImport'
import { InvoiceProviders, AutoImportSummary, type AutoImportResult } from '@/components/InvoiceProviders'

interface ImportRow {
  id: string
  type: 'ingredients' | 'employees'
  status: string
  original_name: string
  total_rows: number | null
  summary: { create: number; update: number; error: number; skip: number } | null
  created_at: string
  applied_at: string | null
  created_by: string | null
}

/** NUOVO — fatture elettroniche dei fornitori */
interface InvoiceRow {
  id: string
  status: 'draft' | 'applied' | 'partial'
  supplier: string
  number: string
  date: string | null
  total: string | null
  fileName: string
  lineCount: number
  summary: { created: number; prices: number; ignored: number; skipped: number } | null
  /** NUOVO (D46): righe in sospeso dell'importazione rapida */
  held: number
  /** NUOVO (D47): provider da cui è arrivata in automatico */
  source: 'namirial' | 'aruba' | 'fic' | null
  createdAt: string
  createdBy: string | null
}

const SOURCE_LABEL = { namirial: 'Namirial', aruba: 'Aruba', fic: 'Fatture in Cloud' } as const

interface InvoiceUpload {
  auto: AutoImportResult | null
  created: string[]
  duplicates: Array<{ file: string; supplier: string; number: string; date: string | null; id: string }>
  errors: Array<{ file: string; message: string }>
}


export default function ImportsPage() {
  const can = useCan()
  const router = useRouter()
  const qc = useQueryClient()
  const q = useQuery({ queryKey: ['imports'], queryFn: () => api.get<{ data: ImportRow[] }>('/imports') })
  // NUOVO: ?tipo=fatture (scorciatoia dell'app installata) apre direttamente le fatture XML
  const [type, setType] = useState<'ingredients' | 'employees' | 'invoices' | 'auto' | 'pricelist'>(() =>
    typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('tipo') === 'fatture' ? 'invoices' : 'ingredients',
  )
  useQuickAction('fattura', () => setType('invoices'))
  const canInvoices = can('imports.manage') && can('ingredients.manage') && can('costs.read')
  const inv = useQuery({ queryKey: ['supplier-invoices'], queryFn: () => api.get<{ data: InvoiceRow[] }>('/supplier-invoices'), enabled: canInvoices })
  const [invResult, setInvResult] = useState<InvoiceUpload | null>(null)
  // NUOVO (D46): fatture da importare con l'importazione rapida
  const [quickIds, setQuickIds] = useState<string[] | null>(null)
  const drafts = (inv.data?.data ?? []).filter((i) => i.status === 'draft')
  const invRef = useRef<HTMLInputElement>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const fileRef = useRef<HTMLInputElement>(null)
  const canEmployees = can('employees.manage') && can('salaries.read')

  const upload = async (file: File) => {
    setBusy(true)
    setError('')
    try {
      const fd = new FormData()
      fd.append('type', type)
      fd.append('file', file)
      const r = await api.upload<{ id: string }>('/imports', fd)
      qc.invalidateQueries({ queryKey: ['imports'] })
      router.push(`/importazioni/${r.id}`)
    } catch (e) {
      setError(errorMessage(e))
      setBusy(false)
    }
  }

  const uploadInvoices = async (files: File[], auto = false) => {
    setBusy(true)
    setError('')
    setInvResult(null)
    try {
      const fd = new FormData()
      files.forEach((f) => fd.append('files[]', f))
      if (auto) fd.append('mode', 'auto')
      const r = await api.upload<InvoiceUpload>('/supplier-invoices', fd)
      qc.invalidateQueries({ queryKey: ['supplier-invoices'] })
      setInvResult(r)
      // NUOVO (D46): si parte dall'importazione rapida; chi vuole abbina a mano dalla lista
      if (r.auto) qc.invalidateQueries({ queryKey: ['ingredients'] })
      else if (r.created.length) setQuickIds(r.created)
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <PageHead title="Importazioni" sub="Ingredienti con prezzi e dipendenti con costi da Excel o CSV, oppure le fatture elettroniche dei fornitori (XML). Nulla viene scritto prima della tua conferma." />
      <div className="stack loose">
        <div className="card">
          <div className="card-head">
            <h2>Nuova importazione</h2>
          </div>
          <div className="card-body stack">
            <div className="row wrap" style={{ gap: 16 }}>
              <label className="checkbox">
                <input type="radio" name="t" checked={type === 'ingredients'} onChange={() => setType('ingredients')} /> Ingredienti e prezzi
              </label>
              <label className="checkbox" style={{ opacity: canEmployees ? 1 : 0.5 }}>
                <input type="radio" name="t" checked={type === 'employees'} disabled={!canEmployees} onChange={() => setType('employees')} /> Dipendenti e costi del lavoro
              </label>
              <label className="checkbox" style={{ opacity: canInvoices ? 1 : 0.5 }}>
                <input type="radio" name="t" checked={type === 'invoices'} disabled={!canInvoices} onChange={() => setType('invoices')} /> Fatture dei fornitori (XML)
              </label>
              <label className="checkbox" style={{ opacity: canInvoices ? 1 : 0.5 }}>
                <input type="radio" name="t" checked={type === 'auto'} disabled={!canInvoices} onChange={() => setType('auto')} /> Fatture · importazione automatica
              </label>
              <label className="checkbox" style={{ opacity: canInvoices ? 1 : 0.5 }}>
                <input type="radio" name="t" checked={type === 'pricelist'} disabled={!canInvoices} onChange={() => setType('pricelist')} /> Listino dei fornitori
              </label>
            </div>
            {type === 'pricelist' ? (
              <div className="stack">
                <p className="small muted" style={{ margin: 0 }}>
                  Il file con <strong>data, nome, prezzo, IVA, U.M., sconti e fornitore</strong> (es. l'esportazione «Listino Momy»): unità KG → prezzo al kg, formati letti dal nome, sconti applicati, fornitori unificati e prodotti già presenti aggiornati. Prima di scrivere vedi l'anteprima prodotto per prodotto.
                </p>
                <div className="row">
                  <Link className="btn primary" href="/importazioni/listino">
                    <Icon name="upload" /> Importa un listino
                  </Link>
                </div>
              </div>
            ) : null}
            {type === 'invoices' || type === 'auto' ? (
              <>
                {type === 'auto' ? (
                  <p className="small muted" style={{ margin: 0 }}>
                    Carica le fatture (<strong>.xml</strong>, <strong>.xml.p7m</strong> o <strong>.zip</strong>) e basta: prodotti e prezzi vengono <strong>registrati subito</strong>, senza conferme. I prodotti con un dato incerto (categoria, peso del pezzo, prezzo molto diverso, unità diversa) restano «Da completare» negli Ingredienti: li sistemi quando vuoi.
                  </p>
                ) : (
                  <p className="small muted" style={{ margin: 0 }}>
                    Carica le fatture elettroniche che ricevi dai fornitori: i file <strong>.xml</strong> o <strong>.xml.p7m</strong>, anche più di uno insieme, oppure il <strong>.zip</strong> scaricato dal cassetto fiscale o dal tuo programma di fatturazione. Poi abbini ogni riga a un prodotto: i prezzi vengono registrati alla data della fattura, senza IVA.
                  </p>
                )}
                <div className="row wrap">
                  <input
                    ref={invRef}
                    type="file"
                    multiple
                    accept=".xml,.p7m,.zip,application/xml,text/xml,application/zip"
                    hidden
                    onChange={(e) => {
                      const f = Array.from(e.target.files ?? [])
                      if (f.length) void uploadInvoices(f, type === 'auto')
                      e.target.value = ''
                    }}
                  />
                  <button className="btn primary" disabled={busy} onClick={() => invRef.current?.click()}>
                    {busy ? <span className="spinner" /> : <Icon name="upload" />} Scegli le fatture
                  </button>
                </div>
                {invResult ? (
                  <div className="stack">
                    {invResult.auto ? <AutoImportSummary r={invResult.auto} /> : null}
                    {invResult.created.length && !quickIds && !invResult.auto ? <div className="alert ok">{invResult.created.length === 1 ? '1 fattura pronta' : `${invResult.created.length} fatture pronte`} da abbinare: le trovi qui sotto.</div> : null}
                    {invResult.duplicates.length ? (
                      <div className="alert warn">
                        <div>
                          Già importate, saltate:{' '}
                          {invResult.duplicates.map((d) => `${d.supplier} n. ${d.number}${d.date ? ` del ${date(d.date)}` : ''}`).join(' · ')}
                        </div>
                      </div>
                    ) : null}
                    {!invResult.created.length && !invResult.duplicates.length && !invResult.errors.length ? <div className="alert err">Nei file caricati non c’è nessuna fattura elettronica.</div> : null}
                    {invResult.errors.length ? (
                      <div className="alert err">
                        <div>
                          Non lette:{' '}
                          {invResult.errors.map((x) => `${x.file}: ${x.message}`).join(' · ')}
                        </div>
                      </div>
                    ) : null}
                  </div>
                ) : null}
                {error ? <div className="alert err">{error}</div> : null}
              </>
            ) : type === 'pricelist' ? null : (
            <>
            <div className="row wrap">
              <span className="muted small">1. Scarica il modello:</span>
              <a className="btn sm" href={`/api/imports/templates/${type}.xlsx`}>
                <Icon name="download" /> Modello Excel
              </a>
              <a className="btn sm" href={`/api/imports/templates/${type}.csv`}>
                <Icon name="download" /> Modello CSV
              </a>
            </div>
            <div className="row wrap">
              <span className="muted small">2. Carica il file compilato (.xlsx o .csv):</span>
              <input
                ref={fileRef}
                type="file"
                accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                hidden
                onChange={(e) => {
                  const f = e.target.files?.[0]
                  if (f) void upload(f)
                  e.target.value = ''
                }}
              />
              <button className="btn primary" disabled={busy} onClick={() => fileRef.current?.click()}>
                {busy ? <span className="spinner" /> : <Icon name="upload" />} Scegli file
              </button>
            </div>
            {error ? <div className="alert err">{error}</div> : null}
            <p className="faint small">Poi verificherai colonne, anteprima ed errori; solo dopo la conferma esplicita i dati vengono scritti, tutti insieme o nessuno.</p>
            </>
            )}
          </div>
        </div>

        {canInvoices ? <InvoiceProviders /> : null}

        {quickIds ? (
          <>
            <QuickInvoiceImport key={quickIds.join(',')} ids={quickIds} onClose={() => setQuickIds(null)} />
            <p className="small faint" style={{ margin: '-8px 0 0' }}>
              Preferisci decidere riga per riga?{' '}
              <button className="link" style={{ background: 'none', border: 0, padding: 0, cursor: 'pointer' }} onClick={() => router.push(`/importazioni/fatture/${quickIds[0]}`)}>
                Abbina a mano
              </button>
              .
            </p>
          </>
        ) : null}

        {canInvoices && inv.data && inv.data.data.length ? (
          <div className="card">
            <div className="card-head">
              <h2>Fatture dei fornitori</h2>
              {drafts.length > 1 && !quickIds ? (
                <button className="btn sm primary" onClick={() => setQuickIds(drafts.map((d) => d.id))}>
                  <Icon name="upload" /> Importazione rapida ({drafts.length})
                </button>
              ) : null}
            </div>
            <table className="table">
              <thead>
                <tr>
                  <th>Fornitore</th>
                  <th>Fattura</th>
                  <th>Stato</th>
                  <th className="num">Totale</th>
                  <th>Esito</th>
                </tr>
              </thead>
              <tbody>
                {inv.data.data.map((i) => (
                  <tr key={i.id}>
                    <td>
                      <Link className="link" href={`/importazioni/fatture/${i.id}`}>
                        {i.supplier}
                      </Link>
                    </td>
                    <td className="small">
                      n. {i.number}
                      {i.date ? ` del ${date(i.date)}` : ''}
                      {i.source ? (
                        <>
                          {' '}
                          <span className="badge info">da {SOURCE_LABEL[i.source]}</span>
                        </>
                      ) : null}
                    </td>
                    <td>
                      {i.status === 'draft' ? (
                        <span className="badge warn">Da abbinare</span>
                      ) : i.status === 'partial' ? (
                        <span className="badge warn">Da controllare · {i.held} {i.held === 1 ? 'riga' : 'righe'}</span>
                      ) : (
                        <span className="badge ok">Importata</span>
                      )}
                    </td>
                    <td className="num">{i.total ? euro(i.total) : '—'}</td>
                    <td className="small">{i.summary ? `${i.summary.created} nuovi · ${i.summary.prices} prezzi · ${i.summary.ignored} ignorate` : `${i.lineCount} righe`}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : null}

        <div className="card">
          <div className="card-head">
            <h2>Storico</h2>
          </div>
          {!q.data ? (
            <Skeleton />
          ) : q.data.data.length === 0 ? (
            <Empty title="Nessuna importazione">Le importazioni eseguite compariranno qui con il loro esito.</Empty>
          ) : (
            <table className="table">
              <thead>
                <tr>
                  <th>File</th>
                  <th>Tipo</th>
                  <th>Stato</th>
                  <th className="num">Righe</th>
                  <th>Esito</th>
                  <th>Caricato</th>
                </tr>
              </thead>
              <tbody>
                {q.data.data.map((i) => {
                  const [label, cls] = STATUS_LABEL[i.status] ?? [i.status, '']
                  return (
                    <tr key={i.id}>
                      <td>
                        <Link className="link" href={`/importazioni/${i.id}`}>
                          {i.original_name}
                        </Link>
                      </td>
                      <td>{i.type === 'ingredients' ? 'Ingredienti' : 'Dipendenti'}</td>
                      <td>
                        <span className={`badge ${cls}`}>{label}</span>
                      </td>
                      <td className="num">{i.total_rows !== null ? num(i.total_rows) : '—'}</td>
                      <td className="small">{i.summary ? `${i.summary.create} nuovi · ${i.summary.update} aggiornati · ${i.summary.error} errori` : '—'}</td>
                      <td className="small faint">
                        {dateTime(i.created_at)} {i.created_by ? `· ${i.created_by}` : ''}
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          )}
        </div>
      </div>
    </>
  )
}
