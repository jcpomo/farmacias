import StorefrontOutlined from '@mui/icons-material/StorefrontOutlined'
import { Card, CardContent, List, ListItem, ListItemIcon, ListItemText, Stack, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import { requireTenantSession } from '@/lib/auth/session'

export default async function HomePage() {
  const { account } = await requireTenantSession()

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.home.greeting(account.user.name)}</Typography>
      <Card>
        <CardContent>
          <Typography variant="h3" gutterBottom>
            {es.home.pharmacies}
          </Typography>
          {account.pharmacies.length === 0 ? (
            <Typography color="text.secondary">{es.home.noPharmacies}</Typography>
          ) : (
            <List dense>
              {account.pharmacies.map(pharmacy => (
                <ListItem key={pharmacy.id}>
                  <ListItemIcon>
                    <StorefrontOutlined fontSize="small" />
                  </ListItemIcon>
                  <ListItemText primary={pharmacy.name} />
                </ListItem>
              ))}
            </List>
          )}
        </CardContent>
      </Card>
    </Stack>
  )
}
