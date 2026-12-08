'use client'

/** NUOVO (D54) — «Sono lo stesso prodotto»: unione manuale dei prodotti selezionati in Ingredienti. */
import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api, type AffectedRecipe } from '@/lib/api'
import { Drawer, ErrorBox, Field, Icon, NumberInput, Skeleton, errorMessage, useToast } from '@/components/ui'

interface Item {
  id: string
  code: string
  name: string
  supplier: string | null
  category: string | null
  pack: string
  dim: 'mass' | 'volume' | 'count'
  unitWeightKg: string | null
  prices: number
  recipes: number
}
interface Preview {
  items: Item[]
  keepId: string
  mixed: boolean
  needsPiece: boolean
  suggestion: { qty: string; unit: 'g' | 'ml' } | null
  blocked: string | null
}

export function MergeDrawer({ ids, onClose, onDone }: { ids: string[]; onClose: () => void; onDone: () => void }) {
  const qc = useQueryClient()
  const toast = useToast()
  const q = useQuery({ queryKey: ['merge-preview', ids.join(',')], queryFn: () => api.get<Preview>('/ingredients/merge-preview', { ids: ids.join(',') }) })
  const [keep, setKeep] = useState<string | null>(null)
  const [piece, setPiece] = useState<string | null>(null)
  const [pieceUnit, setPieceUnit] = useState<'g' | 'ml'>('g')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  useEffect(() => {
    if (!q.data) return
    setKeep((k) => k ?? q.data.keepId)
    if (q.data.suggestion) {
      setPiece((p) => p ?? q.data.suggestion!.qty)
      setPieceUnit(q.data.suggestion.unit)
    }
  }, [q.data])
  const d = q.data
  const kept = d?.items.find((i) => i.id === keep)
  const needPiece = !!d?.needsPiece && !(kept?.unitWeightKg && Number(kept.unitWeightKg) > 0)
  const merge = async () => {
    if (!keep) return
    setBusy(true)
    setError('')
    try {
      const r = await api.post<{ merged: number; prices: number; affectedRecipes: AffectedRecipe[] }>('/ingredients/merge-manual', {
        keepId: keep,
        ids,
        pieceSize: needPiece ? piece : null,
        pieceUnit,
      })
      toast(`${r.merged === 1 ? '1 prodotto unito' : `${r.merged} prodotti uniti`} a «${kept?.name}»; ${r.prices} prezzi spostati.${r.affectedRecipes.length ? ` Ricalcolate ${r.affectedRecipes.length} ricette.` : ''}`)
      await qc.invalidateQueries({ queryKey: ['ingredients'] })
      await qc.invalidateQueries({ queryKey: ['recipes'] })
      onDone()
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Drawer
      title={`Unisci ${ids.length} prodotti`}
      onClose={onClose}
      footer={
        <>
          <button className="btn" onClick={onClose}>
            Annulla
          </button>
          <button className="btn primary" disabled={busy || !d || !!d.blocked || (needPiece && !(Number(piece) > 0))} onClick={() => void merge()}>
            {busy ? <span className="spinner" /> : <Icon name="check" />} Unisci {ids.length} prodotti
          </button>
        </>
      }
    >
      {q.isLoading ? (
        <Skeleton rows={4} />
      ) : q.error ? (
        <ErrorBox error={q.error} />
      ) : d ? (
        <div className="stack">
          <div className="small muted">Quale tieni? Gli altri vengono archiviati, non cancellati.</div>
          <div className="card">
            {d.items.map((i, n) => (
              <label key={i.id} className="row" style={{ gap: 10, padding: '10px 12px', borderTop: n ? '1px solid var(--border)' : undefined, cursor: 'pointer', alignItems: 'flex-start' }}>
                <input type="radio" name="keep" checked={keep === i.id} onChange={() => setKeep(i.id)} style={{ marginTop: 4 }} />
                <div className="grow" style={{ minWidth: 0 }}>
                  <div>
                    <strong>{i.name}</strong> <span className="small faint">{i.code}</span> {keep === i.id ? <span className="badge ok">si tiene</span> : <span className="badge">si unisce</span>}
                  </div>
                  <div className="small faint">
                    {[i.pack, i.supplier, i.category, i.prices === 1 ? '1 prezzo' : `${i.prices} prezzi`, i.recipes ? `usato in ${i.recipes} ${i.recipes === 1 ? 'ricetta' : 'ricette'}` : null].filter(Boolean).join(' · ')}
                  </div>
                </div>
              </label>
            ))}
          </div>
          {d.blocked ? <div className="alert err">{d.blocked}</div> : null}
          {needPiece ? (
            <div className="alert warn" style={{ display: 'block' }}>
              <div style={{ marginBottom: 8 }}>
                <Icon name="alert" /> <strong>Unità diverse</strong> (a peso o volume e a pezzi): quanto pesa o contiene un pezzo? Serve per convertire i prezzi a pezzi e usarlo in ricetta a grammi.
              </div>
              <div className="row" style={{ gap: 8, alignItems: 'flex-end' }}>
                <Field label="Un pezzo">
                  <div style={{ width: 140 }}>
                    <NumberInput value={piece} onChange={setPiece} ariaLabel="Peso o contenuto di un pezzo" />
                  </div>
                </Field>
                <select className="input" style={{ width: 80 }} value={pieceUnit} onChange={(e) => setPieceUnit(e.target.value as 'g' | 'ml')} aria-label="Unità">
                  <option value="g">g</option>
                  <option value="ml">ml</option>
                </select>
                {d.suggestion ? <span className="small faint">proposto dal prodotto da {d.suggestion.qty} {d.suggestion.unit}</span> : null}
              </div>
            </div>
          ) : null}
          <div className="small muted">Prezzi, ricette, menu, magazzino e abbinamenti delle fatture passano al prodotto tenuto. Se nello stesso giorno due prodotti hanno un prezzo, resta quello del prodotto tenuto.</div>
          {error ? <div className="alert err">{error}</div> : null}
        </div>
      ) : null}
    </Drawer>
  )
}
