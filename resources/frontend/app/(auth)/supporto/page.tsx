'use client'

/** NUOVO (D42) — pagina pubblica dell'assistenza: contatti, link utili. Serve anche come «support URL» nelle directory di Claude e ChatGPT. */
import Link from 'next/link'
import { BrandLogo } from '@/components/Brand'
import { Icon, Skeleton } from '@/components/ui'
import { useSite } from '@/components/Landing'

export default function SupportPage() {
  const q = useSite()
  const s = q.data
  return (
    <div className="lp">
      <header className="lp-head">
        <div className="lp-wrap">
          <Link href="/" aria-label="Ricetta Quadra">
            <BrandLogo height={38} />
          </Link>
          <span className="lp-grow" />
          <Link className="lp-btn" href="/accedi">
            Accedi
          </Link>
        </div>
      </header>
      <div className="lp-legal stack">
        <h1 style={{ fontSize: 34, marginBottom: 0 }}>Assistenza</h1>
        <p className="muted" style={{ margin: 0 }}>
          Per dubbi sull’uso di Ricetta Quadra, sulla licenza o sull’Assistente AI in Claude e ChatGPT, scrivici: rispondiamo nei giorni lavorativi.
          <br />
          <span className="small faint" lang="en">
            Support for Ricetta Quadra and its AI assistant (Claude, ChatGPT). We reply on business days, in Italian or English.
          </span>
        </p>
        {!s ? (
          <Skeleton rows={3} />
        ) : (
          <div className="stack tight">
            {s.supportEmail ? (
              <a className="oa-row" href={`mailto:${s.supportEmail}`}>
                <Icon name="send" size={16} /> <span>{s.supportEmail}</span>
              </a>
            ) : null}
            {s.supportPhone ? (
              <a className="oa-row" href={`tel:${s.supportPhone.replace(/\s+/g, '')}`}>
                <Icon name="phone" size={16} /> <span>{s.supportPhone}</span>
              </a>
            ) : null}
            {!s.supportEmail && !s.supportPhone ? <p className="small muted">Contatti in aggiornamento.</p> : null}
          </div>
        )}
        <h2 style={{ margin: '10px 0 0' }}>Link utili</h2>
        <ul className="small" style={{ margin: 0, paddingLeft: 20, lineHeight: 1.8 }}>
          <li>
            <Link href="/assistente">Collegare Ricetta Quadra a Claude e ChatGPT</Link>
          </li>
          <li>
            <Link href="/installa">Installare l’app sul telefono</Link>
          </li>
          {s?.hasPrivacy ? (
            <li>
              <Link href="/privacy">Informativa privacy</Link>
            </li>
          ) : null}
          {s?.hasTerms ? (
            <li>
              <Link href="/condizioni">Condizioni d’uso</Link>
            </li>
          ) : null}
        </ul>
        {s?.footer ? <p className="small faint">Ricetta Quadra · {s.footer}</p> : null}
      </div>
    </div>
  )
}
