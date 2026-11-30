'use client'

/** NUOVO — pagine pubbliche con i testi legali scritti dal superadmin (Console → Licenze → Landing e registrazione). */
import Link from 'next/link'
import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { BrandLogo } from '@/components/Brand'
import { Skeleton } from '@/components/ui'

export function LegalPage({ page }: { page: 'privacy' | 'condizioni' }) {
  const q = useQuery({ queryKey: ['legal', page], queryFn: () => api.get<{ title: string; text: string; footer: string }>(`/public/legal/${page}`) })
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
      <div className="lp-legal">
        {!q.data ? (
          <Skeleton rows={8} />
        ) : (
          <>
            <h1 style={{ fontSize: 34 }}>{q.data.title}</h1>
            <div className="lp-text">{q.data.text || 'Testo in preparazione.'}</div>
            {q.data.footer ? <p className="small faint">Ricetta Quadra · {q.data.footer}</p> : null}
          </>
        )}
      </div>
    </div>
  )
}
