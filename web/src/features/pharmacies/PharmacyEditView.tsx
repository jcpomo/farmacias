'use client'

import { CircularProgress, Stack, Typography } from '@mui/material'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'

import { usePharmacy } from './api'
import { PharmacyForm } from './PharmacyForm'
import { pharmacyToForm } from './schemas'

export function PharmacyEditView({ id }: { id: number }) {
  const { data: pharmacy, isPending, error, refetch } = usePharmacy(id)

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.pharmacies.edit}</Typography>
      {isPending ? (
        <CircularProgress />
      ) : error || !pharmacy ? (
        <LoadError error={error} onRetry={refetch} />
      ) : (
        <PharmacyForm key={pharmacy.id} pharmacyId={pharmacy.id} defaultValues={pharmacyToForm(pharmacy)} />
      )}
    </Stack>
  )
}
