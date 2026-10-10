'use client'

import { Alert, Box, Button, CircularProgress, Stack, Typography } from '@mui/material'
import Link from 'next/link'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import type { NamedRef } from '@/lib/api/types'

import { useShipment } from './api'
import { shipmentToForm } from './schemas/form'
import { ShipmentForm } from './ShipmentForm'

const t = es.shipments

export function ShipmentEditView({ id, pharmacies }: { id: number; pharmacies: NamedRef[] }) {
  const { data: shipment, isPending, error, refetch } = useShipment(id)

  if (isPending) return <CircularProgress aria-label={es.common.loading} />
  if (error || !shipment) return <LoadError error={error} onRetry={refetch} />

  // Solo borradores y pendientes (la API ya lo refleja en `abilities.update`).
  if (!shipment.abilities.update) {
    return (
      <Stack spacing={2}>
        <Alert severity="info">{t.notEditable}</Alert>
        <Box>
          <Button component={Link} href={`/albaranes/${id}`} variant="outlined">
            {t.backToDetail}
          </Button>
        </Box>
      </Stack>
    )
  }

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{t.editTitle(shipment.code)}</Typography>
      <ShipmentForm
        key={shipment.id}
        shipment={shipment}
        pharmacies={pharmacies}
        defaultValues={shipmentToForm(shipment)}
      />
    </Stack>
  )
}
