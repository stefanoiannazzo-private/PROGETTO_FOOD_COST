/** NUOVO (D41) — «Fattura del fornitore» (carica_fattura / conferma_fattura): caricamento del file, righe, conferma. */
import { call, date, errorBox, esc, eur, header, num, on, start, type Ctx, type Data } from './common'

let inv: Data | null = null
const changes: Record<number, Data> = {}
// NUOVO (D56) — codice dell'anteprima: si registra solo dopo averla vista, con le stesse righe
let code = ''
let codeKey = ''

function righeOf(): Data[] {
  return Object.entries(changes).map(([n, c]) => {
    const line = inv?.righe.find((l: Data) => l.n === Number(n))
    const r: Data = { n: Number(n), azione: c.azione }
    if (c.azione === 'esistente') r.prodotto_id = c.prodotto_id ?? line?.prodotto?.id
    if (c.azione === 'nuovo') {
      r.categoria = c.categoria ?? line?.nuovo?.categoria ?? undefined
      if (c.peso_pezzo) {
        r.peso_pezzo = c.peso_pezzo
        r.unita_pezzo = 'g'
      }
    }
    return r
  })
}

const ready = (): boolean => !!code && codeKey === JSON.stringify(righeOf())

function drop(msg = ''): string {
  return `${header('Carica una fattura', 'File XML della fattura elettronica, anche firmato (.p7m) o in un archivio .zip')}
    <label class="drop" id="drop"><input type="file" accept=".xml,.p7m,.zip" data-action="file" hidden><b>Scegli il file</b> dal computer o dal telefono</label>
    ${msg ? `<div class="alert bad">${esc(msg)}</div>` : ''}`
}

function lineRow(l: Data): string {
  const ch = changes[l.n] ?? {}
  const act = ch.azione ?? l.azione
  const opts = [l.prodotto ? ['esistente', `→ ${l.prodotto.nome}`] : null, ['nuovo', 'nuovo prodotto'], ['ignora', 'ignora']].filter(Boolean) as string[][]
  const needCat = act === 'nuovo'
  const needPiece = act === 'nuovo' && l.nuovo?.confezione && /pz|pezzo/.test(l.nuovo.confezione)
  return `<tr><td><b>${esc(l.descrizione)}</b><div class="faint">${num(l.quantita, 3)} ${esc(l.um ?? '')} × ${eur(l.prezzo_unitario_netto, 3)}${l.ricordata ? ' · abbinamento ricordato' : ''}</div>
    ${needCat ? `<div class="row" style="margin-top:5px"><input type="text" list="cats" placeholder="Categoria" value="${esc(ch.categoria ?? l.nuovo?.categoria ?? '')}" data-action="cat" data-n="${l.n}" style="width:150px">${needPiece ? `<input type="number" min="1" placeholder="peso pezzo g" value="${esc(ch.peso_pezzo ?? '')}" data-action="piece" data-n="${l.n}" style="width:120px">` : ''}<span class="faint">${esc(l.nuovo?.confezione ?? l.nuovo?.come_si_paga ?? '')}</span></div>` : ''}</td>
    <td class="n">${eur(l.totale)}</td>
    <td class="n"><select data-action="act" data-n="${l.n}">${opts.map(([v, t]) => `<option value="${v}"${v === act ? ' selected' : ''}>${esc(t)}</option>`).join('')}</select></td></tr>`
}

function view(f: Data, msg = '', saved = false): string {
  const cats: string[] = f.categorie ?? []
  let h = header(`${f.fornitore} · n. ${f.numero}`, `del ${date(f.data)} · totale ${eur(f.totale)} · ${f.righe_totali} righe`)
  if (saved) return h + `<div class="alert ok">Fattura registrata ✓ ${esc(msg)}</div>`
  h += `<datalist id="cats">${cats.map((c) => `<option value="${esc(c)}">`).join('')}</datalist>`
  h += `<table><thead><tr><th>Riga</th><th class="n">Totale</th><th class="n">Cosa fare</th></tr></thead><tbody>${f.righe.map((l: Data) => lineRow(l)).join('')}</tbody></table>`
  if (msg) h += `<div class="alert warn">${esc(msg)}</div>`
  h += ready()
    ? `<div class="row" style="margin-top:12px"><button class="primary" data-action="save">Conferma la registrazione</button><span class="faint">controlla le righe: i prezzi si registrano alla data della fattura</span></div>`
    : `<div class="row" style="margin-top:12px"><button class="primary" data-action="save">Registra i prezzi</button><span class="faint">alla data della fattura</span></div>`
  return h
}

void start('Fattura', (d, ctx) => {
  if (!d) return inv ? view(inv, ctx.text) : drop(ctx.text)
  if (d.richiedi_file) return drop()
  if (d.caricate) {
    if (!d.caricate.length) return drop(ctx.text)
    inv = d.caricate[0]
    return view(inv!)
  }
  if (d.fattura) {
    inv = d.fattura
    if (Array.isArray(ctx.args?.righe) && !Object.keys(changes).length) {
      for (const r of ctx.args.righe as Data[]) changes[Number(r.n)] = { ...r, peso_pezzo: r.peso_pezzo }
    }
    if (d.codice_conferma && !d.salvato) {
      code = String(d.codice_conferma)
      codeKey = JSON.stringify(righeOf())
    }
    return view(inv!, d.salvato ? ctx.text.replace(/^Fatto: fattura registrata\.\s*/, '') : d.anteprima && inv!.da_completare ? ctx.text : '', !!d.salvato)
  }
  return errorBox(ctx)
}, { initial: () => drop() })

on('file', async (el, ctx: Ctx) => {
  const file = (el as HTMLInputElement).files?.[0]
  if (!file) return
  const label = document.getElementById('drop')
  if (label) label.innerHTML = '<span class="spin" style="display:inline-block"></span> Leggo la fattura…'
  const buf = new Uint8Array(await file.arrayBuffer())
  let bin = ''
  for (let i = 0; i < buf.length; i += 0x8000) bin += String.fromCharCode(...buf.subarray(i, i + 0x8000))
  try {
    const d = await call(ctx, 'carica_fattura', { file_base64: btoa(bin), nome_file: file.name })
    ctx.text = d._text ?? ''
    ctx.rerender(d)
  } catch (e) {
    ctx.text = (e as Error).message
    ctx.rerender(null)
  }
})
on('act', (el, ctx: Ctx) => {
  const n = Number(el.dataset.n)
  changes[n] = { ...(changes[n] ?? {}), azione: (el as HTMLSelectElement).value }
  ctx.text = ''
  if (inv) ctx.rerender({ fattura: inv })
})
on('cat', (el) => {
  const n = Number(el.dataset.n)
  changes[n] = { ...(changes[n] ?? {}), azione: changes[n]?.azione ?? 'nuovo', categoria: (el as HTMLInputElement).value }
})
on('piece', (el) => {
  const n = Number(el.dataset.n)
  changes[n] = { ...(changes[n] ?? {}), azione: changes[n]?.azione ?? 'nuovo', peso_pezzo: Number((el as HTMLInputElement).value) || undefined, unita_pezzo: 'g' }
})
on('save', async (el, ctx: Ctx) => {
  if (!inv) return
  ;(el as HTMLButtonElement).disabled = true
  el.textContent = 'Registro…'
  const righe = righeOf()
  const confirm = ready()
  try {
    const d = await call(ctx, 'conferma_fattura', confirm ? { fattura_id: inv.id, righe, conferma: true, codice_conferma: code } : { fattura_id: inv.id, righe })
    ctx.text = d._text ?? ''
    ctx.rerender(d)
    try {
      await ctx.app.updateModelContext({ content: [{ type: 'text', text: d.salvato ? `La persona ha registrato la fattura dalla scheda: ${ctx.text}` : ctx.text }] })
    } catch {
      /* facoltativo */
    }
  } catch (e) {
    ctx.text = (e as Error).message
    ctx.rerender(inv ? { fattura: inv, anteprima: true } : null)
  }
})
