'use client'

/**
 * NUOVO — landing pubblica (home per chi non ha fatto l'accesso): servizi, come funziona, prezzi dei modelli
 * segnati «nella landing», domande frequenti, prova gratuita. I prezzi e la prova arrivano dalla console.
 */
import Link from 'next/link'
import { useEffect } from 'react'
import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { BrandLogo } from '@/components/Brand'

export interface Site {
  plans: Array<{ id: string; name: string; description: string | null; kind: string; durationMonths: number | null; durationDays: number | null; price: string; vatPercent: string; modules: string[] }>
  modules: Array<{ key: string; label: string; description: string }>
  trialDays: number | null
  signupOpen: boolean
  footer: string
  hasPrivacy: boolean
  hasTerms: boolean
  supportEmail: string | null
  supportPhone: string
}

export function useSite() {
  return useQuery({ queryKey: ['public-site'], queryFn: () => api.get<Site>('/public/site'), staleTime: 5 * 60_000 })
}

const SERVICES: Record<string, { title: string; text: string; points: string[]; img: string }> = {
  food_cost: {
    title: 'Quanto ti costa davvero ogni piatto',
    text: 'Ricette con ingredienti, preparazioni, cotture e tempi di lavoro. Il costo si aggiorna da solo quando cambia un prezzo.',
    points: ['Fatture XML e listini dei fornitori: prezzi aggiornati da soli', 'Energia di forni e fornelli, costo del personale al minuto', 'Avvisi quando un prezzo cambia e storico dei prezzi'],
    img: '/app/landing/foodcost.jpg',
  },
  profitability: {
    title: 'Quanti piatti per andare in pari',
    text: 'Inserisci affitto, utenze e stipendi: ti diciamo quante margherite devi vendere a settimana e quanto guadagni su ognuna.',
    points: ['Prezzo di vendita, food cost % e margine per piatto', 'Pareggio settimanale con i giorni di chiusura', 'Con gli ordini: «sei a N piatti dal pareggio» in tempo reale'],
    img: '/app/landing/redditivita.jpg',
  },
  orders: {
    title: 'Dalla sala alla cucina, senza foglietti',
    text: 'Il cameriere prende l’ordine dal telefono o dal tablet con il suo PIN; la comanda arriva in cucina o al bancone con un allarme che non si perde.',
    points: ['Portate, «VIA», note, unione dei tavoli (5 + 6 → 5-6)', 'Menu digitale con il QR sul tavolo', 'Preconto e chiusura del tavolo'],
    img: '/app/landing/sala.jpg',
  },
  sales: {
    title: 'Cosa vendi, quando e a quanto',
    text: 'Incassi, coperti, piatti più venduti, ore di punta, tempi di cucina e di permanenza al tavolo.',
    points: ['Guadagno vero per piatto venduto', 'Giorni e fasce orarie più forti', 'Andamento per cameriere e per sezione del menu'],
    img: '/app/landing/statistiche.jpg',
  },
}

const euro0 = (v: string | number) => Number(v).toLocaleString('it-IT', { minimumFractionDigits: Number(v) % 1 ? 2 : 0, maximumFractionDigits: 2 }) + ' €'
const per = (p: Site['plans'][number]) =>
  p.durationDays ? `${p.durationDays} giorni` : p.durationMonths === 12 ? 'anno' : p.durationMonths === 1 ? 'mese' : p.durationMonths ? `${p.durationMonths} mesi` : ''

export function Landing() {
  const q = useSite()
  const site = q.data
  const days = site?.trialDays ?? 30
  const cta = '/registrati'
  useEffect(() => {
    document.title = 'Ricetta Quadra — il costo vero di ogni piatto'
    let m = document.querySelector('meta[name="robots"]')
    if (m) m.setAttribute('content', 'index, follow')
    m = document.querySelector('meta[name="description"]')
    if (m) m.setAttribute('content', 'Food cost delle ricette dalle fatture dei fornitori, pareggio settimanale, ordini dalla sala alla cucina e statistiche di vendita per ristoranti, pizzerie e bar.')
  }, [])
  const paid = (site?.plans ?? []).filter((p) => p.kind === 'paid')
  const featured = paid.length ? paid.reduce((a, b) => (b.modules.length > a.modules.length || (b.modules.length === a.modules.length && Number(b.price) > Number(a.price)) ? b : a)) : null
  const modules = site?.modules ?? Object.keys(SERVICES).map((k) => ({ key: k, label: k, description: '' }))
  return (
    <div className="lp">
      <header className="lp-head">
        <div className="lp-wrap">
          <Link href="/" aria-label="Ricetta Quadra">
            <BrandLogo height={38} />
          </Link>
          <nav>
            <a href="#servizi">Servizi</a>
            <a href="#come">Come funziona</a>
            {paid.length ? <a href="#prezzi">Prezzi</a> : null}
            <a href="#domande">Domande</a>
          </nav>
          <span className="lp-grow" />
          <Link className="lp-btn" href="/accedi">
            Accedi
          </Link>
          <Link className="lp-btn primary" href={cta}>
            Prova gratis
          </Link>
        </div>
      </header>

      <section className="lp-hero">
        <div className="lp-wrap">
          <div>
            <span className="lp-eyebrow">Per ristoranti, pizzerie e bar</span>
            <h1>
              Il costo vero di ogni piatto.
              <br />
              <em>E quanti ne devi vendere</em> per guadagnare.
            </h1>
            <p className="lp-lead">
              Ricetta Quadra legge le fatture dei fornitori, aggiorna i prezzi da sola e ti dice quanto ti costa ogni ricetta — ingredienti, energia e personale compresi. Poi porta gli ordini dalla sala alla cucina e ti mostra se questa settimana sei già in guadagno.
            </p>
            <div className="lp-ctas">
              <Link className="lp-btn primary big" href={cta}>
                Prova gratis per {days} giorni
              </Link>
              <a className="lp-btn big" href="#servizi">
                Guarda cosa fa
              </a>
            </div>
            <div className="lp-reassure">
              <span>Tutti i servizi inclusi</span>
              <span>Nessuna carta di credito</span>
              <span>Dati in Italia</span>
            </div>
          </div>
          <div className="lp-callout">
            <div className="lp-shot tilt">
              <img src="/app/landing/redditivita.jpg" alt="Redditività: quanti piatti mancano al pareggio della settimana" width={1400} height={984} />
            </div>
            <div className="lp-bubble">
              <strong>Sei a 56 pizze</strong>dal pareggio di questa settimana
            </div>
          </div>
        </div>
      </section>

      <div className="lp-strip">
        <div className="lp-wrap">
          <div>
            <b>Fatture XML</b>
            <span>caricate e lette in automatico, prezzi aggiornati</span>
          </div>
          <div>
            <b>Al centesimo</b>
            <span>ingredienti, energia e personale per ogni porzione</span>
          </div>
          <div>
            <b>Sala → cucina</b>
            <span>comande con allarme sonoro, anche nel locale più rumoroso</span>
          </div>
          <div>
            <b>Dal telefono</b>
            <span>si installa come un’app, su iPhone e Android</span>
          </div>
        </div>
      </div>

      <section id="servizi" className="lp-sec">
        <div className="lp-wrap">
          <h2>{modules.length === 4 ? 'Quattro servizi, un solo portale' : 'I servizi, in un solo portale'}</h2>
          <p className="lp-sub">Parti da quello che ti serve oggi e aggiungi il resto quando vuoi. In prova li hai tutti.</p>
          <div className="lp-services">
            {modules.map((m) => {
              const s = SERVICES[m.key]
              return (
                <div key={m.key} className="lp-svc">
                  <span className="lp-tag">{m.label}</span>
                  <h3>{s?.title ?? m.label}</h3>
                  <p>{s?.text ?? m.description}</p>
                  {s ? (
                    <ul>
                      {s.points.map((p) => (
                        <li key={p}>{p}</li>
                      ))}
                    </ul>
                  ) : null}
                  {s ? (
                    <div className="lp-shot small">
                      <img src={s.img} alt="" loading="lazy" />
                    </div>
                  ) : null}
                </div>
              )
            })}
          </div>
        </div>
      </section>

      <section id="come" className="lp-sec alt">
        <div className="lp-wrap">
          <h2>Pronto in un pomeriggio</h2>
          <p className="lp-sub">Niente installazioni, niente consulenti: una guida ti accompagna al primo accesso.</p>
          <div className="lp-steps">
            <div className="lp-step">
              <h3>Registrati</h3>
              <p>Nome del locale, email e password. Confermi l’email e la prova di {days} giorni parte subito, con tutti i servizi.</p>
            </div>
            <div className="lp-step">
              <h3>Carica fatture e listini</h3>
              <p>Trascina le fatture XML o il listino del fornitore: prodotti e prezzi si creano da soli, con sconti e formati.</p>
            </div>
            <div className="lp-step">
              <h3>Componi le ricette</h3>
              <p>Scegli gli ingredienti e le grammature: costo per porzione, food cost e pareggio sono già calcolati.</p>
            </div>
          </div>
        </div>
      </section>

      {paid.length ? (
        <section id="prezzi" className="lp-sec">
          <div className="lp-wrap">
            <h2>Prezzi chiari</h2>
            <p className="lp-sub">Prezzi IVA esclusa. Inizia con la prova gratuita: scegli la licenza solo quando sei convinto.</p>
            <div className="lp-pricing">
              {site?.trialDays ? (
                <div className="lp-plan">
                  <h3>Prova gratuita</h3>
                  <div className="lp-price">
                    0 € <small>· {site.trialDays} giorni</small>
                  </div>
                  <ul>
                    {modules.map((m) => (
                      <li key={m.key} className="on">
                        {m.label}
                      </li>
                    ))}
                  </ul>
                  <Link className="lp-btn primary" href={cta}>
                    Inizia la prova
                  </Link>
                </div>
              ) : null}
              {paid.map((p) => (
                <div key={p.id} className={`lp-plan ${featured?.id === p.id && paid.length > 1 ? 'featured' : ''}`}>
                  <h3>{p.name}</h3>
                  <div className="lp-price">
                    {euro0(p.price)} <small>+ IVA / {per(p)}</small>
                  </div>
                  {p.description ? <p className="lp-desc">{p.description}</p> : null}
                  <ul>
                    {modules.map((m) => (
                      <li key={m.key} className={p.modules.includes(m.key) ? 'on' : 'off'}>
                        {m.label}
                      </li>
                    ))}
                  </ul>
                  <Link className={`lp-btn ${featured?.id === p.id ? 'primary' : ''}`} href={cta}>
                    Prova gratis, poi scegli
                  </Link>
                </div>
              ))}
            </div>
            <p className="lp-note">Alla fine della prova i tuoi dati restano: scegli la licenza e continui da dove eri rimasto.</p>
          </div>
        </section>
      ) : null}

      <section id="domande" className="lp-sec">
        <div className="lp-wrap lp-faq">
          <h2>Domande frequenti</h2>
          <details open>
            <summary>Serve una carta di credito per la prova?</summary>
            <p>No. Ti registri con email e password e hai {days} giorni con tutti i servizi. Alla fine scegli se continuare.</p>
          </details>
          <details>
            <summary>Cosa succede ai miei dati alla fine della prova?</summary>
            <p>Restano salvati. Per qualche giorno il portale funziona ancora con un avviso, poi si blocca finché non attivi una licenza: ritrovi tutto com’era.</p>
          </details>
          <details>
            <summary>Funziona con le fatture del mio fornitore?</summary>
            <p>Sì, con tutte le fatture elettroniche XML (anche .p7m e .zip) e con i listini in Excel o CSV.</p>
          </details>
          <details>
            <summary>Lo posso usare dal telefono?</summary>
            <p>Sì: si installa come un’app su iPhone e Android, e in sala si usa anche da un tablet condiviso, con un PIN per ogni cameriere.</p>
          </details>
          <details>
            <summary>Il preconto sostituisce lo scontrino?</summary>
            <p>No: il preconto non è un documento fiscale. Lo scontrino resta quello del tuo registratore telematico.</p>
          </details>
        </div>
      </section>

      <section className="lp-sec" style={{ paddingTop: 0 }}>
        <div className="lp-wrap">
          <div className="lp-final">
            <div>
              <h2>Scopri quanto guadagni davvero</h2>
              <p>{days} giorni gratis, tutti i servizi, senza carta di credito.</p>
            </div>
            <div>
              <Link className="lp-btn primary big" href={cta}>
                Crea il tuo account
              </Link>
            </div>
          </div>
        </div>
      </section>

      <footer className="lp-foot">
        <div className="lp-wrap">
          <BrandLogo height={30} />
          <span>
            © {new Date().getFullYear()} Ricetta Quadra{site?.footer ? ` · ${site.footer}` : ''}
          </span>
          <span className="lp-grow" />
          {site?.hasPrivacy ? <Link href="/privacy">Privacy</Link> : null}
          {site?.hasTerms ? <Link href="/condizioni">Condizioni d’uso</Link> : null}
          <Link href="/supporto">Assistenza</Link>
          <Link href="/installa">Installa l’app</Link>
          <Link href="/accedi">Accedi</Link>
        </div>
      </footer>
    </div>
  )
}
