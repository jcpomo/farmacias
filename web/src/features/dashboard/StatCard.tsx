'use client'

import { Card, CardActionArea, Typography } from '@mui/material'
import Link from 'next/link'

import { es } from '@/i18n/es'

/** Recuento del panel que enlaza al listado filtrado. `highlight`: tarjeta destacada («En ruta ahora»). */
export function StatCard({
  label,
  value,
  href,
  highlight = false,
}: {
  label: string
  value: number
  href: string
  highlight?: boolean
}) {
  return (
    <Card
      variant="outlined"
      sx={
        highlight ? { bgcolor: 'primary.main', color: 'primary.contrastText', borderColor: 'primary.main' } : undefined
      }
    >
      <CardActionArea
        component={Link}
        href={href}
        aria-label={es.dashboard.statAria(label, value)}
        sx={{ p: 2, height: '100%' }}
      >
        <Typography variant={highlight ? 'h1' : 'h2'} component="p">
          {value}
        </Typography>
        <Typography color={highlight ? 'inherit' : 'text.secondary'}>{label}</Typography>
      </CardActionArea>
    </Card>
  )
}
