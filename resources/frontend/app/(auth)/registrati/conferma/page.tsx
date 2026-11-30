'use client'

/** NUOVO — conferma dell'email della registrazione alla prova: crea azienda e prova ed entra nel portale. */
import Link from 'next/link'
import { useEffect, useRef, useState } from 'react'
import { useRouter } from 'next/navigation'
import { useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { useQueryParam } from '@/lib/hooks'
import { BrandLogo } from '@/components/Brand'
import { errorMessage } from '@/components/ui'

export default function ConfirmSignupPage() {
  const token = useQueryParam('t') ?? ''
  const router = useRouter()
  const qc = useQueryClient()
  const [error, setError] = useState('')
  const sent = useRef(false)
  useEffect(() => {
    if (!token || sent.current) return
    sent.current = true
    api
      .post('/public/signup/confirm', { token })
      .then((me) => {
        qc.setQueryData(['me'], me)
        router.replace('/')
      })
      .catch((e) => setError(errorMessage(e)))
  }, [token, qc, router])
  return (
    <div className="auth-wrap">
      <div className="auth-card card card-body stack" style={{ textAlign: 'center' }}>
        <div className="auth-brand">
          <BrandLogo height={56} />
        </div>
        {error ? (
          <>
            <h1>Link non valido</h1>
            <p className="muted">{error}</p>
            <Link className="btn primary" href="/registrati">
              Registrati di nuovo
            </Link>
            <Link className="btn" href="/accedi">
              Accedi
            </Link>
          </>
        ) : (
          <>
            <h1>Attivo la tua prova…</h1>
            <p className="muted">Sto creando il tuo spazio su Ricetta Quadra: tra un attimo sei dentro.</p>
            <span className="spinner" style={{ margin: '0 auto' }} />
          </>
        )}
      </div>
    </div>
  )
}
