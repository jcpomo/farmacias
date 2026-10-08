'use client'

import { Card, CardContent, Grid, Stack, Typography } from '@mui/material'

import { DetailItem } from '@/components/data/DetailItem'
import { es } from '@/i18n/es'
import type { Pharmacy } from '@/lib/api/types'

import { PHARMACY_SECTIONS } from './sections'

const t = es.pharmacies

function display(value: unknown): string {
  if (typeof value === 'boolean') return value ? es.common.yes : es.common.no
  if (value === null || value === undefined || value === '') return es.common.empty

  return String(value)
}

export function PharmacySummary({ pharmacy }: { pharmacy: Pharmacy }) {
  return (
    <Stack spacing={2}>
      {PHARMACY_SECTIONS.map(section => (
        <Card key={section.title}>
          <CardContent>
            <Typography variant="h3" mb={2}>
              {section.title}
            </Typography>
            <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
              {section.switches?.map(name => (
                <DetailItem key={name} label={t.fields[name]} value={display(pharmacy[name])} />
              ))}
              {section.fields.map(field => (
                <DetailItem key={field.name} label={t.fields[field.name]} value={display(pharmacy[field.name])} />
              ))}
              {section.systems && (
                <DetailItem label={t.fields.pharmacy_systems} value={display(pharmacy.pharmacy_systems.join(', '))} />
              )}
            </Grid>
          </CardContent>
        </Card>
      ))}
    </Stack>
  )
}
