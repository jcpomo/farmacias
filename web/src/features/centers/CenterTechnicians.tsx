'use client'

import PersonAddOutlined from '@mui/icons-material/PersonAddOutlined'
import {
  Box,
  Button,
  Card,
  CardContent,
  List,
  ListItem,
  ListItemText,
  Link as MuiLink,
  Stack,
  Typography,
} from '@mui/material'
import NextLink from 'next/link'
import { useState } from 'react'

import { es } from '@/i18n/es'
import type { Center } from '@/lib/api/types'

import { TechniciansDialog } from './TechniciansDialog'

const t = es.centers.technicians

/**
 * Pestaña «Técnicos». `CenterDetail` solo la monta con `users.view`: sin él la API envía `technicians: []`, y los
 * candidatos del diálogo salen de `GET /users`, que también lo exige.
 */
export function CenterTechnicians({ center }: { center: Center }) {
  const [assigning, setAssigning] = useState(false)
  const canAssign = center.can.update

  return (
    <Card>
      <CardContent>
        <Stack spacing={2}>
          {center.technicians.length === 0 ? (
            <Typography color="text.secondary">{t.empty}</Typography>
          ) : (
            <List dense disablePadding>
              {center.technicians.map(technician => (
                <ListItem key={technician.id} divider>
                  <ListItemText
                    primary={
                      <MuiLink component={NextLink} href={`/usuarios/${technician.id}`}>
                        {technician.name}
                      </MuiLink>
                    }
                    secondary={technician.email}
                  />
                </ListItem>
              ))}
            </List>
          )}
          {canAssign && (
            <Box>
              <Button variant="outlined" startIcon={<PersonAddOutlined />} onClick={() => setAssigning(true)}>
                {t.assign}
              </Button>
            </Box>
          )}
        </Stack>
      </CardContent>
      {assigning && <TechniciansDialog center={center} onClose={() => setAssigning(false)} />}
    </Card>
  )
}
