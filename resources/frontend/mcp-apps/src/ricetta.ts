/** NUOVO (D41) — scheda «Costo della ricetta» (strumento costo_ricetta). */
import { errorBox, esc, eur, header, num, openButton, pct, start } from './common'

void start('Costo della ricetta', (d, ctx) => {
  if (!d) return errorBox(ctx)
  const c = d.costo
  const sub = [d.categoria, d.stato === 'bozza' ? '<span class="pill warn">bozza</span>' : '', d.resa?.porzioni ? `${num(d.resa.porzioni)} porzioni` : '', d.data_costi ? `costi di oggi` : ''].filter(Boolean).join(' · ')
  let h = header(d.titolo, sub, openButton(d.link))
  if (!c) {
    return h + `<div class="alert">Il tuo ruolo non vede i costi.</div>` + (d.componenti?.length ? `<h2>Ingredienti</h2><div class="list">${d.componenti.map((x: any) => `<div class="row"><span class="grow">${esc(x.nome)}</span><span class="muted">${num(x.quantita, 3)} ${esc(x.unita)}</span></div>`).join('')}</div>` : '')
  }
  const m = d.prezzo_menu
  const fc = m?.food_cost_percento
  const fcClass = fc === null || fc === undefined ? '' : fc <= 30 ? 'ok' : fc <= 38 ? 'warn' : 'bad'
  h += `<div class="kpis">
    ${c.porzione !== null ? `<div class="kpi big"><div class="l">A porzione</div><div class="v">${eur(c.porzione)}</div></div>` : ''}
    <div class="kpi"><div class="l">Totale</div><div class="v">${eur(c.totale)}</div></div>
    ${c.al_kg !== null ? `<div class="kpi"><div class="l">Al kg</div><div class="v">${eur(c.al_kg)}</div></div>` : ''}
    ${m ? `<div class="kpi"><div class="l">Food cost</div><div class="v"><span class="pill ${fcClass}" style="font-size:18px">${pct(fc)}</span></div><div class="d">menu ${eur(m.con_iva)} · margine ${eur(m.margine_porzione)}</div></div>` : ''}
  </div>`
  const tot = Number(c.ingredienti ?? 0) + Number(c.manodopera ?? 0) + Number(c.energia ?? 0)
  if (tot > 0) {
    const w = (v: number) => `${((v / tot) * 100).toFixed(2)}%`
    h += `<div class="bar"><span style="width:${w(c.ingredienti)};background:var(--rq-orange)"></span><span style="width:${w(c.manodopera)};background:var(--rq-green)"></span><span style="width:${w(c.energia)};background:#7a8fa6"></span></div>
    <div class="legend"><span><i style="background:var(--rq-orange)"></i>Ingredienti ${eur(c.ingredienti)}</span><span><i style="background:var(--rq-green)"></i>Manodopera ${eur(c.manodopera)}</span><span><i style="background:#7a8fa6"></i>Energia ${eur(c.energia)}</span></div>`
  }
  const rows = [
    ...(d.ingredienti ?? []).map((x: any) => ({ n: x.nome, sub: false, q: `${num(x.quantita, 3)} ${x.unita}`, c: Number(x.costo ?? 0), p: x.prezzo_unitario !== null ? `${eur(x.prezzo_unitario)}/${x.unita_base}` : '' })),
    ...(d.semilavorati ?? []).map((x: any) => ({ n: x.nome, sub: true, q: `${num(x.quantita, 3)} ${x.unita}`, c: Number(x.costo ?? 0), p: '' })),
  ].sort((a, b) => b.c - a.c)
  const max = Math.max(...rows.map((r) => r.c), 0.0001)
  if (rows.length) {
    h += `<h2>Ingredienti</h2><table><thead><tr><th>Ingrediente</th><th class="n">Quantità</th><th class="n">Costo</th></tr></thead><tbody>${rows
      .map((r) => `<tr><td>${esc(r.n)}${r.sub ? ' <span class="pill">semilavorato</span>' : ''}${r.p ? `<div class="faint">${esc(r.p)}</div>` : ''}<div class="share" style="width:${((r.c / max) * 100).toFixed(1)}%"></div></td><td class="n">${esc(r.q)}</td><td class="n">${eur(r.c)}</td></tr>`)
      .join('')}</tbody></table>`
  }
  const other = [...(d.manodopera ?? []).map((x: any) => ({ n: x.nome, m: x.minuti, c: x.costo })), ...(d.strumenti ?? []).filter((x: any) => Number(x.costo) > 0).map((x: any) => ({ n: x.nome, m: x.minuti, c: x.costo }))]
  if (other.length) {
    h += `<h2>Lavoro e strumenti</h2><table><tbody>${other.map((r) => `<tr><td>${esc(r.n)}</td><td class="n muted">${num(r.m, 0)} min</td><td class="n">${eur(r.c)}</td></tr>`).join('')}</tbody></table>`
  }
  if (d.avvisi?.length || !c.completo) {
    h += `<div class="alert warn">${!c.completo ? '<b>Costo incompleto.</b> ' : ''}${[...new Set<string>(d.avvisi ?? [])].slice(0, 4).map(esc).join('<br>')}</div>`
  }
  return h
})
