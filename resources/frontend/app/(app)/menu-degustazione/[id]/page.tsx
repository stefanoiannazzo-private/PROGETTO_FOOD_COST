'use client'

import { useParams } from 'next/navigation'
import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { PageHead } from '@/components/AppShell'
import { MenuEditor, menuFromApi } from '@/components/MenuEditor'
import { ErrorBox, Skeleton } from '@/components/ui'

export default function TastingMenuPage() {
  const { id } = useParams<{ id: string }>()
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const q = useQuery({ queryKey: ['menu', id], queryFn: () => api.get<any>(`/menus/${id}`), staleTime: Infinity, refetchOnWindowFocus: false })
  if (q.isLoading) return <Skeleton rows={8} />
  if (q.error) return <ErrorBox error={q.error} retry={() => void q.refetch()} />
  const m = q.data
  return (
    <>
      <PageHead title={m.name} sub={`${m.status === 'archived' ? 'Archiviato · ' : ''}${m.reservations ? `usato in ${m.reservations} prenotazion${m.reservations === 1 ? 'e' : 'i'}` : 'Menu degustazione'}`} />
      <MenuEditor key={`${id}-${m.updatedAt}`} menuId={id} initial={menuFromApi(m)} reservations={m.reservations} />
    </>
  )
}
