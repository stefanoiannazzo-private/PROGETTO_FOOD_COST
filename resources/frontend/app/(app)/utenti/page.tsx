'use client'

import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { dateTime } from '@/lib/num'
import { useMe } from '@/lib/session'
import { PageHead } from '@/components/AppShell'
import { Drawer, ErrorBox, errorMessage, Field, fieldErrors, Icon, Skeleton, useToast } from '@/components/ui'

interface Member {
  id: string
  name: string
  email: string
  role: string
  roleLabel: string
  extraPermissions: string[]
  isActive: boolean
  lastLoginAt: string | null
  isSelf: boolean
}
interface Catalog {
  roles: Array<{ value: string; label: string; permissions: string[] }>
  permissions: Array<{ value: string; label: string; grantable: boolean }>
}

export default function UsersPage() {
  const qc = useQueryClient()
  const toast = useToast()
  const q = useQuery({ queryKey: ['users'], queryFn: () => api.get<{ data: Member[]; invitations: Array<{ id: string; email: string; name: string; roleLabel: string; expires_at: string; expired: boolean; mail_status: string | null; mail_at: string | null }> }>('/users') })
  const cat = useQuery({ queryKey: ['users', 'catalog'], queryFn: () => api.get<Catalog>('/users/catalog'), staleTime: Infinity })
  const [editing, setEditing] = useState<Member | 'new' | null>(null)
  // NUOVO (D44): «Invia di nuovo» un invito, con il link da mandare anche su WhatsApp
  const [resent, setResent] = useState<{ email: string; name: string; link: string; mail: string } | null>(null)
  const [busyInv, setBusyInv] = useState<string | null>(null)
  const resend = async (id: string) => {
    setBusyInv(id)
    try {
      const r = await api.post<{ mail: string; inviteLink: string }>(`/users/invitations/${id}/resend`, {})
      const inv = q.data?.invitations.find((i) => i.id === id)
      setResent({ email: inv?.email ?? '', name: inv?.name ?? '', link: r.inviteLink, mail: r.mail })
      qc.invalidateQueries({ queryKey: ['users'] })
    } catch (e) {
      toast(errorMessage(e), 'err')
    } finally {
      setBusyInv(null)
    }
  }
  if (q.error) return <ErrorBox error={q.error} />
  return (
    <>
      <PageHead
        title="Utenti e ruoli"
        sub="Gli utenti sono account di accesso; i dipendenti sono risorse di produzione e si gestiscono a parte."
        actions={
          <button className="btn primary" onClick={() => setEditing('new')}>
            <Icon name="plus" /> Invita utente
          </button>
        }
      />
      {!q.data ? (
        <Skeleton />
      ) : (
        <div className="stack loose">
          <div className="card">
            <table className="table">
              <thead>
                <tr>
                  <th>Nome</th>
                  <th>Email</th>
                  <th>Ruolo</th>
                  <th>Permessi aggiuntivi</th>
                  <th>Ultimo accesso</th>
                  <th>Stato</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {q.data.data.map((m) => (
                  <tr key={m.id}>
                    <td>
                      {m.name} {m.isSelf ? <span className="badge">tu</span> : null}
                    </td>
                    <td>{m.email}</td>
                    <td>{m.roleLabel}</td>
                    <td className="small">{m.extraPermissions.map((p) => cat.data?.permissions.find((x) => x.value === p)?.label ?? p).join(', ') || '—'}</td>
                    <td className="small faint">{dateTime(m.lastLoginAt)}</td>
                    <td>{m.isActive ? <span className="badge ok">Attivo</span> : <span className="badge">Disattivato</span>}</td>
                    <td className="num">
                      <button className="btn sm" onClick={() => setEditing(m)}>
                        Modifica
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {q.data.invitations.length ? (
            <div className="card">
              <div className="card-head">
                <h2>Inviti in attesa</h2>
              </div>
              <table className="table compact">
                <tbody>
                  {q.data.invitations.map((i) => (
                    <tr key={i.id}>
                      <td>{i.name}</td>
                      <td>{i.email}</td>
                      <td>{i.roleLabel}</td>
                      <td className="small">{i.expired ? <span className="badge warn">Scaduto</span> : `scade ${dateTime(i.expires_at)}`}</td>
                      <td className="small">
                        {i.mail_status === 'sent' ? (
                          `email inviata ${i.mail_at ? dateTime(i.mail_at) : ''}`
                        ) : i.mail_status === 'failed' ? (
                          <span className="badge err">email non partita</span>
                        ) : (
                          <span className="faint">email non inviata</span>
                        )}
                      </td>
                      <td className="num">
                        <button className="btn sm" disabled={busyInv === i.id} onClick={() => void resend(i.id)} title="Crea un nuovo link (il vecchio smette di valere) e rimanda l’email">
                          Nuovo link
                        </button>
                        <button
                          className="btn sm ghost"
                          onClick={async () => {
                            await api.del(`/users/invitations/${i.id}`)
                            qc.invalidateQueries({ queryKey: ['users'] })
                            toast('Invito revocato.')
                          }}
                        >
                          Revoca
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {resent ? (
                <div style={{ margin: 12 }}>
                  <InviteLinkBox link={resent.link} name={resent.name} email={resent.email} mail={resent.mail} resent />
                </div>
              ) : null}
            </div>
          ) : null}
        </div>
      )}
      {editing && cat.data ? <MemberDrawer member={editing === 'new' ? null : editing} catalog={cat.data} onClose={() => setEditing(null)} /> : null}
    </>
  )
}

/** NUOVO (D44) — link dell'invito sempre visibile, con Copia e WhatsApp (come per le aziende nuove in console). */
function InviteLinkBox({ link, name, email, mail, resent }: { link: string; name: string; email: string; mail: string; resent?: boolean }) {
  const toast = useToast()
  const me = useMe()
  const first = name.trim().split(/\s+/)[0] ?? ''
  const text = `Ciao ${first}, ti ho invitato su Ricetta Quadra${me.data?.company ? ` per ${me.data.company.name}` : ''}. Apri questo link e scegli la tua password (vale 7 giorni): ${link}`
  const sent = mail === 'sent'
  return (
    <div className={`alert ${sent ? 'ok' : 'warn'}`}>
      <div className="stack tight" style={{ minWidth: 0, flex: 1 }}>
        <span className="small">
          {sent
            ? `${resent ? 'Email inviata di nuovo' : 'Email inviata'} a ${email}. Puoi anche mandare il link direttamente, per esempio su WhatsApp: vale 7 giorni.`
            : `L’email a ${email} non è partita. Manda tu il link, per esempio su WhatsApp: vale 7 giorni.`}
        </span>
        <input className="input mono" readOnly value={link} onFocus={(e) => e.target.select()} aria-label="Link dell’invito" />
        <div className="row wrap" style={{ gap: 8 }}>
          <button className="btn sm" type="button" onClick={() => void navigator.clipboard?.writeText(link).then(() => toast('Link copiato.'))}>
            <Icon name="copy" /> Copia link
          </button>
          <a className="btn sm" href={`https://wa.me/?text=${encodeURIComponent(text)}`} target="_blank" rel="noopener noreferrer">
            WhatsApp
          </a>
          {typeof navigator !== 'undefined' && 'share' in navigator ? (
            <button className="btn sm ghost" type="button" onClick={() => void navigator.share({ title: 'Invito a Ricetta Quadra', text }).catch(() => undefined)}>
              Condividi…
            </button>
          ) : null}
        </div>
      </div>
    </div>
  )
}

function MemberDrawer({ member, catalog, onClose }: { member: Member | null; catalog: Catalog; onClose: () => void }) {
  const qc = useQueryClient()
  const toast = useToast()
  const [v, setV] = useState({ name: member?.name ?? '', email: member?.email ?? '', role: member?.role ?? 'operator', extra: member?.extraPermissions ?? [], isActive: member?.isActive ?? true })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState('')
  const [devLink, setDevLink] = useState('')
  const [mailSent, setMailSent] = useState(false)
  const rolePerms = new Set(catalog.roles.find((r) => r.value === v.role)?.permissions ?? [])
  const save = async () => {
    setErrors({})
    setError('')
    try {
      if (member) {
        await api.patch(`/users/${member.id}`, { role: v.role, extraPermissions: v.extra, isActive: v.isActive })
        toast('Utente aggiornato.')
        onClose()
      } else {
        const r = await api.post<{ inviteLink?: string; mail: 'sent' | 'outbox' | 'failed' }>('/users/invitations', { name: v.name, email: v.email, role: v.role, extraPermissions: v.extra })
        toast(r.mail === 'sent' ? 'Invito inviato per email.' : 'Invito creato.')
        if (r.inviteLink) {
          setMailSent(r.mail === 'sent')
          setDevLink(r.inviteLink)
        }
        else onClose()
      }
      qc.invalidateQueries({ queryKey: ['users'] })
    } catch (e) {
      setErrors(fieldErrors(e))
      setError(errorMessage(e))
    }
  }
  return (
    <Drawer
      title={member ? `Modifica ${member.name}` : 'Invita utente'}
      onClose={onClose}
      footer={
        <>
          <button className="btn" onClick={onClose}>
            Chiudi
          </button>
          {!devLink ? (
            <button className="btn primary" onClick={save}>
              {member ? 'Salva' : 'Invia invito'}
            </button>
          ) : null}
        </>
      }
    >
      <div className="stack">
        {error ? <div className="alert err">{error}</div> : null}
        {devLink ? <InviteLinkBox link={devLink} name={v.name} email={v.email} mail={mailSent ? 'sent' : 'failed'} /> : null}
        {!member ? (
          <div className="grid-2">
            <Field label="Nome e cognome" htmlFor="u-name" required error={errors.name}>
              <input id="u-name" className="input" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} />
            </Field>
            <Field label="Email" htmlFor="u-email" required error={errors.email}>
              <input id="u-email" className="input" type="email" value={v.email} onChange={(e) => setV({ ...v, email: e.target.value })} />
            </Field>
          </div>
        ) : null}
        <Field label="Ruolo" htmlFor="u-role">
          <select id="u-role" className="input" value={v.role} onChange={(e) => setV({ ...v, role: e.target.value })}>
            {catalog.roles.map((r) => (
              <option key={r.value} value={r.value}>
                {r.label}
              </option>
            ))}
          </select>
        </Field>
        <div className="stack tight">
          <div className="label">Permessi</div>
          {catalog.permissions.map((p) => {
            const fromRole = rolePerms.has(p.value)
            const checked = fromRole || v.extra.includes(p.value)
            return (
              <label key={p.value} className="checkbox" style={{ opacity: !fromRole && !p.grantable ? 0.5 : 1 }}>
                <input
                  type="checkbox"
                  checked={checked}
                  disabled={fromRole || !p.grantable}
                  onChange={(e) => setV({ ...v, extra: e.target.checked ? [...v.extra, p.value] : v.extra.filter((x) => x !== p.value) })}
                />
                {p.label} {fromRole ? <span className="faint small">(dal ruolo)</span> : null}
              </label>
            )
          })}
        </div>
        {member && !member.isSelf ? (
          <label className="checkbox">
            <input type="checkbox" checked={v.isActive} onChange={(e) => setV({ ...v, isActive: e.target.checked })} /> Accesso attivo per questa azienda
          </label>
        ) : null}
      </div>
    </Drawer>
  )
}
