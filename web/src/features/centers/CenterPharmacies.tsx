'use client'

import EditOutlined from '@mui/icons-material/EditOutlined'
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

import { es } from '@/i18n/es'
import type { Center } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'

const t = es.centers

/** Farmacias que atienden el centro (solo las que ve quien consulta). Se cambian en el paso 6. */
export function CenterPharmacies({ center }: { center: Center }) {
  const { can } = usePermissions()

  return (
    <Card>
      <CardContent>
        <Stack spacing={2}>
          {center.pharmacies.length === 0 ? (
            <Typography color="text.secondary">{t.noPharmacies}</Typography>
          ) : (
            <List dense disablePadding>
              {center.pharmacies.map(pharmacy => (
                <ListItem key={pharmacy.id} divider>
                  <ListItemText
                    primary={
                      can('pharmacies.view') ? (
                        <MuiLink component={NextLink} href={`/farmacias/${pharmacy.id}`}>
                          {pharmacy.name}
                        </MuiLink>
                      ) : (
                        pharmacy.name
                      )
                    }
                  />
                </ListItem>
              ))}
            </List>
          )}
          {center.can.update && (
            <Box>
              <Button
                component={NextLink}
                href={`/centros/${center.id}/editar?paso=6`}
                variant="outlined"
                startIcon={<EditOutlined />}
              >
                {t.editPharmacies}
              </Button>
            </Box>
          )}
        </Stack>
      </CardContent>
    </Card>
  )
}
