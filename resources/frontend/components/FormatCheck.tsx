'use client'

import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { euro, euroPer, num } from '@/lib/num'
import { errorMessage, Icon, useToast } from '@/components/ui'

/** NUOVO (R31) — «Formati da controllare»: pezzi scritti nel nome («Gr90 P48») ma prodotto registrato in un altro modo. */
interface Item {
  id: string
  name: string
  current: { content: string; unit: string; pieceWeightG: string | null }
  proposed: { reason: 'pieces' | 'weight' | 'single_piece'; count: number; piece: { qty: string; unit: string } | null; pieceGrams: string | null; pieceIsVolume: boolean }
  price: { packagePrice: string; now: { value: string; per: string } | null; perPiece: string; perKg: string | null; perKgUnit: string } | null
}

export function useFormatCheck(enabled: boolean) {
  return useQuery({ queryKey: ['ingredients', 'format-check'], queryFn: () => api.get<{ data: Item[] }>('/ingredients/format-check'), enabled, staleTime: 60_000 })
}

export function FormatCheckBanner({ enabled }: { enabled: boolean }) {
  const q = useFormatCheck(enabled)
  const [open, setOpen] = useState(false)
  const n = q.data?.data.length ?? 0
  if (!n) return null
  return (
    <>
      <div className="alert warn" style={{ marginBottom: 12 }}>
        <Icon name="alert" />
        <div className="grow">
          <strong>
            {n === 1 ? '1 prodotto' : `${n} prodotti`} con il formato da controllare
          </strong>
          : il nome dice quanti pezzi contiene la confezione (es. «48 pezzi da 90 g»), ma il prodotto è registrato in un altro modo, quindi il prezzo al kg o al pezzo è sbagliato.
        </div>
        {!open ? (
          <button className="btn sm" onClick={() => setOpen(true)}>
            Controlla
          </button>
        ) : null}
      </div>
      {open ? <FormatCheckPanel items={q.data!.data} onClose={() => setOpen(false)} /> : null}
    </>
  )
}

const fmtCurrent = (it: Item) =>
  it.current.unit === 'pz' ? `${num(it.current.content)} pz${it.current.pieceWeightG ? ` da ${num(it.current.pieceWeightG)} g` : ' · senza peso'}` : `${num(it.current.content)} ${it.current.unit}`

const fmtProposed = (it: Item) => `${it.proposed.count} pz${it.proposed.piece ? ` da ${num(it.proposed.piece.qty)} ${it.proposed.piece.unit}` : ''}`

function FormatCheckPanel({ items, onClose }: { items: Item[]; onClose: () => void }) {
  const qc = useQueryClient()
  const toast = useToast()
  const [sel, setSel] = useState<Set<string>>(() => new Set(items.map((i) => i.id)))
  const [busy, setBusy] = useState(false)
  const toggle = (id: string) => setSel((s) => (s.has(id) ? new Set([...s].filter((x) => x !== id)) : new Set([...s, id])))

  const fix = async () => {
    setBusy(true)
    try {
      const r = await api.post<{ fixed: number; affectedRecipes: unknown[] }>('/ingredients/format-fix', { ids: [...sel] })
      toast(`${r.fixed === 1 ? 'Formato corretto' : `Formato corretto per ${r.fixed} prodotti`}${r.affectedRecipes.length ? ` · ${r.affectedRecipes.length} ricette ricalcolate` : ''}`)
      qc.invalidateQueries({ queryKey: ['ingredients'] })
      onClose()
    } catch (e) {
      toast(errorMessage(e), 'err')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="card" style={{ marginBottom: 12 }}>
      <div className="card-head">
        <h2>Formati da controllare</h2>
      </div>
      <div className="card-body stack">
        <div style={{ overflowX: 'auto' }}>
          <table className="table">
            <thead>
              <tr>
                <th style={{ width: 32 }}>
                  <input
                    type="checkbox"
                    aria-label="Seleziona tutti"
                    checked={sel.size === items.length}
                    onChange={(e) => setSel(e.target.checked ? new Set(items.map((i) => i.id)) : new Set())}
                  />
                </th>
                <th>Prodotto</th>
                <th>Ora</th>
                <th>Correzione</th>
              </tr>
            </thead>
            <tbody>
              {items.map((it) => (
                <tr key={it.id}>
                  <td>
                    <input type="checkbox" aria-label={`Seleziona ${it.name}`} checked={sel.has(it.id)} onChange={() => toggle(it.id)} />
                  </td>
                  <td>{it.name}</td>
                  <td>
                    {fmtCurrent(it)}
                    {it.price?.now ? (
                      <>
                        {' · '}
                        <span style={{ color: it.proposed.reason === 'weight' ? undefined : 'var(--err)' }}>{euroPer(it.price.now.value, it.price.now.per, 2)}</span>
                      </>
                    ) : null}
                  </td>
                  <td>
                    {fmtProposed(it)}
                    {it.price ? (
                      <span style={{ color: 'var(--ok)' }}>
                        {' · '}
                        {euroPer(it.price.perPiece, 'pz', 2)}
                        {it.price.perKg ? ` · ${euroPer(it.price.perKg, it.price.perKgUnit, 2)}` : ''}
                      </span>
                    ) : null}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <p className="small faint" style={{ margin: 0 }}>
          La correzione aggiorna il formato del prodotto, i prezzi già registrati con il formato sbagliato e l’abbinamento con le fatture future. Il prezzo pagato non cambia
          {items[0]?.price ? ` (es. ${euro(items[0].price.packagePrice)} a confezione)` : ''}.
        </p>
        <div className="row" style={{ justifyContent: 'flex-end', gap: 8 }}>
          <button className="btn sm" onClick={onClose}>
            Chiudi
          </button>
          <button className="btn primary sm" onClick={fix} disabled={busy || sel.size === 0}>
            {busy ? 'Correggo…' : `Correggi ${sel.size === 1 ? 'il selezionato' : `i ${sel.size} selezionati`}`}
          </button>
        </div>
      </div>
    </div>
  )
}
