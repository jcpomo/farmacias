'use client'

import {
  Alert,
  Button,
  Card,
  CardContent,
  List,
  ListItemButton,
  ListItemText,
  Skeleton,
  Stack,
  TextField,
  Typography,
} from '@mui/material'
import dynamic from 'next/dynamic'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Center } from '@/lib/api/types'

import { useGeocode, useUpdateCenterLocation } from './api'
import type { LatLng } from './LocationMap'

const t = es.centers.location

const LocationMap = dynamic(() => import('./LocationMap').then(mod => mod.LocationMap), {
  ssr: false,
  loading: () => <Skeleton variant="rounded" height={320} />,
})

/** La columna es `decimal(10,7)`: se redondea a 7 decimales. */
const round = (value: number) => Math.round(value * 1e7) / 1e7

/** `GET /geocode` admite 200 caracteres como máximo (si no, 422 en `q`). */
const MAX_QUERY = 200

const addressOf = (center: Center) =>
  [center.direccion, center.zip, center.ciudad, center.provincia, center.pais]
    .filter(Boolean)
    .join(', ')
    .slice(0, MAX_QUERY)

export function CenterLocationCard({ center }: { center: Center }) {
  const { enqueueSnackbar } = useSnackbar()
  const save = useUpdateCenterLocation(center.id)
  const geocode = useGeocode()
  const saved: LatLng | null =
    center.latitude !== null && center.longitude !== null ? { lat: center.latitude, lng: center.longitude } : null
  const [editing, setEditing] = useState(false)
  const [draft, setDraft] = useState<LatLng | null>(saved)
  const [query, setQuery] = useState(addressOf(center))
  const canEdit = center.can.update

  const startEditing = () => {
    setDraft(saved)
    setQuery(addressOf(center))
    geocode.reset()
    setEditing(true)
  }

  const search = () => {
    const q = query.trim()
    // Enter no pasa por el botón deshabilitado: sin esta guarda lanzaría peticiones solapadas.
    if (q.length >= 3 && !geocode.isPending) geocode.mutate(q)
  }

  const persist = async (position: LatLng | null) => {
    try {
      await save.mutateAsync(
        position
          ? { latitude: round(position.lat), longitude: round(position.lng) }
          : { latitude: null, longitude: null }
      )
      setEditing(false)
      enqueueSnackbar(position ? t.saved : t.removed, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  return (
    <Card>
      <CardContent>
        <Stack spacing={2}>
          <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={2}>
            <Typography variant="h3">{t.title}</Typography>
            {!editing && canEdit && saved && (
              <Stack direction="row" spacing={1}>
                <Button size="small" onClick={startEditing}>
                  {t.change}
                </Button>
                <Button size="small" color="error" onClick={() => void persist(null)} disabled={save.isPending}>
                  {t.remove}
                </Button>
              </Stack>
            )}
          </Stack>

          {editing ? (
            <>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
                <TextField
                  label={t.searchLabel}
                  value={query}
                  slotProps={{ htmlInput: { maxLength: MAX_QUERY } }}
                  onChange={event => setQuery(event.target.value)}
                  onKeyDown={event => {
                    if (event.key === 'Enter') {
                      event.preventDefault()
                      search()
                    }
                  }}
                  fullWidth
                />
                <Button
                  variant="outlined"
                  onClick={search}
                  disabled={query.trim().length < 3 || geocode.isPending}
                  sx={{ flexShrink: 0 }}
                >
                  {t.search}
                </Button>
              </Stack>
              {geocode.isError && <Alert severity="warning">{toApiError(geocode.error).message}</Alert>}
              {geocode.data &&
                (geocode.data.length === 0 ? (
                  <Typography color="text.secondary">{t.noResults}</Typography>
                ) : (
                  <List dense aria-label={t.results}>
                    {geocode.data.map(result => (
                      <ListItemButton
                        key={`${result.latitude},${result.longitude}`}
                        onClick={() => setDraft({ lat: result.latitude, lng: result.longitude })}
                      >
                        <ListItemText primary={result.label} />
                      </ListItemButton>
                    ))}
                  </List>
                ))}
              <Typography variant="body2" color="text.secondary">
                {t.editHelp}
              </Typography>
              <LocationMap position={draft} editable onChange={setDraft} label={t.mapLabel} />
              <Stack direction="row" spacing={1} justifyContent="flex-end">
                <Button onClick={() => setEditing(false)} disabled={save.isPending}>
                  {es.common.cancel}
                </Button>
                <Button variant="contained" onClick={() => void persist(draft)} disabled={!draft || save.isPending}>
                  {t.save}
                </Button>
              </Stack>
            </>
          ) : saved ? (
            <>
              <LocationMap position={saved} editable={false} label={t.mapLabel} />
              <Typography variant="body2" color="text.secondary">
                {t.coordinates(saved.lat, saved.lng)}
              </Typography>
            </>
          ) : (
            <Stack spacing={1} alignItems="flex-start">
              <Typography color="text.secondary">{t.none}</Typography>
              {canEdit && (
                <Button variant="outlined" onClick={startEditing}>
                  {t.add}
                </Button>
              )}
            </Stack>
          )}
        </Stack>
      </CardContent>
    </Card>
  )
}
