/** NUOVO (D41) — scheda «Prodotti» (cerca_prodotti) e «Confronta prezzi» (confronta_prezzi), con la stellina dei preferiti. */
import { call, date, errorBox, esc, eur, header, on, pct, start, type Data } from './common'

const row = (p: Data, extra = '') => `<div class="row" style="align-items:flex-start">
  <button class="star${p.preferito ? ' on' : ''}" data-action="star" data-id="${esc(p.id)}" data-on="${p.preferito ? '1' : ''}" title="${p.preferito ? 'Togli dai preferiti' : 'Segna come preferito'}">${p.preferito ? '★' : '☆'}</button>
  <div class="grow"><b>${esc(p.nome)}</b><div class="faint">${esc(p.fornitore ?? 'senza fornitore')}${p.ultimo_acquisto ? ` · ultimo acquisto ${date(p.ultimo_acquisto)}` : ''}${p.prezzo?.confezione !== null && p.prezzo?.confezione !== undefined ? ` · ${eur(p.prezzo.confezione)} ${esc(p.prezzo.per)}` : ''}</div>${extra}</div>
  <div style="text-align:right;white-space:nowrap">${p.prezzo ? (p.prezzo.unitario !== null ? `<b>${eur(p.prezzo.unitario)}</b><div class="faint">al ${esc(p.prezzo.unita)}</div>` : '<span class="pill warn">senza prezzo</span>') : ''}</div>
</div>`

void start('Prodotti', (d, ctx) => {
  if (!d) return errorBox(ctx)
  if (d.gruppi) {
    let h = header(`Confronto: ${d.ricerca ?? ''}`, 'Prezzo senza IVA, dal più conveniente')
    if (!d.gruppi.length) return h + `<div class="alert">${esc(ctx.text)}</div>`
    for (const g of d.gruppi) {
      const max = Math.max(...g.prodotti.map((p: Data) => Number(p.prezzo.unitario)))
      h += `<h2>Al ${esc(g.unita)}</h2><div class="list">${g.prodotti
        .map((p: Data, i: number) => row(p, `<div class="row" style="margin-top:5px;gap:6px"><div class="hbar" style="width:${((Number(p.prezzo.unitario) / max) * 70).toFixed(1)}%;${i === 0 || Number(p.differenza_percento) === 0 ? '' : 'background:var(--rq-orange)'}"></div><span class="faint">${i === 0 ? 'il più conveniente' : Number(p.differenza_percento) === 0 ? 'stesso prezzo' : `+${pct(p.differenza_percento)}`}</span></div>`))
        .join('')}</div>`
    }
    return h
  }
  const list: Data[] = d.prodotti ?? []
  let h = header('Prodotti', `${d.totale} trovati${d.totale > list.length ? ` · mostro i primi ${list.length}` : ''} · ★ preferiti in cima`)
  if (!list.length) return h + '<div class="alert">Nessun prodotto trovato.</div>'
  if (d.prezzi_visibili === false) h += '<div class="alert">Il tuo ruolo non vede i prezzi.</div>'
  return h + `<div class="list">${list.map((p) => row(p)).join('')}</div>`
})

on('star', async (el, ctx) => {
  const next = el.dataset.on !== '1'
  el.textContent = next ? '★' : '☆'
  el.classList.toggle('on', next)
  el.dataset.on = next ? '1' : ''
  try {
    await call(ctx, 'segna_preferito', { prodotto_id: el.dataset.id, preferito: next })
  } catch (e) {
    el.textContent = next ? '☆' : '★'
    el.classList.toggle('on', !next)
    el.dataset.on = next ? '' : '1'
    el.title = (e as Error).message
  }
})
