'use client'

/** NUOVO (D48) — prodotti «Da completare» dopo l'importazione automatica delle fatture. */
export interface ReviewNote {
  code: 'category' | 'weight' | 'price' | 'unit'
  text: string
  source?: string
  at?: string
}

export const REVIEW_LABEL: Record<string, string> = { category: 'categoria', weight: 'peso pezzo', price: 'prezzo', unit: 'unità diversa' }

/** NUOVO (D48): etichetta «Da completare» con i motivi (testo completo al passaggio del mouse). */
export function ReviewBadge({ notes }: { notes?: ReviewNote[] | null }) {
  if (!notes?.length) return null
  return (
    <span className="badge warn" title={notes.map((n) => `• ${n.text}${n.source ? ` (${n.source})` : ''}`).join('\n')}>
      da completare: {notes.map((n) => REVIEW_LABEL[n.code] ?? n.code).join(', ')}
    </span>
  )
}
