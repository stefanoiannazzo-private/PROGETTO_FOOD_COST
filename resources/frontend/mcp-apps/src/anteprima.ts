/**
 * NUOVO (D41) — anteprima delle modifiche (registra_prezzo, crea_prodotto, crea_ricetta, modifica_ricetta, imposta_prezzo_menu):
 * mostra cosa cambierà e lascia confermare con un pulsante (equivale al «sì» in chat).
 */
import { call, date, errorBox, esc, eur, header, num, on, openButton, pct, start, type Ctx, type Data } from './common'

const TITLES: Record<string, string> = {
  registra_prezzo: 'Nuovo prezzo',
  crea_prodotto: 'Nuovo prodotto',
  crea_ricetta: 'Nuova ricetta',
  modifica_ricetta: 'Modifica ricetta',
  imposta_prezzo_menu: 'Prezzo in menu',
}

function body(d: Data): string {
  switch (d.azione) {
    case 'registra_prezzo': {
      const v = d.variazione_percento
      return `<div class="sub">${esc(d.prodotto.nome)} · ${esc(d.prodotto.fornitore ?? '')}</div><div class="kpis">
        <div class="kpi big"><div class="l">Nuovo prezzo</div><div class="v">${eur(d.prezzo.confezione)}</div><div class="d">${esc(d.prezzo.per)} · dal ${date(d.prezzo.dal)}</div></div>
        <div class="kpi"><div class="l">Al ${esc(d.prezzo.unita)}</div><div class="v">${eur(d.prezzo.unitario)}</div>${d.prima ? `<div class="d">prima ${eur(d.prima.unitario)}</div>` : ''}</div>
        ${v !== null ? `<div class="kpi"><div class="l">Variazione</div><div class="v ${v > 0 ? 'up' : 'down'}">${v > 0 ? '+' : ''}${pct(v)}</div><div class="d">${d.ricette_interessate === 1 ? '1 ricetta ricalcolata' : `${d.ricette_interessate} ricette ricalcolate`}</div></div>` : ''}</div>
        ${v !== null && Math.abs(v) >= 50 ? '<div class="alert warn">Variazione molto grande: controlla che la confezione sia giusta.</div>' : ''}`
    }
    case 'crea_prodotto': {
      const p = d.prodotto
      return `<div class="kpis"><div class="kpi"><div class="l">Prodotto</div><div class="v" style="font-size:16px">${esc(p.nome)}</div><div class="d">${esc(p.categoria)} · ${esc(p.fornitore)}</div></div>
        <div class="kpi"><div class="l">Come si paga</div><div class="v" style="font-size:16px">${esc(p.come_si_paga === 'confezione' ? p.confezione : p.come_si_paga === 'pezzo' ? 'al pezzo' : 'al ' + p.come_si_paga)}</div>${p.peso_pezzo_g ? `<div class="d">pezzo da ${num(p.peso_pezzo_g)} g</div>` : ''}</div>
        ${p.prezzo !== null ? `<div class="kpi"><div class="l">Prezzo</div><div class="v">${eur(p.prezzo)}</div>${p.prezzo_unitario !== null ? `<div class="d">${eur(p.prezzo_unitario)} al ${esc(p.unita)}</div>` : ''}</div>` : ''}</div>
        ${d.simili_gia_presenti?.length ? `<div class="alert warn">Prodotti simili già presenti: ${d.simili_gia_presenti.map((x: Data) => `${esc(x.nome)} (${esc(x.fornitore ?? '—')})`).join(', ')}</div>` : ''}`
    }
    case 'crea_ricetta': {
      const c = d.costo
      return `<div class="sub">${esc(d.ricetta.titolo)}${d.ricetta.categoria ? ' · ' + esc(d.ricetta.categoria) : ''} · <span class="pill warn">bozza</span></div>
        ${c ? `<div class="kpis"><div class="kpi big"><div class="l">${c.porzione !== null ? 'A porzione' : 'Costo ingredienti'}</div><div class="v">${eur(c.porzione ?? c.totale)}</div><div class="d">totale ${eur(c.totale)}</div></div>${d.prezzo_menu?.food_cost_percento !== undefined ? `<div class="kpi"><div class="l">Food cost</div><div class="v">${pct(d.prezzo_menu.food_cost_percento)}</div><div class="d">menu ${eur(d.prezzo_menu.con_iva)}</div></div>` : ''}</div>` : ''}
        <h2>Ingredienti</h2><table><tbody>${d.ingredienti.map((x: Data) => `<tr><td>${esc(x.nome)}</td><td class="n">${num(x.quantita, 3)} ${esc(x.unita)}</td></tr>`).join('')}</tbody></table>
        ${c && !c.completo ? `<div class="alert warn">Costo incompleto: ${c.avvisi.slice(0, 3).map(esc).join('; ')}</div>` : ''}`
    }
    case 'modifica_ricetta': {
      const a = d.costo_prima, b = d.costo_dopo
      return `<div class="sub">${esc(d.ricetta.titolo)}</div><div class="list" style="margin-top:8px">${d.modifiche.map((m: string) => `<div>${esc(m)}</div>`).join('')}</div>
        ${a && b ? `<div class="kpis"><div class="kpi"><div class="l">Costo prima</div><div class="v">${eur(a.porzione ?? a.totale)}</div></div><div class="kpi big"><div class="l">Costo dopo</div><div class="v">${eur(b.porzione ?? b.totale)}</div><div class="d">${b.porzione !== null ? 'a porzione' : 'totale'}</div></div></div>` : ''}
        ${d.usata_in?.length ? `<div class="faint" style="margin-top:8px">Cambia anche: ${d.usata_in.map(esc).join(', ')}</div>` : ''}`
    }
    case 'imposta_prezzo_menu': {
      const a = d.prima, b = d.dopo
      return `<div class="sub">${esc(d.ricetta.titolo)}</div><div class="kpis"><div class="kpi big"><div class="l">Prezzo in menu</div><div class="v">${eur(b.con_iva)}</div><div class="d">${a ? 'prima ' + eur(a.con_iva) : 'IVA ' + num(b.iva_percento) + '% inclusa'}</div></div>
        <div class="kpi"><div class="l">Food cost</div><div class="v">${pct(b.food_cost_percento)}</div>${a ? `<div class="d">prima ${pct(a.food_cost_percento)}</div>` : ''}</div><div class="kpi"><div class="l">Margine a porzione</div><div class="v">${eur(b.margine_porzione)}</div></div></div>`
    }
  }
  return ''
}

let lastAction = ''
let lastCode = ''

void start('Anteprima', (d, ctx) => {
  if (!d) return errorBox(ctx)
  lastAction = String(d.azione ?? '')
  lastCode = String(d.codice_conferma ?? '')
  const title = TITLES[d.azione] ?? 'Modifica'
  if (d.salvato) return header(title, '<span class="pill ok">salvato ✓</span>', openButton(d.link)) + body(d)
  return `${header(title, '<span class="pill warn">anteprima · non ancora salvato</span>')}${body(d)}
    <div class="row" style="margin-top:14px"><button class="primary" data-action="confirm">Conferma e salva</button><span class="faint">oppure rispondi in chat</span></div>`
})

on('confirm', async (el, ctx: Ctx) => {
  ;(el as HTMLButtonElement).disabled = true
  el.innerHTML = '<span class="spin" style="display:inline-block;vertical-align:-2px"></span> Salvo…'
  try {
    if (!lastAction) throw new Error('Operazione sconosciuta: conferma in chat.')
    const d = await call(ctx, lastAction, { ...ctx.args, conferma: true, codice_conferma: lastCode })
    ctx.rerender(d)
    try {
      await ctx.app.updateModelContext({ content: [{ type: 'text', text: `La persona ha confermato dalla scheda: ${d._text ?? 'salvato'}` }] })
    } catch {
      /* l'ospite può non supportarlo */
    }
  } catch (e) {
    el.outerHTML = `<div class="alert bad">${esc((e as Error).message)}</div>`
  }
})
