'use client'

import { Alert, CircularProgress } from '@mui/material'
import { useState } from 'react'

import { LoadError } from '@/components/feedback/LoadError'
import { useCenter, useCenterChoices, type CenterChoice } from '@/features/centers/api'
import { es } from '@/i18n/es'
import { todayDate } from '@/lib/dateTime'

import { IncidentForm } from './IncidentForm'
import { emptyIncidentForm } from './schemas'

/**
 * Alta (spec §6.2). Espera a los centros visibles para montar el formulario con su valor inicial: el de `?center_id=`
 * (pestaña del centro) o, si solo hay uno, ese. `useCenterChoices` trae los 100 primeros por nombre: si el de la URL no
 * está entre ellos se pide su ficha y se añade a la lista; si no se ve (404), se ignora.
 */
export function NewIncidentView({ initialCenterId }: { initialCenterId: number | null }) {
  const centers = useCenterChoices(true)
  const listed = initialCenterId !== null && (centers.data ?? []).some(center => center.id === initialCenterId)
  const extra = useCenter(initialCenterId ?? 0, initialCenterId !== null && centers.isSuccess && !listed)
  const [today] = useState(todayDate)

  if (centers.isPending || extra.fetchStatus === 'fetching') return <CircularProgress aria-label={es.common.loading} />
  if (centers.isError) return <LoadError error={centers.error} onRetry={centers.refetch} />

  const choices: CenterChoice[] =
    !listed && extra.data
      ? [...centers.data, { id: extra.data.id, nombre_centro: extra.data.nombre_centro }]
      : centers.data

  if (choices.length === 0) return <Alert severity="info">{es.incidents.noCenters}</Alert>

  const ids = choices.map(center => center.id)
  const centerId =
    initialCenterId !== null && ids.includes(initialCenterId) ? initialCenterId : ids.length === 1 ? ids[0] : null

  return <IncidentForm centers={choices} defaultValues={emptyIncidentForm(centerId, today)} />
}
