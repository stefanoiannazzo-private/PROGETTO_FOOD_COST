/**
 * NUOVO — servizi delle licenze lato interfaccia: pagine di ogni servizio (uguale a app/Support/Modules.php).
 * REGOLA: una pagina nuova va aggiunta qui sotto il suo servizio (oppure resta «base», sempre disponibile).
 */
import type { Me } from './session'

export const PAGE_MODULES: Record<string, string[]> = {
  food_cost: ['/ricette', '/ingredienti', '/strumenti', '/utenze', '/dipendenti', '/importazioni'],
  profitability: ['/redditivita'],
  orders: ['/sala', '/cucina', '/ordini'],
  sales: ['/statistiche'],
  agenda: ['/agenda', '/clienti'],
  menus: ['/menu-degustazione'],
  stock: ['/magazzino'],
  purchasing: ['/ordini-fornitori'],
  assistant: [],
}

export const MODULE_LABELS: Record<string, string> = { food_cost: 'Food cost', profitability: 'Redditività', orders: 'Ordini e tavoli', sales: 'Statistiche vendite', agenda: 'Agenda', menus: 'Menu degustazione', stock: 'Magazzino', purchasing: 'Ordini fornitori', assistant: 'Assistente AI' }

export function moduleForPath(path: string): string | null {
  if (path === '/') return 'food_cost' // la dashboard riassume ricette e costi
  for (const [m, pages] of Object.entries(PAGE_MODULES)) {
    if (pages.some((p) => path === p || path.startsWith(`${p}/`))) return m
  }
  return null
}

/** Il servizio è incluso nella licenza dell'azienda attiva? (in «Assisti» sempre) */
export function hasModule(me: Me | undefined | null, m: string | null): boolean {
  if (!m) return true
  const lic = me?.license
  if (!lic) return true
  return !!lic.assistAll || lic.modules.includes(m)
}
