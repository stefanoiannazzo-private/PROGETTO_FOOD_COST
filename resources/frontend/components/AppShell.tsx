'use client'

import Link from 'next/link'
import { usePathname, useRouter } from 'next/navigation'
import { useEffect, useState, type ReactNode } from 'react'
import { useIsFetching, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, ApiError } from '@/lib/api'
import { Landing } from '@/components/Landing'
import { hasModule, moduleForPath, MODULE_LABELS } from '@/lib/modules'
import { useMe, useSwitchCompany, type License } from '@/lib/session'
import { Icon, Skeleton } from './ui'
import { MobileTables } from './MobileTables'
import { Tour } from './Tour'
import { BrandLogo } from './Brand'
import { AccountMenu } from './AccountMenu'
import { BottomNav } from './BottomNav'
import { MonthlyReminder } from './MonthlyReminder'
import { InstallButton, OfflineBanner } from './InstallApp'
import { useAlerts } from './ChangeAlerts'
import { trackPath } from '@/lib/nav-history'

const NAV: Array<{ href: string; label: string; icon: string; perm?: string; adminOnly?: boolean }> = [
  { href: '/', label: 'Dashboard', icon: 'home', perm: 'recipes.read' },
  // NUOVO: area Ordini
  // NUOVO (D43): prenotazioni e clienti
  { href: '/agenda', label: 'Agenda', icon: 'calendar', perm: 'agenda.read' },
  { href: '/clienti', label: 'Clienti', icon: 'users', perm: 'agenda.read' },
  { href: '/sala', label: 'Sala', icon: 'tables', perm: 'orders.take' },
  { href: '/cucina', label: 'Cucina e bancone', icon: 'flame', perm: 'orders.kitchen' },
  { href: '/ordini/menu', label: 'Menu e tavoli', icon: 'list', perm: 'orders.manage' },
  { href: '/statistiche', label: 'Statistiche vendite', icon: 'chart', perm: 'sales.read' },
  { href: '/ricette', label: 'Ricette', icon: 'book', perm: 'recipes.read' },
  // NUOVO (D45): menu degustazione (feste, tavolate, catering, spesa a persona)
  { href: '/menu-degustazione', label: 'Menu degustazione', icon: 'utensils', perm: 'recipes.read' },
  { href: '/ingredienti', label: 'Ingredienti', icon: 'box', perm: 'recipes.read' },
  { href: '/magazzino', label: 'Magazzino', icon: 'warehouse', perm: 'ingredients.manage' },
  // NUOVO (D57): ordini ai fornitori
  { href: '/ordini-fornitori', label: 'Ordini fornitori', icon: 'truck', perm: 'purchases.manage' },
  { href: '/strumenti', label: 'Strumenti', icon: 'tool', perm: 'recipes.read' },
  { href: '/utenze', label: 'Utenze', icon: 'bolt', perm: 'tariffs.read' },
  { href: '/dipendenti', label: 'Dipendenti', icon: 'users', perm: 'employees.read' },
  // NUOVO: coefficiente di redditività, solo per l'amministratore dell'azienda
  { href: '/redditivita', label: 'Redditività', icon: 'trend', adminOnly: true },
  { href: '/importazioni', label: 'Importazioni', icon: 'upload', perm: 'imports.manage' },
  { href: '/utenti', label: 'Utenti', icon: 'key', perm: 'users.manage' },
  { href: '/impostazioni', label: 'Impostazioni', icon: 'settings' },
  // NUOVO: codice promo e link per invitare i colleghi (solo il titolare)
  { href: '/invita-un-collega', label: 'Invita un collega', icon: 'gift', adminOnly: true },
  { href: '/assistenza', label: 'Assistenza', icon: 'lifebuoy' },
]

/** NUOVO: console del superadmin (piattaforma SaaS), visibile solo a chi ha is_platform_admin. */
const PLATFORM_NAV: Array<{ href: string; label: string; icon: string }> = [
  { href: '/piattaforma', label: 'Aziende', icon: 'layers' },
  { href: '/piattaforma/ricette', label: 'Tutte le ricette', icon: 'book' },
  { href: '/piattaforma/modelli', label: 'Ricette modello', icon: 'template' },
  { href: '/piattaforma/prodotti', label: 'Tutti i prodotti', icon: 'box' },
  { href: '/piattaforma/prezzi', label: 'Statistiche prezzi', icon: 'search' },
  { href: '/piattaforma/confronti', label: 'Confronti ricette', icon: 'copy' },
  { href: '/piattaforma/assistenza', label: 'Assistenza clienti', icon: 'lifebuoy' },
  { href: '/piattaforma/email', label: 'Email inviate', icon: 'send' },
  { href: '/piattaforma/promotori', label: 'Promotori', icon: 'gift' },
  { href: '/piattaforma/licenze', label: 'Licenze', icon: 'key' },
  { href: '/piattaforma/incassi', label: 'Incassi', icon: 'euro' },
]

export function AppShell({ children }: { children: ReactNode }) {
  const router = useRouter()
  const pathname = usePathname()
  const qc = useQueryClient()
  const { data: me, isLoading, error } = useMe()
  const switchCompany = useSwitchCompany()
  const [menuOpen, setMenuOpen] = useState(false)
  const fetching = useIsFetching()
  // NUOVO: guida del primo accesso (automatica per l'amministratore che non l'ha ancora vista)
  const [tourOpen, setTourOpen] = useState(false)
  // NUOVO: avvisi di variazione (contatori nel menu), riletti a ogni cambio di pagina
  const alerts = useAlerts()
  useEffect(() => {
    qc.invalidateQueries({ queryKey: ['alerts'] })
    qc.invalidateQueries({ queryKey: ['support', 'tickets'] })
    qc.invalidateQueries({ queryKey: ['support', 'platform-counts'] })
    trackPath(pathname)
  }, [pathname, qc])
  // NUOVO: assistenza — risposte da leggere (cliente) e richieste aperte (supporto)
  const myTickets = useQuery({
    queryKey: ['support', 'tickets'],
    queryFn: () => api.get<{ data: Array<{ status: string; unread: boolean }> }>('/support/tickets'),
    enabled: !!me?.company,
    staleTime: 30_000,
  })
  const staffTickets = useQuery({
    queryKey: ['support', 'platform-counts'],
    queryFn: () => api.get<{ counts: { open: number } }>('/platform/support?status=open'),
    enabled: !!me?.user?.isPlatformAdmin,
    staleTime: 30_000,
  })
  const answered = myTickets.data?.data.filter((t) => t.unread).length ?? 0
  const alertCount = (href: string) =>
    (href === '/ricette' ? alerts.data?.recipes.length : href === '/ingredienti' ? alerts.data?.ingredients.length : href === '/assistenza' ? answered : href === '/piattaforma/assistenza' ? staffTickets.data?.counts.open : 0) ?? 0
  useEffect(() => {
    if (me?.company && me.role === 'admin' && !me.assist && me.tourDone === false && !pathname.startsWith('/piattaforma')) {
      const t = setTimeout(() => setTourOpen(true), 700)
      return () => clearTimeout(t)
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [me?.company?.id, me?.tourDone])

  // NUOVO: chi lavora solo in sala o in cucina entra direttamente nella sua pagina
  useEffect(() => {
    if (!me?.company || pathname !== '/') return
    const p = new Set(me.permissions)
    if ((p.has('recipes.read') || p.has('costs.read')) && hasModule(me, 'food_cost')) return
    if (!hasModule(me, 'food_cost') && hasModule(me, 'orders')) {
      router.replace(p.has('orders.take') ? '/sala' : p.has('orders.kitchen') ? '/cucina' : p.has('orders.manage') ? '/ordini/menu' : '/assistenza')
      return
    }
    if (!hasModule(me, 'food_cost')) {
      router.replace(hasModule(me, 'agenda') && p.has('agenda.read') ? '/agenda' : '/assistenza')
      return
    }
    router.replace(p.has('orders.take') ? '/sala' : p.has('orders.kitchen') ? '/cucina' : p.has('orders.manage') ? '/ordini/menu' : p.has('agenda.read') ? '/agenda' : '/assistenza')
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [me?.company?.id, pathname])

  useEffect(() => {
    const onLicense = () => qc.invalidateQueries({ queryKey: ['me'] })
    window.addEventListener('foodcost:license', onLicense)
    return () => window.removeEventListener('foodcost:license', onLicense)
  }, [qc])

  useEffect(() => {
    const onUnauth = () => {
      if (pathname === '/') return // sulla home senza accesso si vede la landing
      qc.clear()
      router.replace(`/accedi?next=${encodeURIComponent(pathname)}`)
    }
    const onNav = (e: Event) => router.push((e as CustomEvent<string>).detail)
    window.addEventListener('foodcost:unauthorized', onUnauth)
    window.addEventListener('foodcost:navigate', onNav)
    return () => {
      window.removeEventListener('foodcost:unauthorized', onUnauth)
      window.removeEventListener('foodcost:navigate', onNav)
    }
  }, [router, pathname, qc])

  useEffect(() => setMenuOpen(false), [pathname])

  // NUOVO: chi non ha fatto l'accesso e apre la home vede la landing pubblica (non viene mandato all'accesso)
  const showLanding = pathname === '/' && error instanceof ApiError && error.status === 401
  useEffect(() => {
    if (error instanceof ApiError && error.status === 401 && pathname !== '/') router.replace(`/accedi?next=${encodeURIComponent(pathname)}`)
  }, [error, router, pathname])

  // NUOVO: il superadmin senza aziende proprie lavora dalla console della piattaforma
  useEffect(() => {
    if (me?.user?.isPlatformAdmin && !me.company && me.companies.length === 0 && !pathname.startsWith('/piattaforma')) router.replace('/piattaforma')
  }, [me, pathname, router])

  if (showLanding) return <Landing />

  if (isLoading || !me?.user) {
    return (
      <div className="auth-wrap">
        <div className="auth-card card">
          <Skeleton rows={3} />
        </div>
      </div>
    )
  }

  const platform = me.user.isPlatformAdmin
  const onPlatform = pathname === '/piattaforma' || pathname.startsWith('/piattaforma/')

  if (!me.company && !(platform && onPlatform)) {
    return (
      <div className="auth-wrap">
        <div className="auth-card card card-body stack">
          <h1>Scegli l’azienda</h1>
          <p className="muted">Lavori per più aziende: seleziona quella in cui operare. Potrai cambiarla in qualsiasi momento.</p>
          {me.companies.length === 0 ? <div className="alert warn">Il tuo account non è ancora associato a nessuna azienda attiva.</div> : null}
          {me.companies.map((c) => (
            <button key={c.id} className="btn" style={{ justifyContent: 'space-between', height: 44 }} onClick={() => switchCompany(c.id)}>
              <span>{c.name}</span>
              <span className="badge">{c.roleLabel}</span>
            </button>
          ))}
          {platform ? (
            <button className="btn primary" onClick={() => router.push('/piattaforma')}>
              Console piattaforma
            </button>
          ) : null}
          <button className="btn ghost" onClick={() => api.post('/auth/logout').then(() => router.replace('/accedi'))}>
            Esci
          </button>
        </div>
      </div>
    )
  }

  const perms = new Set(me.permissions)
  const isActive = (href: string) => (href === '/' || href === '/piattaforma' ? pathname === href : pathname === href || pathname.startsWith(`${href}/`))

  // NUOVO: barra in basso su smartphone (solo dentro un'azienda; la console piattaforma usa il menu laterale)
  // NUOVO: nel menu solo i servizi inclusi nella licenza
  const sections = me.company ? NAV.filter((n) => (!n.perm || perms.has(n.perm)) && (!n.adminOnly || me.role === 'admin') && hasModule(me, moduleForPath(n.href))) : []
  // NUOVO: camerieri e cucina (senza ricette) hanno in basso le pagine operative; così anche una licenza senza Food cost
  const opsOnly = (!perms.has('recipes.read') && !perms.has('costs.read')) || !hasModule(me, 'food_cost')
  const opsTabs = sections.filter((n) => ['/sala', '/agenda', '/cucina', '/ordini/menu', '/assistenza', '/impostazioni'].includes(n.href))
  const mainTabs = opsOnly ? opsTabs.slice(0, 2) : [NAV.find((n) => n.href === '/ricette')!, { ...NAV.find((n) => n.href === '/ingredienti')!, label: 'Prodotti' }]
  const fourth = opsOnly ? (opsTabs[2] ?? opsTabs[opsTabs.length - 1] ?? NAV[0]!) : me.role === 'admin' && hasModule(me, 'profitability') ? NAV.find((n) => n.href === '/redditivita')! : NAV[0]!
  const fc = hasModule(me, 'food_cost')
  // NUOVO (D43): nuova prenotazione dal «+»
  const agendaQuick = perms.has('agenda.manage') && hasModule(me, 'agenda') ? [{ key: 'p', label: 'Nuova prenotazione', hint: 'Cliente, giorno, ora e persone', icon: 'calendar', path: '/agenda', action: 'nuova-prenotazione' }] : []
  const quick = [
    ...agendaQuick,
    ...(!fc ? [] : [
    perms.has('recipes.manage') ? { key: 'r', label: 'Nuova ricetta', hint: 'Piatto o preparazione', icon: 'book', path: '/ricette/nuova' } : null,
    perms.has('recipes.manage') && hasModule(me, 'menus') ? { key: 'm', label: 'Nuovo menu degustazione', hint: 'Feste, tavolate, catering, spesa a persona', icon: 'utensils', path: '/menu-degustazione/nuovo' } : null,
    perms.has('ingredients.manage') ? { key: 'i', label: 'Nuovo prodotto', hint: 'Ingrediente con il suo prezzo', icon: 'box', path: '/ingredienti', action: 'nuovo-ingrediente' } : null,
    perms.has('imports.manage') && perms.has('ingredients.manage') && perms.has('costs.read')
      ? { key: 'f', label: 'Carica fatture XML', hint: 'Aggiorna i prezzi dalle fatture dei fornitori', icon: 'upload', path: '/importazioni', action: 'fattura' }
      : null,
    perms.has('tariffs.manage') ? { key: 't', label: 'Nuova tariffa', hint: 'Luce, gas o acqua', icon: 'bolt', path: '/utenze', action: 'nuova-tariffa' } : null,
  ].filter((q): q is NonNullable<typeof q> => q !== null)),
  ]
  const bottomNav = !!me.company

  return (
    <div className={bottomNav ? 'shell has-bnav' : 'shell'}>
      {fetching > 0 ? <div className="progress-bar" aria-hidden="true" /> : null}
      {menuOpen ? <div className="scrim" onClick={() => setMenuOpen(false)} /> : null}
      <aside className="sidebar" data-open={menuOpen}>
        <Link href={me.company ? '/' : '/piattaforma'} className="brand" aria-label="Ricetta Quadra, vai alla dashboard">
          <BrandLogo height={38} />
        </Link>
        <nav className="nav" aria-label="Navigazione principale">
          {me.company
            ? sections.map((n) => (
                <Link key={n.href} href={n.href} prefetch aria-current={isActive(n.href) ? 'page' : undefined}>
                  <Icon name={n.icon} />
                  {n.label}
                  {alertCount(n.href) ? (
                    <span className="nav-count" title={n.href === '/ricette' ? 'Ricette con costo cambiato' : n.href === '/assistenza' ? 'Risposte dell’assistenza da leggere' : 'Prodotti con prezzo cambiato'}>
                      {alertCount(n.href)}
                    </span>
                  ) : null}
                </Link>
              ))
            : null}
          {platform ? (
            <>
              <div className="nav-section">Piattaforma</div>
              {PLATFORM_NAV.map((n) => (
                <Link key={n.href} href={n.href} prefetch aria-current={isActive(n.href) ? 'page' : undefined}>
                  <Icon name={n.icon} />
                  {n.label}
                  {alertCount(n.href) ? <span className="nav-count">{alertCount(n.href)}</span> : null}
                </Link>
              ))}
            </>
          ) : null}
        </nav>
        <div className="sidebar-foot stack tight">
          <div className="small">
            <div style={{ fontWeight: 600 }}>{me.user.name}</div>
            <div className="faint">{me.roleLabel ?? (platform ? 'Superadmin' : null)}</div>
          </div>
          <InstallButton />
          <button
            className="btn ghost sm"
            style={{ justifyContent: 'flex-start' }}
            onClick={async () => {
              await api.post('/auth/logout')
              qc.clear()
              router.replace('/accedi')
            }}
          >
            <Icon name="logout" /> Esci
          </button>
        </div>
      </aside>
      <div className="main">
        <header className="topbar">
          <button className="btn ghost icon menu-toggle" onClick={() => setMenuOpen(true)} aria-label="Apri menu">
            <Icon name="menu" />
          </button>
          {/* NUOVO (soluzione C): su smartphone il logo completo al centro della barra */}
          <Link href={me.company ? '/' : '/piattaforma'} className="topbar-logo" aria-label="Ricetta Quadra, vai alla dashboard">
            <BrandLogo height={30} />
          </Link>
          <div className="grow" />
          {me.assist ? (
            <span className="badge warn topbar-assist" title="Stai operando come amministratore di un'azienda cliente: ogni accesso è registrato">
              Assistenza
            </span>
          ) : null}
          {/* su computer il nome dell'azienda resta visibile accanto alle iniziali */}
          <span className="topbar-company muted ellipsis">{me.company ? me.company.name : 'Console piattaforma'}</span>
          <AccountMenu
            me={me}
            onGuide={() => {
              setMenuOpen(false)
              setTourOpen(true)
            }}
          />
        </header>
        <main className="content">
          {/* NUOVO: avviso di scadenza della licenza (titolare) */}
          {me.company && me.license && !me.assist && me.role === 'admin' && (me.license.status === 'expiring' || me.license.status === 'grace') ? <LicenseNotice license={me.license} /> : null}
          {me.company && me.license && !me.assist && (me.license.status === 'blocked' || me.license.status === 'none') && !pathname.startsWith('/assistenza') && !onPlatform ? (
            <LicenseBlocked me={me} />
          ) : me.company && !onPlatform && !hasModule(me, moduleForPath(pathname)) ? (
            <NotIncluded module={moduleForPath(pathname)!} />
          ) : (
            children
          )}
        </main>
        <MobileTables />
        <OfflineBanner />
        {bottomNav ? (
          <BottomNav
            sections={sections}
            platform={platform ? PLATFORM_NAV : []}
            quick={quick}
            main={mainTabs}
            fourth={fourth}
            count={alertCount}
            isActive={isActive}
            onGuide={() => setTourOpen(true)}
          />
        ) : null}
        {tourOpen && me.company ? <Tour me={me} onClose={() => setTourOpen(false)} /> : null}
        {/* NUOVO: promemoria mensile fatture e bollette (non sopra la guida, non in «Assisti», non nella console) */}
        {me.company ? <MonthlyReminder companyId={me.company.id} blocked={tourOpen || !!me.assist || me.tourDone === false || pathname.startsWith('/piattaforma')} /> : null}
      </div>
    </div>
  )
}

/** NUOVO — avviso di licenza in scadenza o scaduta (in tolleranza). */
function LicenseNotice({ license }: { license: License }) {
  const fmt = (d: string | null) => (d ? new Date(`${d}T12:00:00`).toLocaleDateString('it-IT', { day: 'numeric', month: 'long', year: 'numeric' }) : '')
  const trial = license.kind === 'trial'
  return (
    <div className={`alert ${license.status === 'grace' ? 'err' : 'warn'}`} style={{ marginBottom: 14 }}>
      <Icon name="alert" />
      <div className="grow">
        {license.status === 'grace' ? (
          <>
            <strong>{trial ? 'La prova gratuita è finita' : 'La licenza è scaduta'} il {fmt(license.endsOn)}.</strong> Il portale funziona ancora fino al {fmt(license.graceUntil)}, poi si blocca: contatta Ricetta Quadra per {trial ? 'attivare una licenza' : 'rinnovarla'}.
          </>
        ) : (
          <>
            <strong>
              {trial ? 'La prova gratuita' : `La licenza «${license.planName}»`} scade {license.daysLeft === 0 ? 'oggi' : license.daysLeft === 1 ? 'domani' : `tra ${license.daysLeft} giorni`}
            </strong>{' '}
            ({fmt(license.endsOn)}). Contatta Ricetta Quadra per {trial ? 'continuare con una licenza' : 'rinnovarla'} senza interruzioni.
          </>
        )}
      </div>
      <Link className="btn sm" href="/assistenza">
        Contattaci
      </Link>
    </div>
  )
}

/** NUOVO — licenza scaduta oltre la tolleranza (o mai attivata): blocco totale, resta l'assistenza. */
function LicenseBlocked({ me }: { me: NonNullable<ReturnType<typeof useMe>['data']> }) {
  const lic = me.license!
  return (
    <div className="card" style={{ maxWidth: 620, margin: '40px auto' }}>
      <div className="card-body stack" style={{ textAlign: 'center', alignItems: 'center' }}>
        <div className="license-lock" aria-hidden="true">
          <Icon name="key" />
        </div>
        <h1 style={{ margin: 0 }}>{lic.status === 'none' ? 'Licenza non attiva' : lic.kind === 'trial' ? 'La prova gratuita è finita' : 'Licenza scaduta'}</h1>
        <p className="muted" style={{ margin: 0 }}>
          {lic.status === 'none'
            ? `«${me.company?.name}» non ha ancora una licenza attiva.`
            : `La licenza di «${me.company?.name}» è scaduta e il periodo di tolleranza è terminato.`}{' '}
          I tuoi dati sono al sicuro: torneranno disponibili appena la licenza verrà {lic.status === 'none' ? 'attivata' : 'rinnovata'}.
        </p>
        <div className="row" style={{ gap: 8, flexWrap: 'wrap', justifyContent: 'center' }}>
          <Link className="btn primary" href="/assistenza">
            Contatta Ricetta Quadra
          </Link>
        </div>
        {me.companies.length > 1 ? <p className="small faint" style={{ margin: 0 }}>Puoi passare a un'altra azienda dal menu in alto a destra.</p> : null}
      </div>
    </div>
  )
}

/** NUOVO — pagina di un servizio non incluso nella licenza. */
function NotIncluded({ module }: { module: string }) {
  return (
    <div className="card" style={{ maxWidth: 620, margin: '40px auto' }}>
      <div className="card-body stack" style={{ textAlign: 'center', alignItems: 'center' }}>
        <div className="license-lock" aria-hidden="true">
          <Icon name="key" />
        </div>
        <h1 style={{ margin: 0 }}>«{MODULE_LABELS[module] ?? module}» non è incluso</h1>
        <p className="muted" style={{ margin: 0 }}>Questo servizio non fa parte della licenza della tua azienda. Contatta Ricetta Quadra per aggiungerlo.</p>
        <div className="row" style={{ gap: 8 }}>
          <Link className="btn primary" href="/assistenza">
            Contattaci
          </Link>
          <Link className="btn" href="/">
            Torna all'inizio
          </Link>
        </div>
      </div>
    </div>
  )
}

export function PageHead({ title, sub, actions }: { title: ReactNode; sub?: ReactNode; actions?: ReactNode }) {
  return (
    <div className="page-head">
      <div>
        <h1>{title}</h1>
        {sub ? <div className="sub">{sub}</div> : null}
      </div>
      {actions ? <div className="row wrap">{actions}</div> : null}
    </div>
  )
}
