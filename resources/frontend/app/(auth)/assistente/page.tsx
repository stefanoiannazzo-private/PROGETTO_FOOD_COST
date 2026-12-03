'use client'

/** NUOVO (D41) — pagina pubblica: come collegare Ricetta Quadra a Claude, ChatGPT e alle altre app compatibili MCP. */
import Link from 'next/link'
import { useState } from 'react'
import { BrandLogo } from '@/components/Brand'
import { Icon } from '@/components/ui'

const EXAMPLES = [
  'Quanto mi costa oggi la lasagna a porzione?',
  'Se il guanciale aumenta del 10%, quante amatriciane devo vendere in più per andare in pari?',
  'Quale mozzarella mi conviene tra quelle che compro?',
  'Crea la ricetta della pizza marinara con 250 g di impasto, 80 g di pomodoro e 5 g di aglio',
  'Registra il nuovo prezzo della farina: 0,95 € al kg da oggi',
  'Ecco la fattura di Marr: carica i prezzi',
]

export default function AssistantPage() {
  const url = `${window.location.origin}/mcp`
  const [copied, setCopied] = useState(false)
  return (
    <div className="auth-wrap">
      <div className="auth-card card card-body stack" style={{ maxWidth: 640 }}>
        <div className="auth-brand">
          <BrandLogo height={56} />
        </div>
        <h1 style={{ marginBottom: 0 }}>Ricetta Quadra dentro Claude e ChatGPT</h1>
        <p className="muted" style={{ margin: 0 }}>
          Chiedi costi, prezzi e margini scrivendo in chat. Le risposte arrivano dai dati del tuo locale, con schede interattive: costo della ricetta, simulazioni, pareggio,
          fatture.
        </p>
        <div className="oa-box stack tight">
          <div className="small" style={{ fontWeight: 600 }}>
            Indirizzo del connettore
          </div>
          <div className="row" style={{ gap: 8, flexWrap: 'wrap' }}>
            <code className="mono" style={{ padding: '8px 10px', border: '1px solid var(--border)', borderRadius: 8, wordBreak: 'break-all' }}>
              {url}
            </code>
            <button
              className="btn sm"
              type="button"
              onClick={async () => {
                try {
                  await navigator.clipboard.writeText(url)
                  setCopied(true)
                } catch {
                  setCopied(false)
                }
              }}
            >
              <Icon name={copied ? 'check' : 'copy'} size={14} /> {copied ? 'Copiato' : 'Copia'}
            </button>
          </div>
        </div>
        <h2 style={{ margin: '6px 0 0' }}>In Claude</h2>
        <ol className="small" style={{ margin: 0, paddingLeft: 20, lineHeight: 1.6 }}>
          <li>
            Apri <strong>Personalizza → Connettori</strong> (sul sito claude.ai o nell’app per computer) e scegli <strong>Aggiungi connettore personalizzato</strong>.
          </li>
          <li>
            Nome: <strong>Ricetta Quadra</strong>. Indirizzo: quello qui sopra. Conferma.
          </li>
          <li>
            Premi <strong>Collega</strong>: si apre Ricetta Quadra, accedi con il tuo account, scegli il locale e premi <strong>Consenti</strong>.
          </li>
          <li>In una nuova chat, attiva Ricetta Quadra tra i connettori e fai la tua domanda.</li>
        </ol>
        <p className="small faint" style={{ margin: 0 }}>
          Nei piani Team ed Enterprise di Claude il connettore lo aggiunge il proprietario dell’organizzazione; poi ognuno si collega con il proprio account Ricetta Quadra.
        </p>
        <h2 style={{ margin: '6px 0 0' }}>In ChatGPT e nelle altre app compatibili MCP</h2>
        <p className="small" style={{ margin: 0 }}>
          Aggiungi un’app o un connettore «MCP» con lo stesso indirizzo (in ChatGPT si trova nelle impostazioni delle app; in alcuni piani va attivata la modalità
          sviluppatore). L’accesso funziona allo stesso modo: Ricetta Quadra chiede il tuo consenso.
        </p>
        <h2 style={{ margin: '6px 0 0' }}>Cosa puoi chiedere</h2>
        <div className="stack tight">
          {EXAMPLES.map((e) => (
            <div key={e} className="oa-row">
              <Icon name="check" size={16} />
              <span>«{e}»</span>
            </div>
          ))}
        </div>
        <h2 style={{ margin: '6px 0 0' }}>Sicurezza</h2>
        <ul className="small" style={{ margin: 0, paddingLeft: 20, lineHeight: 1.6 }}>
          <li>L’assistente non vede mai la tua password e vede solo ciò che vede il tuo ruolo (chi non vede i costi non li vede nemmeno in chat).</li>
          <li>Ogni modifica (prezzi, ricette, fatture) mostra prima un’anteprima: si salva solo dopo il tuo «sì» o il pulsante «Conferma».</li>
          <li>Puoi scollegare l’app quando vuoi da Impostazioni → Assistente AI → App collegate.</li>
          <li>Serve una licenza che includa il servizio «Assistente AI».</li>
        </ul>
        <h2 style={{ margin: '6px 0 0' }} lang="en">
          In English
        </h2>
        <div className="small" lang="en" style={{ lineHeight: 1.6 }}>
          <p style={{ margin: 0 }}>
            Ricetta Quadra is a food-cost app for Italian restaurants. This connector lets Claude, ChatGPT and other MCP clients read and update a restaurant’s data: product
            prices, recipe costs, price-change simulations, break-even and supplier invoices.
          </p>
          <ul style={{ margin: '6px 0 0', paddingLeft: 20 }}>
            <li>Server URL: the address above (Streamable HTTP). Sign-in: OAuth 2.1 with a Ricetta Quadra account; the user picks the restaurant and grants access.</li>
            <li>Read tools answer questions; write tools (prices, recipes, favourites, invoices) first return a preview and save only when called again with confirmation.</li>
            <li>Access follows the user’s role and licence; it can be revoked at any time from Settings → AI assistant → Connected apps.</li>
            <li>The app and its data are in Italian; amounts are in euro.</li>
          </ul>
          <p style={{ margin: '6px 0 0' }}>
            Support: <Link href="/supporto">ricettaquadra.it/supporto</Link>
          </p>
        </div>
        <div className="row" style={{ gap: 10 }}>
          <Link className="btn primary" href="/impostazioni">
            Vai alle impostazioni
          </Link>
          <Link className="btn" href="/">
            Torna a Ricetta Quadra
          </Link>
        </div>
      </div>
    </div>
  )
}
