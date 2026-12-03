'use client'

/** NUOVO (D41) — Impostazioni → «Assistente AI»: indirizzo da incollare in Claude/ChatGPT e app collegate (con «Scollega»). */
import { useQuery, useQueryClient } from '@tanstack/react-query'
import Link from 'next/link'
import { api } from '@/lib/api'
import { dateTime } from '@/lib/num'
import { hasModule } from '@/lib/modules'
import { useMe } from '@/lib/session'
import { errorMessage, Icon, useToast } from '@/components/ui'

interface Conn {
  id: string
  client: string
  company: string
  user: string
  mine: boolean
  since: string
  lastUsedAt: string | null
}

export function ConnectedApps() {
  const { data: me } = useMe()
  const qc = useQueryClient()
  const toast = useToast()
  const q = useQuery({ queryKey: ['oauth-connections'], queryFn: () => api.get<{ data: Conn[]; mcpUrl: string }>('/oauth/connections') })
  const included = hasModule(me, 'assistant')
  const url = q.data?.mcpUrl ?? `${window.location.origin}/mcp`
  return (
    <div className="card">
      <div className="card-head">
        <h2>Assistente AI (Claude, ChatGPT)</h2>
      </div>
      <div className="card-body stack">
        {!included ? (
          <div className="alert warn">L’Assistente AI non è incluso nella licenza di questo locale. Contatta Ricetta Quadra per aggiungerlo.</div>
        ) : (
          <>
            <p className="small" style={{ margin: 0 }}>
              Usa Ricetta Quadra scrivendo in chat: «quanto mi costa la carbonara?», «se il guanciale aumenta del 10%?». Aggiungi questo indirizzo come <strong>connettore</strong> in Claude (Personalizza → Connettori → Aggiungi connettore personalizzato) o come app in ChatGPT, poi accedi con il tuo account.
            </p>
            <div className="row" style={{ gap: 8, flexWrap: 'wrap' }}>
              <code className="mono" style={{ padding: '8px 10px', border: '1px solid var(--border)', borderRadius: 8, wordBreak: 'break-all' }}>{url}</code>
              <button
                className="btn sm"
                type="button"
                onClick={async () => {
                  try {
                    await navigator.clipboard.writeText(url)
                    toast('Indirizzo copiato.')
                  } catch {
                    toast('Copia non riuscita: seleziona l’indirizzo e copialo a mano.', 'err')
                  }
                }}
              >
                <Icon name="copy" size={14} /> Copia
              </button>
              <Link className="btn ghost sm" href="/assistente">
                Come si collega
              </Link>
            </div>
          </>
        )}
        <div className="section-title">App collegate</div>
        {q.data && q.data.data.length === 0 ? <p className="small muted" style={{ margin: 0 }}>Nessuna app collegata.</p> : null}
        {q.data?.data.map((c) => (
          <div key={c.id} className="cc-row">
            <span>
              <strong>{c.client}</strong>
              <span className="small faint">
                {' '}
                · {c.company}
                {c.mine ? '' : ` · ${c.user}`} · dal {dateTime(c.since)}
                {c.lastUsedAt ? ` · ultimo uso ${dateTime(c.lastUsedAt)}` : ''}
              </span>
            </span>
            <button
              className="btn ghost sm"
              type="button"
              onClick={async () => {
                if (!window.confirm(`Scollegare ${c.client}? Dovrà accedere di nuovo per usare Ricetta Quadra.`)) return
                try {
                  await api.del(`/oauth/connections/${c.id}`)
                  await qc.invalidateQueries({ queryKey: ['oauth-connections'] })
                  toast(`${c.client} scollegato.`)
                } catch (e) {
                  toast(errorMessage(e), 'err')
                }
              }}
            >
              Scollega
            </button>
          </div>
        ))}
      </div>
    </div>
  )
}
