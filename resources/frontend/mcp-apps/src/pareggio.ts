/** NUOVO (D41) — «Redditività e pareggio» (redditivita). */
import { errorBox, esc, eur, header, num, openButton, pct, start, type Data } from './common'

void start('Pareggio', (d, ctx) => {
  if (!d) return errorBox(ctx)
  const f = d.costi_fissi
  const r = d.piatto_riferimento
  const w = d.settimana
  let h = header('Redditività', `${d.giorni_apertura_settimana ?? '—'} giorni di apertura a settimana`, openButton(d.link))
  h += `<div class="kpis">${r && r.pareggio_settimana ? `<div class="kpi big"><div class="l">Per andare in pari</div><div class="v">${num(r.pareggio_settimana, 0)}</div><div class="d">${esc(r.titolo)} a settimana · ${num(r.pareggio_giorno, 0)} al giorno</div></div>` : ''}
    <div class="kpi"><div class="l">Costi fissi</div><div class="v">${eur(f.settimanali, 0)}</div><div class="d">a settimana · ${eur(f.mensili, 0)} al mese</div></div>
    <div class="kpi"><div class="l">Per giorno di apertura</div><div class="v">${eur(f.per_giorno_apertura, 0)}</div></div></div>`
  if (w?.con_vendite) {
    const done = Math.max(0, Math.min(100, (Number(w.margine_realizzato) / Number(f.settimanali)) * 100))
    h += `<h2>Questa settimana</h2><div class="bar" style="height:14px"><span style="width:${done.toFixed(1)}%;background:var(--rq-green)"></span></div>
    <div class="legend"><span>Incasso ${eur(w.incasso)}</span><span>Margine ${eur(w.margine_realizzato)}</span><span>${Number(w.mancano_al_pareggio) > 0 ? `mancano <b>${eur(w.mancano_al_pareggio)}</b>` : '<b class="down">in pari ✓</b>'}</span><span>${num(w.piatti_venduti, 0)} piatti · ${num(w.coperti, 0)} coperti</span></div>`
  }
  const dishes: Data[] = d.piatti ?? []
  if (dishes.length) {
    const max = Math.max(...dishes.map((x) => Number(x.margine)))
    h += `<h2>Margine per piatto</h2><table><thead><tr><th>Piatto</th><th class="n">Menu</th><th class="n">Margine</th><th class="n">Pari / sett.</th></tr></thead><tbody>${dishes
      .slice(0, 15)
      .map((x) => `<tr><td>${esc(x.titolo)}<div class="hbar" style="margin-top:4px;width:${((Number(x.margine) / max) * 100).toFixed(1)}%"></div></td><td class="n">${eur(x.prezzo_menu)}</td><td class="n">${eur(x.margine)}<div class="faint">${pct(x.margine_percento)}</div></td><td class="n">${x.pareggio_settimana ?? '—'}</td></tr>`)
      .join('')}</tbody></table>`
  }
  if (d.senza_prezzo_o_porzioni) h += `<div class="faint" style="margin-top:8px">${d.senza_prezzo_o_porzioni} ricette senza prezzo in menu o porzioni non sono nel calcolo.</div>`
  return h
})
