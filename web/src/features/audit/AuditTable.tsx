'use client'

import { Stack, TextField, Typography } from '@mui/material'
import { useState } from 'react'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { useServerList } from '@/components/data/useServerList'
import { es } from '@/i18n/es'

import { EMPTY_AUDIT_FILTERS, useAuditActors, useAuditLogs, type AuditFilters } from './api'
import { auditColumns } from './columns'
import { actorOptions, SUBJECT_TYPE_OPTIONS } from './labels'

const t = es.audit

/** Página `/auditoria` (spec 6C §5.2): solo lectura, de la más reciente a la más antigua. */
export function AuditTable() {
  const list = useServerList<AuditFilters>({ filters: EMPTY_AUDIT_FILTERS })
  const query = useAuditLogs(list.params)
  const actors = useAuditActors()
  const [expanded, setExpanded] = useState<ReadonlySet<number>>(() => new Set())

  const toggle = (id: number) =>
    setExpanded(current => {
      const next = new Set(current)

      if (next.has(id)) next.delete(id)
      else next.add(id)

      return next
    })

  const setFrom = (value: string) => {
    list.setFilter('from', value)
    // Un rango al revés no devolvería nada: se suelta el otro extremo.
    if (value && list.filters.to && list.filters.to < value) list.setFilter('to', '')
  }

  const setTo = (value: string) => {
    list.setFilter('to', value)
    if (value && list.filters.from && list.filters.from > value) list.setFilter('from', '')
  }

  return (
    <Stack spacing={2}>
      <Typography variant="h1">{t.title}</Typography>
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={auditColumns({ expanded, onToggle: toggle })}
        autoRowHeight
        toolbar={
          <>
            <FilterSelect
              label={t.filters.actor}
              value={list.filters.actor_id}
              options={actorOptions(actors.data ?? [])}
              onChange={value => list.setFilter('actor_id', value)}
            />
            <FilterSelect
              label={t.filters.subjectType}
              value={list.filters.subject_type}
              options={SUBJECT_TYPE_OPTIONS}
              onChange={value => list.setFilter('subject_type', value)}
            />
            <TextField
              type="date"
              label={t.filters.dateFrom}
              value={list.filters.from}
              onChange={event => setFrom(event.target.value)}
              slotProps={{ inputLabel: { shrink: true }, htmlInput: { max: list.filters.to || undefined } }}
              sx={{ maxWidth: 180 }}
            />
            <TextField
              type="date"
              label={t.filters.dateTo}
              value={list.filters.to}
              onChange={event => setTo(event.target.value)}
              slotProps={{ inputLabel: { shrink: true }, htmlInput: { min: list.filters.from || undefined } }}
              sx={{ maxWidth: 180 }}
            />
          </>
        }
      />
    </Stack>
  )
}
