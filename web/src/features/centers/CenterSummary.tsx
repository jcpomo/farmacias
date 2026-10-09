'use client'

import EditOutlined from '@mui/icons-material/EditOutlined'
import { Button, Card, CardContent, Grid, Stack, Typography } from '@mui/material'
import Link from 'next/link'

import { DetailItem } from '@/components/data/DetailItem'
import { es } from '@/i18n/es'
import type { Center, CenterOptions } from '@/lib/api/types'

import { centerSummary } from './summary'

export function CenterSummary({ center, options }: { center: Center; options: CenterOptions | undefined }) {
  return (
    <Stack spacing={2}>
      {centerSummary(center, options).map(section => (
        <Card key={section.step}>
          <CardContent>
            <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={2} mb={2}>
              <Typography variant="h3">{section.title}</Typography>
              {center.can.update && (
                <Button
                  component={Link}
                  href={`/centros/${center.id}/editar?paso=${section.step}`}
                  size="small"
                  startIcon={<EditOutlined />}
                  aria-label={es.centers.editStepAria(section.title)}
                >
                  {es.common.edit}
                </Button>
              )}
            </Stack>
            <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
              {section.items.map((entry, index) => (
                <DetailItem key={`${entry.label}-${index}`} label={entry.label} value={entry.value} />
              ))}
            </Grid>
          </CardContent>
        </Card>
      ))}
    </Stack>
  )
}
