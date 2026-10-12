'use client'

import { Card, CardContent, CircularProgress, FormControlLabel, FormGroup, Switch, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { NotificationPreferences } from '@/lib/api/types'

import { useNotificationPreferences, useUpdateNotificationPreferences } from './api'
import { toPreferencesPayload, type PreferenceGroup } from './preferences'

const t = es.notifications.email
const TITLE_ID = 'email-preferences-title'

/**
 * «Avisos por email» del perfil (spec 6A §5 y 6B §6.5): se guarda al cambiar. Mientras se guarda, los interruptores quedan con
 * `aria-disabled` (no `disabled`: el navegador sacaría el foco del que se acaba de pulsar), muestran lo que se está
 * guardando e ignoran cambios; así un segundo cambio no sale con el valor viejo del otro grupo.
 */
export function NotificationPreferencesCard() {
  const { enqueueSnackbar } = useSnackbar()
  const preferences = useNotificationPreferences()
  const update = useUpdateNotificationPreferences()

  const change = async (current: NotificationPreferences, group: PreferenceGroup, value: boolean) => {
    if (update.isPending) return

    try {
      await update.mutateAsync(toPreferencesPayload(current, group, value))
      enqueueSnackbar(t.saved, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const body = () => {
    if (preferences.isError && !preferences.data)
      return <LoadError error={preferences.error} onRetry={preferences.refetch} />
    if (preferences.isPending || !preferences.data) return <CircularProgress size={24} aria-label={es.common.loading} />

    const saved = preferences.data
    const shown: NotificationPreferences =
      update.isPending && update.variables ? { ...saved, ...update.variables } : saved

    return (
      <FormGroup>
        <FormControlLabel
          label={t.shipments}
          control={
            <Switch
              checked={shown.shipments}
              slotProps={{ input: { 'aria-disabled': update.isPending } }}
              onChange={(_, checked) => void change(saved, 'shipments', checked)}
            />
          }
        />
        {/* `billing: null`: no es Titular (la API decide; no se deduce de los roles de la sesión). */}
        {shown.billing !== null && (
          <FormControlLabel
            label={t.billing}
            control={
              <Switch
                checked={shown.billing}
                slotProps={{ input: { 'aria-disabled': update.isPending } }}
                onChange={(_, checked) => void change(saved, 'billing', checked)}
              />
            }
          />
        )}
        {/* `incidents: null`: no tiene `incidents.view` (la API decide, como con `billing`). */}
        {shown.incidents !== null && (
          <FormControlLabel
            label={t.incidents}
            control={
              <Switch
                checked={shown.incidents}
                slotProps={{ input: { 'aria-disabled': update.isPending } }}
                onChange={(_, checked) => void change(saved, 'incidents', checked)}
              />
            }
          />
        )}
      </FormGroup>
    )
  }

  return (
    <Card component="section" aria-labelledby={TITLE_ID}>
      <CardContent>
        <Typography id={TITLE_ID} variant="h3" component="h2" mb={1}>
          {t.title}
        </Typography>
        <Typography variant="body2" color="text.secondary" mb={2}>
          {t.help}
        </Typography>
        {body()}
      </CardContent>
    </Card>
  )
}
