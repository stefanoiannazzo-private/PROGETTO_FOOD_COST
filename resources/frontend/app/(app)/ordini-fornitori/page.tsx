'use client'

/**
 * NUOVO (D57) — Ordini ai fornitori.
 * - «Ordina»: prodotti già acquistati (tutti o per fornitore), ultimi 3 mesi o tutti, quantità a confezioni.
 * - «Riepilogo»: carrello diviso per fornitore, consegna e note, invio via email dalla piattaforma o PDF da condividere.
 * - «Storico»: ordini inviati, con PDF e «Ripeti ordine».
 * Il carrello resta nel browser (per azienda) finché non si invia.
 */
import { useEffect, useMemo, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { date, dateTime, euro, euroPer, num, todayIso } from '@/lib/num'
import { useCan, useMe } from '@/lib/session'
import { PageHead } from '@/components/AppShell'
import { Drawer, Empty, ErrorBox, Field, Icon, Skeleton, errorMessage, fieldErrors, useDebounced, useToast } from '@/components/ui'

interface Product {
  id: string
  name: string
  category: string | null
  supplier: string | null
  packLabel: string
  packContent: string
  packUnit: string
  purchaseUnit: string
  packPrice: string | null
  unitPrice: string | null
  unitPriceUnit: string | null
  lastPurchase: string
  supplierCode: string | null
}
interface Supplier {
  name: string | null
  vat: string | null
  agentName: string | null
  suggestedAgent: string | null
  email: string | null
  phone: string | null
  notes: string | null
  products: number
  productsAll: number
}
interface Catalog {
  showCosts: boolean
  suppliers: Supplier[]
  products: Product[]
}
interface SendResult {
  supplier: string | null
  status: 'sent' | 'shared' | 'failed' | 'no_email'
  orderId: string | null
  number: number | null
  to?: string
}
interface Order {
  id: string
  number: number
  supplier: string | null
  channel: 'email' | 'pdf'
  status: 'sent' | 'shared' | 'failed'
  sentTo: string | null
  error: string | null
  deliveryDate: string | null
  notes: string | null
  total: string | null
  lineCount: number
  createdAt: string
  createdBy: string | null
  lines: Array<{ ingredientId: string; name: string; qty: string; packLabel: string; supplierCode: string | null; packPrice: string | null; total: string | null }> | null
}

type View = 'ordina' | 'riepilogo' | 'storico'
type Cart = Record<string, number>

const NO_SUP = 'Senza fornitore'
const ALL = '__tutti__'
const keyOf = (s: string | null) => (s ?? '').toLowerCase()
const monthsAgo = (m: number) => {
  const d = new Date()
  d.setMonth(d.getMonth() - m)
  return d.toISOString().slice(0, 10)
}

function useCart(companyId: string | undefined) {
  const storageKey = companyId ? `rq-ordini-fornitori:${companyId}` : null
  const [cart, setCart] = useState<Cart>({})
  const [loaded, setLoaded] = useState(false)
  useEffect(() => {
    if (!storageKey) return
    try {
      setCart(JSON.parse(window.localStorage.getItem(storageKey) ?? '{}') as Cart)
    } catch {
      setCart({})
    }
    setLoaded(true)
  }, [storageKey])
  useEffect(() => {
    if (!storageKey || !loaded) return
    try {
      window.localStorage.setItem(storageKey, JSON.stringify(cart))
    } catch {
      /* spazio del browser non disponibile: il carrello resta solo in memoria */
    }
  }, [cart, storageKey, loaded])
  const set = (id: string, qty: number) =>
    setCart((c) => {
      const n = { ...c }
      if (qty > 0) n[id] = Math.round(qty * 1000) / 1000
      else delete n[id]
      return n
    })
  return { cart, set, setCart }
}

export default function PurchaseOrdersPage() {
  const { data: me } = useMe()
  const can = useCan()
  const toast = useToast()
  const qc = useQueryClient()
  const [view, setView] = useState<View>(() => {
    const v = new URLSearchParams(window.location.search).get('vista') as View | null
    return v === 'riepilogo' || v === 'storico' ? v : 'ordina'
  })
  const go = (v: View) => {
    setView(v)
    window.history.replaceState(null, '', v === 'ordina' ? '/ordini-fornitori' : `/ordini-fornitori?vista=${v}`)
    window.scrollTo({ top: 0 })
  }
  const catalog = useQuery({ queryKey: ['purchase-orders', 'catalog'], queryFn: () => api.get<Catalog>('/purchase-orders/catalog', { months: 0 }) })
  const { cart, set, setCart } = useCart(me?.company?.id)
  const [editSupplier, setEditSupplier] = useState<Supplier | null>(null)

  const products = catalog.data?.products ?? []
  const byId = useMemo(() => new Map(products.map((p) => [p.id, p])), [products])
  const cartLines = Object.entries(cart).filter(([id]) => byId.has(id))
  const cartSuppliers = new Set(cartLines.map(([id]) => keyOf(byId.get(id)!.supplier)))
  const cartTotal = cartLines.reduce((t, [id, q]) => t + (byId.get(id)?.packPrice ? Number(byId.get(id)!.packPrice) * q : 0), 0)
  const showCosts = !!catalog.data?.showCosts

  if (!can('purchases.manage')) {
    return (
      <>
        <PageHead title="Ordini ai fornitori" />
        <Empty title="Non hai il permesso per gli ordini ai fornitori">Chiedi all’amministratore di concederti «Comporre e inviare ordini ai fornitori».</Empty>
      </>
    )
  }

  return (
    <>
      <PageHead
        title={view === 'riepilogo' ? 'Riepilogo ordine' : view === 'storico' ? 'Ordini inviati' : 'Ordini ai fornitori'}
        sub={
          view === 'ordina'
            ? 'Scegli i prodotti che hai già acquistato: le quantità sono a confezioni, come le vende il fornitore. Nel riepilogo l’ordine si divide da solo per fornitore.'
            : view === 'riepilogo'
              ? 'Un ordine per ogni fornitore: invialo via email da qui oppure condividi il PDF. I prezzi sono quelli dell’ultimo acquisto, solo indicativi.'
              : 'Gli ordini inviati via email o condivisi in PDF.'
        }
        actions={
          view === 'ordina' ? (
            <button type="button" className="btn ghost" onClick={() => go('storico')}>
              <Icon name="clock" /> Ordini inviati
            </button>
          ) : (
            <button type="button" className="btn ghost" onClick={() => go('ordina')}>
              ← Torna ai prodotti
            </button>
          )
        }
      />
      {catalog.isLoading ? (
        <Skeleton rows={6} />
      ) : catalog.error ? (
        <ErrorBox error={catalog.error} retry={() => void catalog.refetch()} />
      ) : view === 'ordina' ? (
        <OrderView data={catalog.data!} cart={cart} set={set} onEditSupplier={setEditSupplier} />
      ) : view === 'riepilogo' ? (
        <SummaryView
          data={catalog.data!}
          cart={cart}
          set={set}
          byId={byId}
          onEditSupplier={setEditSupplier}
          onSent={(ids) => {
            setCart((c) => {
              const n = { ...c }
              for (const id of ids) delete n[id]
              return n
            })
            void qc.invalidateQueries({ queryKey: ['purchase-orders', 'list'] })
          }}
          goBack={() => go('ordina')}
        />
      ) : (
        <HistoryView
          showCosts={showCosts}
          onRepeat={(lines) => {
            let added = 0
            setCart((c) => {
              const n = { ...c }
              for (const l of lines) {
                if (!byId.has(l.ingredientId)) continue
                n[l.ingredientId] = (n[l.ingredientId] ?? 0) + Number(l.qty)
                added++
              }
              return n
            })
            toast(added === lines.length ? 'Prodotti aggiunti al carrello.' : `${added} prodotti su ${lines.length} aggiunti: gli altri non sono più ordinabili.`)
            go('riepilogo')
          }}
        />
      )}

      {view === 'ordina' && cartLines.length > 0 ? (
        <div className="po-bar">
          <button type="button" className="btn primary po-bar-btn" onClick={() => go('riepilogo')}>
            <span>
              Riepilogo · {cartLines.length} {cartLines.length === 1 ? 'prodotto' : 'prodotti'} · {cartSuppliers.size} {cartSuppliers.size === 1 ? 'fornitore' : 'fornitori'}
            </span>
            <span>
              {showCosts && cartTotal > 0 ? euro(cartTotal.toFixed(2)) : ''} <Icon name="chevron" />
            </span>
          </button>
        </div>
      ) : null}

      {editSupplier ? (
        <SupplierDrawer
          supplier={editSupplier}
          onClose={() => setEditSupplier(null)}
          onSaved={() => {
            setEditSupplier(null)
            void qc.invalidateQueries({ queryKey: ['purchase-orders', 'catalog'] })
          }}
        />
      ) : null}
    </>
  )
}

/* ------------------------------------------------------------------ ordina */

function OrderView({ data, cart, set, onEditSupplier }: { data: Catalog; cart: Cart; set: (id: string, q: number) => void; onEditSupplier: (s: Supplier) => void }) {
  const [sel, setSel] = useState<string>(ALL)
  const [recent, setRecent] = useState(true)
  const [q, setQ] = useState('')
  const dq = useDebounced(q, 150).trim().toLowerCase()
  const since = useMemo(() => monthsAgo(3), [])
  const inCart = (s: string | null) => data.products.filter((p) => keyOf(p.supplier) === keyOf(s) && cart[p.id]).length
  const sup = sel === ALL ? null : data.suppliers.find((s) => keyOf(s.name) === sel) ?? null
  const list = data.products.filter(
    (p) => (sel === ALL || keyOf(p.supplier) === sel) && (!recent || p.lastPurchase >= since) && (!dq || p.name.toLowerCase().includes(dq) || (p.supplierCode ?? '').toLowerCase().includes(dq)),
  )
  const countFor = (s: Supplier) => (recent ? s.products : s.productsAll)

  if (data.products.length === 0) {
    return (
      <div className="card card-pad">
        <Empty title="Nessun prodotto acquistato">Qui compaiono i prodotti con almeno un prezzo: importa le fatture dei fornitori o registra i prezzi nella pagina Ingredienti.</Empty>
      </div>
    )
  }

  return (
    <div className="stack">
      <div className="po-chips" role="tablist" aria-label="Fornitori">
        <button type="button" className="chip" role="tab" aria-selected={sel === ALL} aria-pressed={sel === ALL} onClick={() => setSel(ALL)}>
          Già acquistati
        </button>
        {data.suppliers
          .filter((s) => s.productsAll > 0)
          .map((s) => {
            const k = keyOf(s.name)
            const n = inCart(s.name)
            return (
              <button key={k || 'none'} type="button" className="chip" role="tab" aria-selected={sel === k} aria-pressed={sel === k} onClick={() => setSel(k)}>
                {s.name ?? NO_SUP} <span className="po-chip-n">{n > 0 ? `${n} nel carrello` : countFor(s)}</span>
              </button>
            )
          })}
      </div>

      {sup ? <SupplierCard s={sup} onEdit={() => onEditSupplier(sup)} /> : null}

      <div className="row" style={{ gap: 10, flexWrap: 'wrap', alignItems: 'center' }}>
        <input className="input" style={{ flex: '1 1 220px' }} type="search" placeholder="Cerca prodotto o codice" value={q} onChange={(e) => setQ(e.target.value)} aria-label="Cerca prodotto" />
        <div className="seg" role="group" aria-label="Periodo degli acquisti">
          <button type="button" aria-pressed={recent} onClick={() => setRecent(true)}>
            Ultimi 3 mesi
          </button>
          <button type="button" aria-pressed={!recent} onClick={() => setRecent(false)}>
            Tutti
          </button>
        </div>
      </div>

      <div className="card">
        {list.length === 0 ? (
          <div className="card-pad">
            <Empty title={dq ? 'Nessun prodotto trovato' : 'Nessun acquisto negli ultimi 3 mesi'}>
              {!dq && recent ? (
                <button type="button" className="btn ghost sm" onClick={() => setRecent(false)}>
                  Mostra tutti i prodotti
                </button>
              ) : null}
            </Empty>
          </div>
        ) : (
          <div className="mlist">
            {list.map((p) => (
              <ProductRow key={p.id} p={p} qty={cart[p.id] ?? 0} set={set} showSupplier={sel === ALL} showCosts={data.showCosts} />
            ))}
          </div>
        )}
      </div>
      <div className="small muted">
        {list.length} {list.length === 1 ? 'prodotto' : 'prodotti'}
        {recent ? ' acquistati negli ultimi 3 mesi' : ''}. L’unità d’ordine è la confezione dell’ultimo acquisto.
      </div>
    </div>
  )
}

function ProductRow({ p, qty, set, showSupplier, showCosts }: { p: Product; qty: number; set: (id: string, q: number) => void; showSupplier: boolean; showCosts: boolean }) {
  return (
    <div className={`mlist-row po-row${qty > 0 ? ' po-row-on' : ''}`}>
      <div className="mlist-main">
        <div>{p.name}</div>
        <div className="small muted po-meta">
          {showCosts && p.packPrice ? (
            <span>
              {euro(p.packPrice)} / {p.packLabel}
              {p.unitPrice && p.unitPriceUnit && !(Number(p.packContent) === 1 && p.unitPriceUnit === p.packUnit) ? ` · ${euroPer(p.unitPrice, p.unitPriceUnit)}` : ''}
            </span>
          ) : (
            <span>{p.packLabel}</span>
          )}
          {showSupplier ? <span>{p.supplier ?? NO_SUP}</span> : null}
          <span>ultimo {date(p.lastPurchase)}</span>
        </div>
        {qty > 0 && Number(p.packContent) !== 1 ? (
          <div className="small po-tot">
            = {num(String(qty * Number(p.packContent)))} {p.packUnit}
          </div>
        ) : null}
      </div>
      <Stepper value={qty} onChange={(v) => set(p.id, v)} label={p.name} unit={p.purchaseUnit} />
    </div>
  )
}

function Stepper({ value, onChange, label, unit }: { value: number; onChange: (v: number) => void; label: string; unit: string }) {
  const [text, setText] = useState(value ? String(value).replace('.', ',') : '')
  useEffect(() => setText(value ? String(value).replace('.', ',') : ''), [value])
  return (
    <div className="po-step" role="group" aria-label={`Quantità di ${label} (${unit})`}>
      <button type="button" aria-label="Togli una confezione" onClick={() => onChange(Math.max(0, value - 1))} disabled={value <= 0}>
        −
      </button>
      <input
        inputMode="decimal"
        value={text}
        placeholder="0"
        aria-label={`Quantità di ${label}`}
        onChange={(e) => setText(e.target.value)}
        onBlur={() => {
          const n = Number(text.replace(',', '.'))
          onChange(Number.isFinite(n) && n > 0 ? n : 0)
        }}
        onKeyDown={(e) => {
          if (e.key === 'Enter') (e.target as HTMLInputElement).blur()
        }}
      />
      <button type="button" aria-label="Aggiungi una confezione" onClick={() => onChange(value + 1)}>
        +
      </button>
    </div>
  )
}

function SupplierCard({ s, onEdit }: { s: Supplier; onEdit: () => void }) {
  if (!s.name) {
    return <div className="small muted">Prodotti senza fornitore: si possono ordinare solo con il PDF. Indica il fornitore nella scheda del prodotto.</div>
  }
  return (
    <div className="card card-pad po-sup">
      <div style={{ minWidth: 0 }}>
        <div style={{ fontWeight: 650 }}>{s.name}</div>
        <div className="small muted po-meta">
          {s.agentName ? <span>Agente {s.agentName}</span> : null}
          {s.email ? <span>{s.email}</span> : <span className="badge warn">manca l’email per gli ordini</span>}
          {s.phone ? (
            <a href={`tel:${s.phone.replace(/\s+/g, '')}`} onClick={(e) => e.stopPropagation()}>
              {s.phone}
            </a>
          ) : null}
        </div>
      </div>
      <button type="button" className="btn ghost sm" onClick={onEdit}>
        <Icon name="edit" /> Scheda fornitore
      </button>
    </div>
  )
}

/* ------------------------------------------------------------------ riepilogo */

function SummaryView({
  data,
  cart,
  set,
  byId,
  onEditSupplier,
  onSent,
  goBack,
}: {
  data: Catalog
  cart: Cart
  set: (id: string, q: number) => void
  byId: Map<string, Product>
  onEditSupplier: (s: Supplier) => void
  onSent: (ids: string[]) => void
  goBack: () => void
}) {
  const toast = useToast()
  const [delivery, setDelivery] = useState('')
  const [notes, setNotes] = useState('')
  const [busy, setBusy] = useState<string | null>(null)
  const [pdfs, setPdfs] = useState<Array<{ id: string; number: number; supplier: string | null; file: File | null }>>([])
  const [report, setReport] = useState<SendResult[]>([])

  const groups = useMemo(() => {
    const m = new Map<string, { key: string; name: string | null; lines: Array<{ p: Product; qty: number }> }>()
    for (const [id, qty] of Object.entries(cart)) {
      const p = byId.get(id)
      if (!p) continue
      const k = keyOf(p.supplier)
      if (!m.has(k)) m.set(k, { key: k, name: p.supplier, lines: [] })
      m.get(k)!.lines.push({ p, qty })
    }
    return [...m.values()].sort((a, b) => (a.name ?? '~').localeCompare(b.name ?? '~', 'it')).map((g) => ({ ...g, lines: g.lines.sort((a, b) => a.p.name.localeCompare(b.p.name, 'it')) }))
  }, [cart, byId])
  const supOf = (k: string) => data.suppliers.find((s) => keyOf(s.name) === k) ?? null
  const withEmail = groups.filter((g) => g.key !== '' && supOf(g.key)?.email)
  const total = groups.reduce((t, g) => t + g.lines.reduce((s, l) => s + (l.p.packPrice ? Number(l.p.packPrice) * l.qty : 0), 0), 0)

  const send = async (action: 'email' | 'pdf', only: Array<string | null> | null, tag: string) => {
    const chosen = groups.filter((g) => only === null || only.some((o) => keyOf(o) === g.key))
    const lines = chosen.flatMap((g) => g.lines.map((l) => ({ ingredientId: l.p.id, qty: String(l.qty) })))
    if (!lines.length) return
    setBusy(tag)
    try {
      const r = await api.post<{ data: SendResult[] }>('/purchase-orders/send', {
        action,
        deliveryDate: delivery || null,
        notes: notes || null,
        lines,
        suppliers: chosen.map((g) => g.name),
      })
      const done = r.data.filter((x) => x.status === 'sent' || x.status === 'shared')
      const doneKeys = new Set(done.map((x) => keyOf(x.supplier)))
      onSent(chosen.filter((g) => doneKeys.has(g.key)).flatMap((g) => g.lines.map((l) => l.p.id)))
      setReport((prev) => [...prev, ...r.data])
      if (action === 'pdf') {
        const files = await Promise.all(
          done.map(async (x) => {
            try {
              const res = await fetch(`/api/purchase-orders/${x.orderId}/pdf`, { credentials: 'include' })
              const blob = await res.blob()
              return { id: x.orderId!, number: x.number!, supplier: x.supplier, file: new File([blob], `ordine-${x.number}.pdf`, { type: 'application/pdf' }) }
            } catch {
              return { id: x.orderId!, number: x.number!, supplier: x.supplier, file: null }
            }
          }),
        )
        setPdfs((prev) => [...prev, ...files])
      }
      const sent = r.data.filter((x) => x.status === 'sent').length
      const failed = r.data.filter((x) => x.status === 'failed').length
      if (action === 'email') toast(failed ? `${sent} email inviate, ${failed} non riuscite.` : `${sent} ${sent === 1 ? 'email inviata' : 'email inviate'}.`, failed ? 'err' : undefined)
    } catch (e) {
      toast(errorMessage(e), 'err')
    } finally {
      setBusy(null)
    }
  }

  const share = async (f: { id: string; number: number; supplier: string | null; file: File | null }) => {
    const nav = navigator as Navigator & { canShare?: (d: ShareData) => boolean }
    if (f.file && nav.canShare?.({ files: [f.file] })) {
      try {
        await nav.share({ files: [f.file], title: `Ordine n. ${f.number} – ${f.supplier ?? NO_SUP}` })
        return
      } catch (e) {
        if ((e as Error).name === 'AbortError') return
      }
    }
    window.open(`/api/purchase-orders/${f.id}/pdf?download=1`, '_blank', 'noopener')
  }

  return (
    <div className="stack">
      {report.length > 0 ? (
        <div className="card card-pad stack po-report" aria-live="polite">
          <div style={{ fontWeight: 650 }}>Ordini creati</div>
          {report.map((r, i) => (
            <div key={i} className="row" style={{ justifyContent: 'space-between', gap: 8, flexWrap: 'wrap' }}>
              <span>
                <strong>{r.supplier ?? NO_SUP}</strong>
                {r.number ? ` · n. ${r.number}` : ''}
              </span>
              <span className="small">
                {r.status === 'sent' ? (
                  <span className="badge ok">email inviata a {r.to}</span>
                ) : r.status === 'shared' ? (
                  (() => {
                    const f = pdfs.find((x) => x.id === r.orderId)
                    return f ? (
                      <button type="button" className="btn sm primary" onClick={() => void share(f)}>
                        <Icon name="send" /> Condividi PDF
                      </button>
                    ) : (
                      <span className="badge info">PDF pronto</span>
                    )
                  })()
                ) : r.status === 'no_email' ? (
                  <span className="badge warn">manca l’email: resta nel carrello</span>
                ) : (
                  <span className="badge err">email non riuscita: riprova o usa il PDF</span>
                )}
              </span>
            </div>
          ))}
          <div className="row" style={{ gap: 8 }}>
            <button
              type="button"
              className="btn ghost sm"
              onClick={() => {
                setReport([])
                setPdfs([])
              }}
            >
              Chiudi
            </button>
          </div>
        </div>
      ) : null}

      {groups.length === 0 ? (
        <div className="card card-pad">
          <Empty
            title={report.length ? 'Carrello vuoto' : 'Il carrello è vuoto'}
            action={
              <button type="button" className="btn primary" onClick={goBack}>
                Scegli i prodotti
              </button>
            }
          >
            {report.length ? 'Gli ordini sono stati creati: li trovi in «Ordini inviati».' : 'Aggiungi i prodotti dalle pagine dei fornitori.'}
          </Empty>
        </div>
      ) : (
        <>
          <div className="card card-pad po-head">
            <Field label="Consegna richiesta" htmlFor="po-delivery" hint="Facoltativa">
              <input id="po-delivery" className="input" type="date" min={todayIso()} value={delivery} onChange={(e) => setDelivery(e.target.value)} />
            </Field>
            <Field label="Note per i fornitori" htmlFor="po-notes" hint="Compaiono nell’email e nel PDF di ogni fornitore">
              <textarea id="po-notes" className="input" rows={2} maxLength={1000} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="es. consegna entro le 10, citofonare cucina" />
            </Field>
          </div>

          {groups.map((g) => {
            const s = supOf(g.key)
            const sub = g.lines.reduce((t, l) => t + (l.p.packPrice ? Number(l.p.packPrice) * l.qty : 0), 0)
            return (
              <div key={g.key || 'none'} className="card po-group">
                <div className="po-group-head">
                  <div style={{ minWidth: 0 }}>
                    <div style={{ fontWeight: 650 }}>{g.name ?? NO_SUP}</div>
                    <div className="small muted po-meta">
                      <span>
                        {g.lines.length} {g.lines.length === 1 ? 'prodotto' : 'prodotti'}
                      </span>
                      {data.showCosts && sub > 0 ? <span>{euro(sub.toFixed(2))} + IVA</span> : null}
                      {g.key === '' ? null : s?.email ? (
                        <span>
                          <Icon name="send" size={12} /> {s.email}
                        </span>
                      ) : (
                        <button type="button" className="badge warn po-link" onClick={() => s && onEditSupplier(s)}>
                          manca l’email · aggiungila
                        </button>
                      )}
                    </div>
                  </div>
                  <div className="row" style={{ gap: 6 }}>
                    <button type="button" className="btn ghost sm" disabled={!!busy} onClick={() => void send('pdf', [g.name], `pdf:${g.key}`)}>
                      {busy === `pdf:${g.key}` ? '…' : 'PDF'}
                    </button>
                    {g.key !== '' && s?.email ? (
                      <button type="button" className="btn sm" disabled={!!busy} onClick={() => void send('email', [g.name], `mail:${g.key}`)}>
                        {busy === `mail:${g.key}` ? 'Invio…' : 'Email'}
                      </button>
                    ) : null}
                  </div>
                </div>
                <div className="mlist">
                  {g.lines.map(({ p, qty }) => (
                    <div key={p.id} className="mlist-row po-row">
                      <div className="mlist-main">
                        <div>{p.name}</div>
                        <div className="small muted po-meta">
                          <span>{p.packLabel}</span>
                          {Number(p.packContent) !== 1 ? (
                            <span>
                              = {num(String(qty * Number(p.packContent)))} {p.packUnit}
                            </span>
                          ) : null}
                          {data.showCosts && p.packPrice ? <span>{euro((Number(p.packPrice) * qty).toFixed(2))}</span> : null}
                          {p.supplierCode ? <span>cod. {p.supplierCode}</span> : null}
                        </div>
                      </div>
                      <Stepper value={qty} onChange={(v) => set(p.id, v)} label={p.name} unit={p.purchaseUnit} />
                    </div>
                  ))}
                </div>
              </div>
            )
          })}

          <div className="po-bar po-bar-send">
            {data.showCosts && total > 0 ? (
              <div className="small muted" style={{ textAlign: 'center' }}>
                Totale indicativo {euro(total.toFixed(2))} + IVA, ai prezzi dell’ultimo acquisto
              </div>
            ) : null}
            <div className="po-send">
              <button type="button" className="btn" disabled={!!busy} onClick={() => void send('pdf', null, 'pdf')}>
                <Icon name="download" /> {busy === 'pdf' ? 'Preparo…' : groups.length > 1 ? `Condividi ${groups.length} PDF` : 'Condividi PDF'}
              </button>
              <button type="button" className="btn primary" disabled={!!busy || withEmail.length === 0} onClick={() => void send('email', withEmail.map((g) => g.name), 'email')}>
                <Icon name="send" /> {busy === 'email' ? 'Invio…' : withEmail.length === groups.length || withEmail.length === 0 ? 'Invia email' : `Email a ${withEmail.length} su ${groups.length}`}
              </button>
            </div>
          </div>
          <div className="small muted" style={{ textAlign: 'center' }}>
            {withEmail.length < groups.length ? 'Ai fornitori senza email l’ordine si manda con il PDF. ' : ''}Le email partono da Ricetta Quadra con il nome del locale; le risposte dei fornitori
            arrivano a te, che ricevi anche una copia.
          </div>
        </>
      )}
    </div>
  )
}

/* ------------------------------------------------------------------ storico */

function HistoryView({ showCosts, onRepeat }: { showCosts: boolean; onRepeat: (lines: NonNullable<Order['lines']>) => void }) {
  const [page, setPage] = useState(1)
  const [open, setOpen] = useState<string | null>(null)
  const list = useQuery({ queryKey: ['purchase-orders', 'list', page], queryFn: () => api.get<{ data: Order[]; meta: { total: number; page: number; pageSize: number } }>('/purchase-orders', { page }) })
  const pages = list.data ? Math.max(1, Math.ceil(list.data.meta.total / list.data.meta.pageSize)) : 1
  if (list.isLoading) return <Skeleton rows={5} />
  if (list.error) return <ErrorBox error={list.error} retry={() => void list.refetch()} />
  return (
    <div className="stack">
      <div className="card">
        {list.data!.data.length === 0 ? (
          <div className="card-pad">
            <Empty title="Ancora nessun ordine">Gli ordini inviati via email o condivisi in PDF compaiono qui.</Empty>
          </div>
        ) : (
          <div className="mlist">
            {list.data!.data.map((o) => (
              <button key={o.id} type="button" className="mlist-row" onClick={() => setOpen(o.id)}>
                <div className="mlist-main">
                  <div>
                    <strong>n. {o.number}</strong> · {o.supplier ?? NO_SUP}
                  </div>
                  <div className="small muted po-meta">
                    <span>{dateTime(o.createdAt)}</span>
                    <span>
                      {o.lineCount} {o.lineCount === 1 ? 'riga' : 'righe'}
                    </span>
                    {o.deliveryDate ? <span>consegna {date(o.deliveryDate)}</span> : null}
                    {o.createdBy ? <span>{o.createdBy}</span> : null}
                  </div>
                </div>
                <div className="mlist-num">
                  <StatusPill o={o} />
                  {showCosts && o.total ? <div className="small muted">{euro(o.total)}</div> : null}
                </div>
              </button>
            ))}
          </div>
        )}
      </div>
      {pages > 1 ? (
        <div className="row" style={{ justifyContent: 'center', gap: 8 }}>
          <button type="button" className="btn ghost sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>
            ← Precedenti
          </button>
          <span className="small muted">
            {page} di {pages}
          </span>
          <button type="button" className="btn ghost sm" disabled={page >= pages} onClick={() => setPage(page + 1)}>
            Successivi →
          </button>
        </div>
      ) : null}
      {open ? <OrderDrawer id={open} showCosts={showCosts} onClose={() => setOpen(null)} onRepeat={onRepeat} /> : null}
    </div>
  )
}

function StatusPill({ o }: { o: Order }) {
  if (o.status === 'sent') return <span className="badge ok">email</span>
  if (o.status === 'shared') return <span className="badge info">PDF</span>
  return <span className="badge err">non inviata</span>
}

function OrderDrawer({ id, showCosts, onClose, onRepeat }: { id: string; showCosts: boolean; onClose: () => void; onRepeat: (lines: NonNullable<Order['lines']>) => void }) {
  const o = useQuery({ queryKey: ['purchase-orders', 'one', id], queryFn: () => api.get<Order>(`/purchase-orders/${id}`) })
  return (
    <Drawer
      title={o.data ? `Ordine n. ${o.data.number} · ${o.data.supplier ?? NO_SUP}` : 'Ordine'}
      onClose={onClose}
      footer={
        o.data ? (
          <>
            <a className="btn ghost" href={`/api/purchase-orders/${id}/pdf`} target="_blank" rel="noreferrer">
              <Icon name="download" /> PDF
            </a>
            <button type="button" className="btn primary" onClick={() => onRepeat(o.data!.lines ?? [])}>
              <Icon name="refresh" /> Ripeti ordine
            </button>
          </>
        ) : null
      }
    >
      {o.isLoading ? (
        <Skeleton rows={4} />
      ) : o.error ? (
        <ErrorBox error={o.error} />
      ) : (
        <div className="stack">
          <div className="small muted po-meta">
            <span>{dateTime(o.data!.createdAt)}</span>
            {o.data!.createdBy ? <span>da {o.data!.createdBy}</span> : null}
            <StatusPill o={o.data!} />
            {o.data!.sentTo ? <span>a {o.data!.sentTo}</span> : null}
          </div>
          {o.data!.deliveryDate ? <div>Consegna richiesta: {date(o.data!.deliveryDate)}</div> : null}
          {o.data!.notes ? <div className="small">Note: {o.data!.notes}</div> : null}
          {o.data!.error ? <div className="small" style={{ color: 'var(--err)' }}>{o.data!.error}</div> : null}
          <div className="card">
            <div className="mlist">
              {(o.data!.lines ?? []).map((l, i) => (
                <div key={i} className="mlist-row">
                  <div className="mlist-main">
                    <div>{l.name}</div>
                    <div className="small muted po-meta">
                      <span>{l.packLabel}</span>
                      {l.supplierCode ? <span>cod. {l.supplierCode}</span> : null}
                    </div>
                  </div>
                  <div className="mlist-num">
                    <strong>{num(l.qty)}</strong>
                    {showCosts && l.total ? <span className="small muted">{euro(l.total)}</span> : null}
                  </div>
                </div>
              ))}
            </div>
          </div>
          {showCosts && o.data!.total ? <div className="small muted">Totale indicativo {euro(o.data!.total)} + IVA</div> : null}
        </div>
      )}
    </Drawer>
  )
}

/* ------------------------------------------------------------------ scheda fornitore */

export function SupplierDrawer({ supplier, onClose, onSaved }: { supplier: Supplier; onClose: () => void; onSaved: () => void }) {
  const toast = useToast()
  const [v, setV] = useState({ agentName: supplier.agentName ?? supplier.suggestedAgent ?? '', email: supplier.email ?? '', phone: supplier.phone ?? '', notes: supplier.notes ?? '' })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const save = async () => {
    setBusy(true)
    setErrors({})
    try {
      await api.put('/suppliers', { name: supplier.name, agentName: v.agentName || null, email: v.email.trim() || null, phone: v.phone || null, notes: v.notes || null })
      toast('Scheda del fornitore salvata.')
      onSaved()
    } catch (e) {
      setErrors(fieldErrors(e))
      toast(errorMessage(e), 'err')
    } finally {
      setBusy(false)
    }
  }
  return (
    <Drawer
      title={supplier.name ?? NO_SUP}
      onClose={onClose}
      footer={
        <>
          <button type="button" className="btn ghost" onClick={onClose}>
            Annulla
          </button>
          <button type="button" className="btn primary" disabled={busy} onClick={() => void save()}>
            {busy ? 'Salvo…' : 'Salva'}
          </button>
        </>
      }
    >
      <div className="stack">
        <div className="small muted">
          <Icon name="lock" size={12} /> Il nome è quello delle fatture e dei prodotti e non si modifica qui{supplier.vat ? ` · P.IVA ${supplier.vat}` : ''}.
        </div>
        <Field label="Agente" htmlFor="sup-agent" error={errors.agentName} hint={!supplier.agentName && supplier.suggestedAgent ? 'Preso dall’ultimo prezzo registrato' : undefined}>
          <input id="sup-agent" className="input" maxLength={120} value={v.agentName} onChange={(e) => setV({ ...v, agentName: e.target.value })} />
        </Field>
        <Field label="Email per gli ordini" htmlFor="sup-email" error={errors.email} hint="Gli ordini via email partono verso questo indirizzo">
          <input id="sup-email" className="input" type="email" inputMode="email" autoComplete="off" maxLength={254} value={v.email} onChange={(e) => setV({ ...v, email: e.target.value })} />
        </Field>
        <Field label="Telefono" htmlFor="sup-phone" error={errors.phone}>
          <input id="sup-phone" className="input" type="tel" inputMode="tel" maxLength={40} value={v.phone} onChange={(e) => setV({ ...v, phone: e.target.value })} />
        </Field>
        <Field label="Note" htmlFor="sup-notes" error={errors.notes} hint="Solo per te: giorni di consegna, minimo d’ordine…">
          <textarea id="sup-notes" className="input" rows={3} maxLength={500} value={v.notes} onChange={(e) => setV({ ...v, notes: e.target.value })} />
        </Field>
      </div>
    </Drawer>
  )
}
