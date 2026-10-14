'use client'

import {
  Box,
  Button,
  Card,
  CardContent,
  Link as MuiLink,
  List,
  ListItem,
  ListItemText,
  Stack,
  ToggleButton,
  ToggleButtonGroup,
  Typography,
} from '@mui/material'
import Link from 'next/link'
import { useState } from 'react'

import { StatusChip } from '@/components/data/StatusChip'
import { SHIPMENT_STATUSES, STATUS_COLORS, statusLabel } from '@/features/shipments/labels'
import { es } from '@/i18n/es'
import type { DashboardShipments } from '@/lib/api/types'
import { formatTime } from '@/lib/format'

import { periodRange, shipmentsHref, type DashboardPeriod } from './links'
import { StatCard } from './StatCard'

const t = es.dashboard.shipments

/**
 * Bloque «Albaranes» del panel (spec 6C §5.1). `now` es el momento en que se pidió el panel: los enlaces usan el mismo
 * día y la misma semana que contó la API.
 */
export function ShipmentsBlock({
  data,
  pharmacyId,
  now,
}: {
  data: DashboardShipments
  pharmacyId: number | null
  now: Date
}) {
  const [period, setPeriod] = useState<DashboardPeriod>('today')
  const counts = period === 'today' ? data.today : data.week
  const range = periodRange(period, now)

  return (
    <Stack spacing={2} component="section" aria-labelledby="dashboard-shipments">
      <Typography variant="h2" id="dashboard-shipments">
        {t.title}
      </Typography>
      <Box display="grid" gap={2} gridTemplateColumns={{ xs: '1fr', md: 'minmax(200px, 1fr) 3fr' }}>
        <StatCard
          highlight
          label={t.inTransitNow}
          value={data.in_transit_now}
          href={shipmentsHref({ pharmacyId, status: 'in_transit' })}
        />
        <Stack spacing={1}>
          <ToggleButtonGroup
            exclusive
            size="small"
            value={period}
            aria-label={t.period}
            onChange={(_, value: DashboardPeriod | null) => {
              // Pulsar el botón ya elegido devuelve `null`: se queda como estaba.
              if (value) setPeriod(value)
            }}
          >
            <ToggleButton value="today">{t.today}</ToggleButton>
            <ToggleButton value="week">{t.week}</ToggleButton>
          </ToggleButtonGroup>
          <Box display="grid" gap={1} gridTemplateColumns="repeat(auto-fill, minmax(130px, 1fr))">
            {SHIPMENT_STATUSES.map(status => (
              <StatCard
                key={status}
                label={statusLabel(status)}
                value={counts[status]}
                href={shipmentsHref({ pharmacyId, status, range })}
              />
            ))}
          </Box>
        </Stack>
      </Box>
      <Card>
        <CardContent>
          <Typography variant="h3" gutterBottom>
            {t.todayList}
          </Typography>
          {data.upcoming.length === 0 ? (
            <Typography color="text.secondary">{t.emptyToday}</Typography>
          ) : (
            <List dense aria-label={t.todayList}>
              {data.upcoming.map(shipment => (
                <ListItem
                  key={shipment.id}
                  divider
                  secondaryAction={
                    <StatusChip label={statusLabel(shipment.status)} color={STATUS_COLORS[shipment.status]} />
                  }
                >
                  <ListItemText
                    primary={
                      <MuiLink component={Link} href={`/albaranes/${shipment.id}`}>
                        {shipment.code}
                      </MuiLink>
                    }
                    secondary={`${formatTime(shipment.scheduled_at)} · ${shipment.center?.name ?? t.noCenter} · ${
                      shipment.driver?.name ?? t.noDriver
                    }`}
                  />
                </ListItem>
              ))}
            </List>
          )}
          <Button
            component={Link}
            href={shipmentsHref({ pharmacyId, range: periodRange('today', now) })}
            sx={{ mt: 1 }}
          >
            {t.seeAll}
          </Button>
        </CardContent>
      </Card>
    </Stack>
  )
}
