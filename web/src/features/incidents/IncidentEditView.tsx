'use client'

import { Alert, Box, Button, CircularProgress, Stack, Typography } from '@mui/material'
import Link from 'next/link'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'

import { useIncident } from './api'
import { IncidentForm } from './IncidentForm'
import { incidentToForm } from './schemas'

const t = es.incidents

/** Edición: quien la creó o tiene `incidents.update`, y sin resolver (la API lo resume en `abilities.update`). */
export function IncidentEditView({ id }: { id: number }) {
  const { data: incident, isPending, error, refetch } = useIncident(id, true, { refetchOnWindowFocus: false })

  if (isPending) return <CircularProgress aria-label={es.common.loading} />
  // Un refresco que falla con la ficha ya cargada no desmonta el formulario (se perdería lo escrito).
  if (!incident) return <LoadError error={error} onRetry={refetch} />

  if (!incident.abilities.update) {
    return (
      <Stack spacing={2}>
        <Alert severity="info">{t.notEditable}</Alert>
        <Box>
          <Button component={Link} href={`/incidencias/${id}`} variant="outlined">
            {t.backToDetail}
          </Button>
        </Box>
      </Stack>
    )
  }

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{t.editTitle(incident.code)}</Typography>
      <IncidentForm key={incident.id} incident={incident} defaultValues={incidentToForm(incident)} />
    </Stack>
  )
}
