/** NUOVO (D41) — «Scheda prodotto» (dettaglio_prodotto): prezzo attuale e grafico dello storico. */
import { date, errorBox, esc, eur, header, num, openButton, pct, start, type Data } from './common'

function chart(points: Data[]): string {
  const pts = points.filter((p) => p.unitario !== null).map((p) => ({ t: new Date(p.dal).getTime(), v: Number(p.unitario), p })).sort((a, b) => a.t - b.t)
  if (pts.length < 2) return ''
  const W = 560, H = 150, L = 46, R = 10, T = 10, B = 24
  const now = Date.now()
  const t0 = pts[0]!.t, t1 = Math.max(now, pts[pts.length - 1]!.t)
  const vs = pts.map((p) => p.v)
  let lo = Math.min(...vs), hi = Math.max(...vs)
  if (hi - lo < 1e-9) { lo *= 0.9; hi *= 1.1 }
  const pad = (hi - lo) * 0.15
  lo = Math.max(0, lo - pad); hi += pad
  const x = (t: number) => L + ((t - t0) / Math.max(1, t1 - t0)) * (W - L - R)
  const y = (v: number) => T + (1 - (v - lo) / (hi - lo)) * (H - T - B)
  let d = `M${x(pts[0]!.t)},${y(pts[0]!.v)}`
  for (let i = 1; i < pts.length; i++) d += ` H${x(pts[i]!.t)} V${y(pts[i]!.v)}`
  d += ` H${x(t1)}`
  const ticks = [lo, (lo + hi) / 2, hi]
  return `<svg viewBox="0 0 ${W} ${H}" width="100%" role="img" aria-label="Storico prezzi">
    ${ticks.map((v) => `<line x1="${L}" x2="${W - R}" y1="${y(v)}" y2="${y(v)}" stroke="currentColor" opacity="0.08"/><text x="${L - 6}" y="${y(v) + 4}" text-anchor="end">${num(v, 2)}</text>`).join('')}
    <path d="${d}" fill="none" stroke="var(--rq-brick)" stroke-width="2.2"/>
    ${pts.map((p) => `<circle cx="${x(p.t)}" cy="${y(p.v)}" r="3.5" fill="var(--rq-brick)"><title>${date(p.p.dal)}: ${eur(p.v)}${p.p.fornitore ? ' · ' + esc(p.p.fornitore) : ''}</title></circle>`).join('')}
    <text x="${L}" y="${H - 6}">${date(pts[0]!.p.dal)}</text><text x="${W - R}" y="${H - 6}" text-anchor="end">oggi</text>
  </svg>`
}

void start('Scheda prodotto', (d, ctx) => {
  if (!d) return errorBox(ctx)
  const cur = d.prezzo_attuale
  const hist: Data[] = d.storico_prezzi ?? []
  const first = hist[hist.length - 1]
  const delta = cur && first && hist.length > 1 && first.unitario ? (cur.unitario / first.unitario - 1) * 100 : null
  let h = header(`${d.preferito ? '★ ' : ''}${d.nome}`, `${esc(d.fornitore ?? '')}${d.categoria ? ' · ' + esc(d.categoria) : ''} · confezione ${esc(d.acquisto?.confezione)}`, openButton(d.link))
  if (!d.prezzi_visibili) return h + '<div class="alert">Il tuo ruolo non vede i prezzi.</div>'
  if (!cur) return h + '<div class="alert warn">Nessun prezzo registrato.</div>'
  h += `<div class="kpis"><div class="kpi big"><div class="l">Prezzo attuale</div><div class="v">${eur(cur.unitario)}</div><div class="d">al ${esc(cur.unita)} · dal ${date(cur.dal)}</div></div>
    <div class="kpi"><div class="l">Confezione</div><div class="v">${eur(cur.prezzo_confezione)}</div><div class="d">${esc(cur.per)}</div></div>
    ${delta !== null ? `<div class="kpi"><div class="l">Dal primo prezzo</div><div class="v ${delta > 0 ? 'up' : 'down'}">${delta > 0 ? '+' : ''}${pct(delta)}</div><div class="d">${hist.length} prezzi registrati dal ${date(first?.dal)}</div></div>` : ''}</div>`
  h += chart(hist)
  h += `<h2>Storico</h2><table><thead><tr><th>Dal</th><th>Fornitore</th><th class="n">Pagato</th><th class="n">Al ${esc(cur.unita)}</th></tr></thead><tbody>${hist
    .slice(0, 12)
    .map((p) => `<tr><td>${date(p.dal)}</td><td class="muted">${esc(p.fornitore ?? '—')}${p.fonte ? `<div class="faint">${esc(p.fonte)}</div>` : ''}</td><td class="n">${eur(p.prezzo_confezione)}<div class="faint">${esc(p.per)}</div></td><td class="n"><b>${eur(p.unitario)}</b></td></tr>`)
    .join('')}</tbody></table>`
  if (d.usato_in?.length) h += `<h2>Usato in</h2><div class="muted">${d.usato_in.map((r: Data) => esc(r.titolo)).join(' · ')}</div>`
  return h
})
