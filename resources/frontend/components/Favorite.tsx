'use client'

/** NUOVO (D39) — stellina dei prodotti preferiti del locale. */
import { useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { errorMessage, useToast } from '@/components/ui'

const STAR = 'M12 2.8l2.84 5.76 6.36.92-4.6 4.49 1.08 6.33L12 17.3l-5.68 3 1.08-6.33-4.6-4.49 6.36-.92z'

export function StarMark({ on, size = 16 }: { on: boolean; size?: number }) {
  return (
    <svg className={`fav-star${on ? ' on' : ''}`} width={size} height={size} viewBox="0 0 24 24" strokeWidth="1.8" strokeLinejoin="round" aria-hidden="true">
      <path d={STAR} />
    </svg>
  )
}

/** Pulsante stellina: si accende/spegne con un tocco, senza aprire la scheda. */
export function FavoriteStar({ id, name, on, canEdit, size = 20 }: { id: string; name: string; on: boolean; canEdit: boolean; size?: number }) {
  const qc = useQueryClient()
  const toast = useToast()
  const [local, setLocal] = useState<boolean | null>(null)
  const [busy, setBusy] = useState(false)
  const value = local ?? on
  if (!canEdit) return value ? <span className="fav-btn" title="Preferito"><StarMark on size={size} /></span> : null
  return (
    <button
      type="button"
      className="fav-btn"
      aria-pressed={value}
      aria-label={value ? `Togli ${name} dai preferiti` : `Segna ${name} come preferito`}
      title={value ? 'Preferito: compare per primo nelle ricette' : 'Segna come preferito'}
      disabled={busy}
      onClick={async (e) => {
        e.preventDefault()
        e.stopPropagation()
        const next = !value
        setLocal(next)
        setBusy(true)
        try {
          await api.put(`/ingredients/${id}/favorite`, { favorite: next })
          await qc.invalidateQueries({ queryKey: ['ingredients'] })
          await qc.invalidateQueries({ queryKey: ['ingredient', id] })
          setLocal(null)
        } catch (err) {
          setLocal(null)
          toast(errorMessage(err), 'err')
        } finally {
          setBusy(false)
        }
      }}
    >
      <StarMark on={value} size={size} />
    </button>
  )
}
