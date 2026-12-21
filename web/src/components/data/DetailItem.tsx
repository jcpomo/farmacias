import { Grid, Typography } from '@mui/material'
import type { ReactNode } from 'react'

/** Par etiqueta/valor de una ficha. Va dentro de un `Grid container component="dl"`. */
export function DetailItem({ label, value }: { label: string; value: ReactNode }) {
  return (
    <Grid size={{ xs: 12, sm: 6, md: 4 }}>
      <Typography component="dt" variant="body2" color="text.secondary">
        {label}
      </Typography>
      <Typography component="dd" sx={{ m: 0, overflowWrap: 'anywhere' }}>
        {value}
      </Typography>
    </Grid>
  )
}
