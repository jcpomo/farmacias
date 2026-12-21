'use client'

import ArrowBackOutlined from '@mui/icons-material/ArrowBackOutlined'
import {
  Box,
  Button,
  Card,
  CardContent,
  CircularProgress,
  Grid,
  Link as MuiLink,
  Stack,
  Typography,
} from '@mui/material'
import Link from 'next/link'
import { useSnackbar } from 'notistack'
import type { ReactNode } from 'react'

import { DetailItem } from '@/components/data/DetailItem'
import { StatusChip } from '@/components/data/StatusChip'
import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { ErrorReport, ErrorReportContext } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { useErrorReport, useSetErrorReportResolved } from './api'
import { ERROR_REPORT_STATUS_COLOR } from './status'

const t = es.platform.errorReports

/** Claves conocidas del contexto, en este orden; el resto se muestran después con su nombre tal cual. */
const KNOWN_CONTEXT: { key: keyof ErrorReportContext & string; label: string }[] = [
  { key: 'method', label: t.method },
  { key: 'path', label: t.path },
  { key: 'route', label: t.route },
  { key: 'tenant_id', label: t.tenant },
  { key: 'user_id', label: t.user },
  { key: 'release', label: t.release },
  { key: 'user_agent', label: t.userAgent },
]

function show(value: unknown): string {
  return value === null || value === undefined || value === '' ? es.common.empty : String(value)
}

function contextValue(key: string, value: unknown): ReactNode {
  if (key === 'tenant_id' && typeof value === 'number') {
    return (
      <MuiLink component={Link} href={`/platform/tenants/${value}`}>
        {value}
      </MuiLink>
    )
  }

  return show(value)
}

function ContextCard({ context }: { context: ErrorReportContext | null }) {
  const known = new Set<string>(KNOWN_CONTEXT.map(item => item.key))
  const extra = context ? Object.keys(context).filter(key => !known.has(key)) : []

  return (
    <Card>
      <CardContent>
        <Typography variant="h2" gutterBottom>
          {t.context}
        </Typography>
        {context ? (
          <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
            {KNOWN_CONTEXT.map(({ key, label }) => (
              <DetailItem key={key} label={label} value={contextValue(key, context[key])} />
            ))}
            {extra.map(key => (
              <DetailItem key={key} label={key} value={show(context[key])} />
            ))}
          </Grid>
        ) : (
          <Typography color="text.secondary">{t.noContext}</Typography>
        )}
      </CardContent>
    </Card>
  )
}

function location(report: ErrorReport): string {
  if (!report.file) return es.common.empty

  return report.line === null ? report.file : `${report.file}:${report.line}`
}

/** Ficha de un error de plataforma (spec §3.4): resumen, contexto de la última vez, pila y resolver/reabrir. */
export function ErrorReportDetail({ id }: { id: number }) {
  const { enqueueSnackbar } = useSnackbar()
  const { data: report, error, refetch } = useErrorReport(id)
  const setResolved = useSetErrorReportResolved(id)

  if (error && !report) return <LoadError error={error} onRetry={refetch} />
  if (!report) return <CircularProgress />

  const resolved = report.status === 'resolved'

  const toggle = async () => {
    try {
      await setResolved.mutateAsync(!resolved)
      enqueueSnackbar(resolved ? t.reopened : t.resolved, { variant: 'success' })
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    }
  }

  return (
    <Stack spacing={3}>
      <Box>
        <Button component={Link} href="/platform/errores" startIcon={<ArrowBackOutlined />}>
          {t.backToList}
        </Button>
      </Box>
      <Stack
        direction={{ xs: 'column', sm: 'row' }}
        justifyContent="space-between"
        alignItems={{ sm: 'flex-start' }}
        spacing={2}
      >
        <Stack spacing={1} sx={{ minWidth: 0 }}>
          <Typography variant="h1" sx={{ overflowWrap: 'anywhere' }}>
            {report.message}
          </Typography>
          <Box>
            <StatusChip label={t.status[report.status]} color={ERROR_REPORT_STATUS_COLOR[report.status]} />
          </Box>
        </Stack>
        <Button
          variant={resolved ? 'outlined' : 'contained'}
          onClick={() => void toggle()}
          disabled={setResolved.isPending}
          sx={{ flexShrink: 0 }}
        >
          {resolved ? t.reopen : t.resolve}
        </Button>
      </Stack>
      <Card>
        <CardContent>
          <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
            <DetailItem label={t.source} value={t.sources[report.source]} />
            <DetailItem label={t.exceptionClass} value={report.exception_class} />
            <DetailItem label={t.file} value={location(report)} />
            <DetailItem label={t.occurrences} value={String(report.occurrences)} />
            <DetailItem label={t.firstSeen} value={formatDateTime(report.first_seen_at)} />
            <DetailItem label={t.lastSeen} value={formatDateTime(report.last_seen_at)} />
            {report.resolved_at ? <DetailItem label={t.resolvedAt} value={formatDateTime(report.resolved_at)} /> : null}
            <DetailItem
              label={t.lastAlerted}
              value={report.last_alerted_at ? formatDateTime(report.last_alerted_at) : es.common.empty}
            />
            <DetailItem label={t.sinceAlert} value={String(report.occurrences_since_alert)} />
          </Grid>
        </CardContent>
      </Card>
      <ContextCard context={report.context} />
      <Card>
        <CardContent>
          <Typography variant="h2" gutterBottom>
            {t.trace}
          </Typography>
          {report.trace ? (
            <Box
              component="pre"
              sx={{
                m: 0,
                p: 2,
                bgcolor: 'action.hover',
                borderRadius: 1,
                overflowX: 'auto',
                fontSize: '0.8125rem',
                lineHeight: 1.5,
              }}
            >
              {report.trace}
            </Box>
          ) : (
            <Typography color="text.secondary">{t.noTrace}</Typography>
          )}
        </CardContent>
      </Card>
    </Stack>
  )
}
