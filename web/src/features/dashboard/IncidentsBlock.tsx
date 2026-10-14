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
  Typography,
} from '@mui/material'
import Link from 'next/link'

import { StatusChip } from '@/components/data/StatusChip'
import { STATUS_COLORS, statusLabel } from '@/features/incidents/labels'
import { es } from '@/i18n/es'
import type { DashboardIncidents } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import { incidentsHref } from './links'
import { StatCard } from './StatCard'

const t = es.dashboard.incidents

/** Bloque «Incidencias» del panel (spec 6C §5.1): abiertas, en curso y las 5 pendientes más antiguas. */
export function IncidentsBlock({ data, pharmacyId }: { data: DashboardIncidents; pharmacyId: number | null }) {
  return (
    <Stack spacing={2} component="section" aria-labelledby="dashboard-incidents">
      <Typography variant="h2" id="dashboard-incidents">
        {t.title}
      </Typography>
      <Box display="grid" gap={2} gridTemplateColumns="repeat(auto-fill, minmax(160px, 1fr))">
        <StatCard label={t.open} value={data.open} href={incidentsHref({ pharmacyId, status: 'open' })} />
        <StatCard
          label={t.inProgress}
          value={data.in_progress}
          href={incidentsHref({ pharmacyId, status: 'in_progress' })}
        />
      </Box>
      <Card>
        <CardContent>
          <Typography variant="h3" gutterBottom>
            {t.pending}
          </Typography>
          {data.pending.length === 0 ? (
            <Typography color="text.secondary">{t.emptyPending}</Typography>
          ) : (
            <List dense aria-label={t.pending}>
              {data.pending.map(incident => (
                <ListItem
                  key={incident.id}
                  divider
                  secondaryAction={
                    <StatusChip label={statusLabel(incident.status)} color={STATUS_COLORS[incident.status]} />
                  }
                >
                  <ListItemText
                    primary={
                      <>
                        <MuiLink component={Link} href={`/incidencias/${incident.id}`}>
                          {incident.code}
                        </MuiLink>{' '}
                        {incident.title}
                      </>
                    }
                    secondary={`${incident.center.name} · ${formatDate(incident.created_at)}`}
                  />
                </ListItem>
              ))}
            </List>
          )}
          <Button component={Link} href={incidentsHref({ pharmacyId })} sx={{ mt: 1 }}>
            {t.seeAll}
          </Button>
        </CardContent>
      </Card>
    </Stack>
  )
}
