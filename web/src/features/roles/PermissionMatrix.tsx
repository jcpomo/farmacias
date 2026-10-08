'use client'

import { Card, CardContent, Checkbox, FormControlLabel, FormGroup, Grid, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { PermissionModule } from '@/lib/api/types'

import { isRestriction, moduleState, toggleModule, togglePermission } from './matrix'

const t = es.roles

type Props = {
  catalog: PermissionModule[]
  value: readonly string[]
  onChange: (value: string[]) => void
  disabled?: boolean
}

export function PermissionMatrix({ catalog, value, onChange, disabled }: Props) {
  const checkbox = (name: string, label: string) => (
    <FormControlLabel
      key={name}
      label={label}
      control={
        <Checkbox
          checked={value.includes(name)}
          disabled={disabled}
          onChange={(_, checked) => onChange(togglePermission(value, name, checked))}
        />
      }
    />
  )

  return (
    <Grid container spacing={2}>
      {catalog.map(module => {
        const state = moduleState(module, value)
        const regular = module.permissions.filter(permission => !isRestriction(permission.name))
        const restrictions = module.permissions.filter(permission => isRestriction(permission.name))

        return (
          <Grid key={module.module} size={{ xs: 12, md: 6, lg: 4 }}>
            <Card sx={{ height: '100%' }}>
              <CardContent>
                <FormControlLabel
                  label={<Typography fontWeight={600}>{module.label}</Typography>}
                  control={
                    <Checkbox
                      checked={state === 'all'}
                      indeterminate={state === 'some'}
                      disabled={disabled}
                      onChange={(_, checked) => onChange(toggleModule(module, value, checked))}
                      slotProps={{ input: { 'aria-label': t.selectAll(module.label) } }}
                    />
                  }
                />
                <FormGroup sx={{ pl: 3 }}>
                  {regular.map(permission => checkbox(permission.name, permission.label))}
                </FormGroup>
                {restrictions.length > 0 && (
                  <>
                    <Typography variant="overline" color="text.secondary" component="p" sx={{ pl: 3, mt: 1 }}>
                      {t.restrictions}
                    </Typography>
                    <FormGroup sx={{ pl: 3 }}>
                      {restrictions.map(permission => checkbox(permission.name, permission.label))}
                    </FormGroup>
                  </>
                )}
              </CardContent>
            </Card>
          </Grid>
        )
      })}
    </Grid>
  )
}
