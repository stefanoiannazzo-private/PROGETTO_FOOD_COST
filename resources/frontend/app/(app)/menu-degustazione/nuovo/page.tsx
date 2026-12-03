'use client'

import { PageHead } from '@/components/AppShell'
import { emptyMenu, MenuEditor } from '@/components/MenuEditor'

export default function NewTastingMenuPage() {
  return (
    <>
      <PageHead title="Nuovo menu degustazione" sub="Scegli le ricette per ogni portata: il costo a persona si aggiorna mentre compili." />
      <MenuEditor menuId={null} initial={emptyMenu()} />
    </>
  )
}
