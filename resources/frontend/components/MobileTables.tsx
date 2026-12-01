'use client'

import { useEffect } from 'react'

/**
 * NUOVO — tabelle su smartphone (≤ 720 px): ogni riga mostra solo il nome (vedi pickPrimary) con una freccia; toccando la riga o la freccia si aprono gli altri dati
 * come «etichetta: valore». Vale per tutte le tabelle `.table` dell'app, senza modificarle una per una:
 * aggiunge solo attributi data-* (React non li gestisce, quindi non vengono sovrascritti).
 * Una tabella può escludersi con data-mobile="off".
 */
const MOBILE = '(max-width: 720px)'

/** Colonne che contengono il nome di ciò che si sta guardando (azienda, prodotto, fornitore…). */
const NAME_HEAD = /^(nome|azienda|locale|prodotto|ingrediente|fornitore|ricetta|piatto|semilavorato|utente|persona|dipendente|strumento|utenza|promotore|modello|sala|tavolo|cliente|agente|categoria|titolo|oggetto|descrizione)\b/i

/**
 * Quale cella resta visibile come titolo della riga su smartphone (aggiornato il 1° dicembre):
 * 1) una cella segnata con data-mtitle; 2) la prima colonna con un nome («Azienda», «Prodotto», «Fornitore»…);
 * 3) la prima cella con un link che non sia un numero o un pulsante; 4) la prima cella.
 */
function pickPrimary(tds: HTMLTableCellElement[], heads: string[]): number {
  const marked = tds.findIndex((td) => td.hasAttribute('data-mtitle'))
  if (marked >= 0) return marked
  const byHead = heads.findIndex((h, i) => i < tds.length && NAME_HEAD.test(h) && (tds[i]?.textContent ?? '').trim() !== '')
  if (byHead >= 0) return byHead
  const byLink = tds.findIndex((td) => {
    const a = td.querySelector('a[href]')
    const txt = (td.textContent ?? '').trim()
    return a && !td.querySelector('a.btn') && /[A-Za-zÀ-ÿ]{3}/.test(txt)
  })
  return byLink >= 0 ? byLink : 0
}

function enhance(root: ParentNode) {
  root.querySelectorAll<HTMLTableElement>('table.table').forEach((t) => {
    if (t.dataset.mobile === 'off') return
    const heads = Array.from(t.querySelectorAll(':scope > thead > tr:last-child > th')).map((th) => (th.textContent ?? '').trim())
    t.querySelectorAll<HTMLTableRowElement>(':scope > tbody > tr').forEach((tr) => {
      const tds = Array.from(tr.children).filter((c): c is HTMLTableCellElement => c.tagName === 'TD')
      // righe di servizio (messaggi, dettagli espansi su più colonne): restano come sono
      if (tds.length < 2 || tds.some((td) => td.colSpan > 1)) {
        delete tr.dataset.mrow
        return
      }
      const primary = pickPrimary(tds, heads)
      tds.forEach((td, i) => {
        if (td.dataset.label !== heads[i]) td.dataset.label = heads[i] ?? ''
        if (i === primary) td.dataset.mprimary = '1'
        else if (td.dataset.mprimary) delete td.dataset.mprimary
      })
      if (!tr.dataset.mrow) tr.dataset.mrow = '1'
    })
    if (!t.dataset.menhanced) t.dataset.menhanced = '1'
  })
}

export function MobileTables() {
  useEffect(() => {
    const mq = window.matchMedia(MOBILE)
    let frame = 0
    const run = () => {
      cancelAnimationFrame(frame)
      frame = requestAnimationFrame(() => enhance(document))
    }
    run()
    const obs = new MutationObserver(run)
    obs.observe(document.body, { childList: true, subtree: true })
    const onClick = (e: MouseEvent) => {
      if (!mq.matches) return
      const target = e.target as HTMLElement
      const tr = target.closest<HTMLTableRowElement>('tr[data-mrow]')
      if (!tr) return
      // link, pulsanti e campi funzionano come sempre (il nome apre la scheda)
      if (target.closest('a,button,input,select,textarea,label,summary')) return
      e.preventDefault()
      e.stopPropagation()
      if (tr.hasAttribute('data-mopen')) tr.removeAttribute('data-mopen')
      else tr.setAttribute('data-mopen', '')
    }
    document.addEventListener('click', onClick, true)
    return () => {
      obs.disconnect()
      cancelAnimationFrame(frame)
      document.removeEventListener('click', onClick, true)
    }
  }, [])
  return null
}
