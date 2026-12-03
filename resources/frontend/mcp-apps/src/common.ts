/**
 * NUOVO (D41) — base comune delle schede MCP Apps di Ricetta Quadra: collegamento all'app ospite (Claude, ChatGPT…),
 * tema chiaro/scuro e colori dell'ospite, formattazione all'italiana, piccoli aiuti per l'HTML.
 */
import { App, applyDocumentTheme, applyHostFonts, applyHostStyleVariables, type McpUiHostContext } from '@modelcontextprotocol/ext-apps'
import './styles.css'

export type Data = Record<string, any>
export interface Ctx {
  app: App
  args: Record<string, unknown>
  isError: boolean
  text: string
  rerender: (data: Data | null) => void
}

const root = () => document.getElementById('root') as HTMLElement

export function esc(v: unknown): string {
  return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] as string)
}

const nf = (d: number) => new Intl.NumberFormat('it-IT', { minimumFractionDigits: d, maximumFractionDigits: d })
export const eur = (v: unknown, d = 2) => (v === null || v === undefined || v === '' || Number.isNaN(Number(v)) ? '—' : `${nf(d).format(Number(v))} €`)
export const num = (v: unknown, d = 2) => (v === null || v === undefined || v === '' ? '—' : new Intl.NumberFormat('it-IT', { maximumFractionDigits: d }).format(Number(v)))
export const pct = (v: unknown, d = 1) => (v === null || v === undefined ? '—' : `${nf(d).format(Number(v))}%`)
export const date = (v: unknown) => {
  if (!v) return '—'
  const s = String(v).slice(0, 10).split('-')
  return s.length === 3 ? `${s[2]}/${s[1]}/${s[0]}` : String(v)
}
export const signed = (v: number | null | undefined, f: (x: number) => string) => (v === null || v === undefined ? '—' : `${v > 0 ? '+' : ''}${f(v)}`)

export function header(title: string, sub = '', right = ''): string {
  return `<div class="rq-head"><div class="grow"><div class="rq-brand"><span class="rq-dot"></span>Ricetta <b>Quadra</b></div><h1>${esc(title)}</h1>${sub ? `<div class="sub">${sub}</div>` : ''}</div>${right}</div>`
}

function applyCtx(c?: McpUiHostContext) {
  if (!c) return
  if (c.theme) {
    applyDocumentTheme(c.theme)
    document.documentElement.dataset.theme = c.theme
  }
  if (c.styles?.variables) applyHostStyleVariables(c.styles.variables)
  if (c.styles?.css?.fonts) applyHostFonts(c.styles.css.fonts)
}

/** Avvia la scheda: mostra l'attesa, poi chiama render con i dati strutturati dello strumento. */
export async function start(name: string, render: (data: Data | null, ctx: Ctx) => string | void, opts: { initial?: (ctx: Ctx) => string } = {}) {
  root().innerHTML = '<div class="loading"><span class="spin"></span>Ricetta Quadra sta preparando i dati…</div>'
  const app = new App({ name: `Ricetta Quadra · ${name}`, version: '1.0.0' })
  const ctx: Ctx = { app, args: {}, isError: false, text: '', rerender: () => undefined }
  ctx.rerender = (data) => {
    const html = render(data, ctx)
    if (typeof html === 'string') root().innerHTML = `<div class="rq">${html}</div>`
    bind(ctx)
  }
  app.ontoolinput = (p) => {
    ctx.args = (p.arguments as Record<string, unknown>) ?? {}
    if (opts.initial) {
      root().innerHTML = `<div class="rq">${opts.initial(ctx)}</div>`
      bind(ctx)
    }
  }
  app.ontoolresult = (p) => {
    ctx.isError = !!p.isError
    ctx.text = ((p.content ?? []) as { type: string; text?: string }[]).filter((c) => c.type === 'text').map((c) => c.text ?? '').join('\n').split('\n\nDati:')[0] ?? ''
    ctx.rerender(ctx.isError ? null : ((p.structuredContent as Data) ?? null))
  }
  app.ontoolcancelled = () => {
    root().innerHTML = '<div class="rq"><div class="alert warn">Operazione annullata.</div></div>'
  }
  app.onhostcontextchanged = (c) => applyCtx(c as McpUiHostContext)
  await app.connect()
  applyCtx(app.getHostContext())
}

/** Errore dello strumento (testo per la persona). */
export function errorBox(ctx: Ctx): string {
  return `<div class="alert bad">${esc(ctx.text || 'Qualcosa non ha funzionato.')}</div>`
}

/** Azioni dichiarate con data-action: i gestori si registrano con on(). */
const handlers: Record<string, (el: HTMLElement, ctx: Ctx) => void | Promise<void>> = {}
export function on(action: string, fn: (el: HTMLElement, ctx: Ctx) => void | Promise<void>) {
  handlers[action] = fn
}
function bind(ctx: Ctx) {
  root()
    .querySelectorAll<HTMLElement>('[data-action]')
    .forEach((el) => {
      const ev = el.tagName === 'INPUT' || el.tagName === 'SELECT' ? 'change' : 'click'
      el.addEventListener(ev, () => {
        const h = handlers[el.dataset.action ?? '']
        if (h) void h(el, ctx)
      })
    })
}
on('open', (el, ctx) => {
  const url = el.dataset.url
  if (url) void ctx.app.openLink({ url })
})

/** Chiama uno strumento del server dalla scheda e restituisce i dati (o lancia l'errore con il testo). */
export async function call(ctx: Ctx, name: string, args: Record<string, unknown>): Promise<Data> {
  const r = await ctx.app.callServerTool({ name, arguments: args })
  const text = ((r.content ?? []) as { type: string; text?: string }[]).map((c) => c.text ?? '').join('\n').split('\n\nDati:')[0] ?? ''
  if (r.isError) throw new Error(text || 'Errore')
  return { ...((r.structuredContent as Data) ?? {}), _text: text }
}

export function openButton(url: string | null | undefined, label = 'Apri in Ricetta Quadra'): string {
  return url ? `<button class="link" data-action="open" data-url="${esc(url)}">${esc(label)} ↗</button>` : ''
}
