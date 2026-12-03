/** NUOVO (D41) — «Simula un aumento di prezzo» (simula_variazione_prezzo): cursore per provare altre percentuali. */
import { call, errorBox, esc, eur, header, on, pct, start, type Ctx, type Data } from './common'

let last: Data | null = null

function view(d: Data, busy = false): string {
  const p = d.prodotto
  const v = Number(p.variazione_percento)
  let h = header(`Se ${p.nome} cambia prezzo…`, `da ${eur(p.prezzo_attuale)} a <b>${eur(p.prezzo_simulato)}</b> al ${esc(p.unita)} · simulazione, non modifica nulla`)
  h += `<div class="row" style="margin:6px 0 4px"><span class="faint">-30%</span><input class="grow" type="range" min="-30" max="50" step="1" value="${Math.round(v)}" data-action="pct" aria-label="Variazione percentuale"><span class="faint">+50%</span><b style="min-width:58px;text-align:right" class="${v > 0 ? 'up' : 'down'}">${v > 0 ? '+' : ''}${pct(v, 0)}</b>${busy ? '<span class="spin"></span>' : ''}</div>`
  const r: Data[] = d.ricette ?? []
  if (!r.length) return h + '<div class="alert">Nessuna ricetta usa questo prodotto.</div>'
  const hasFc = r.some((x) => x.food_cost_dopo !== undefined)
  const hasBe = r.some((x) => x.pareggio_settimana_dopo !== undefined)
  h += `<table><thead><tr><th>Ricetta</th><th class="n">Costo</th>${hasFc ? '<th class="n">Food cost</th>' : ''}${hasBe ? '<th class="n">Pareggio / sett.</th>' : ''}</tr></thead><tbody>${r
    .map((x) => {
      const dc = x.costo_dopo - x.costo_prima
      return `<tr><td>${esc(x.titolo)}<div class="faint">${esc(p.nome)} pesa il ${pct(x.peso_prodotto_nel_costo_percento)} del costo</div></td>
      <td class="n">${x.porzione_dopo !== null ? `${eur(x.porzione_dopo)}<div class="faint">a porzione, ${x.porzione_dopo - x.porzione_prima >= 0 ? '+' : ''}${eur(x.porzione_dopo - x.porzione_prima, 3)}</div>` : `${eur(x.costo_dopo)}<div class="faint">${dc >= 0 ? '+' : ''}${eur(dc)}</div>`}</td>
      ${hasFc ? `<td class="n">${x.food_cost_dopo !== undefined ? `${pct(x.food_cost_prima)} → <b>${pct(x.food_cost_dopo)}</b>` : '—'}</td>` : ''}
      ${hasBe ? `<td class="n">${x.pareggio_settimana_dopo !== undefined ? `${x.pareggio_settimana_prima ?? '—'} → <b>${x.pareggio_settimana_dopo ?? '—'}</b>` : '—'}</td>` : ''}</tr>`
    })
    .join('')}</tbody></table>`
  return h
}

void start('Simulazione prezzo', (d, ctx) => {
  if (!d) return errorBox(ctx)
  last = d
  return view(d)
})

let timer: number | undefined
on('pct', (el, ctx: Ctx) => {
  window.clearTimeout(timer)
  const val = Number((el as HTMLInputElement).value)
  timer = window.setTimeout(async () => {
    if (!last) return
    try {
      const d = await call(ctx, 'simula_variazione_prezzo', { prodotto_id: last.prodotto.id, variazione_percentuale: val })
      ctx.rerender(d)
    } catch (e) {
      el.title = (e as Error).message
    }
  }, 250)
})
