'use client'

import { useRouter } from 'next/navigation'

import { DataTable } from '@/components/data/DataTable'
import { useServerList } from '@/components/data/useServerList'
import { es } from '@/i18n/es'

import { useCenterOptions, usePharmacyCenters } from './api'
import { centerColumns } from './columns'

/** Pestaña «Centros» de la ficha de farmacia: los centros visibles que atiende. */
export function PharmacyCentersTable({ pharmacyId }: { pharmacyId: number }) {
  const router = useRouter()
  const options = useCenterOptions()
  const list = useServerList()
  const query = usePharmacyCenters(pharmacyId, list.params)
  const { columns, hiddenFields } = centerColumns({ options: options.data })

  return (
    <DataTable
      label={es.centers.title}
      list={list}
      query={query}
      columns={columns}
      hiddenFields={hiddenFields}
      onRowClick={row => router.push(`/centros/${row.id}`)}
    />
  )
}
