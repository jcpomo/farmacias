'use client'

import MenuOutlined from '@mui/icons-material/MenuOutlined'
import { AppBar, Box, Drawer, IconButton, Toolbar, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import { useState, type ReactNode } from 'react'

import { BillingBanner } from '@/features/billing/BillingBanner'
import { NotificationBell } from '@/features/notifications/NotificationBell'
import { filterNav, platformNav, tenantNav } from '@/features/navigation/nav'
import { es } from '@/i18n/es'

import { NavList } from './NavList'
import { UserMenu } from './UserMenu'

const DRAWER_WIDTH = 248
const paperSx = { width: DRAWER_WIDTH, boxSizing: 'border-box' } as const

export function AppShell({ variant, children }: { variant: 'tenant' | 'platform'; children: ReactNode }) {
  const [mobileOpen, setMobileOpen] = useState(false)
  const { data } = useSession()

  const items = variant === 'platform' ? platformNav : filterNav(tenantNav, data?.account?.permissions ?? [])
  const title = variant === 'platform' ? es.app.platformName : (data?.account?.tenant?.name ?? es.app.name)

  const drawer = (
    <Box>
      <Toolbar>
        <Typography variant="h3" color="primary">
          {es.app.name}
        </Typography>
      </Toolbar>
      <NavList items={items} onNavigate={() => setMobileOpen(false)} />
    </Box>
  )

  return (
    <Box sx={{ display: 'flex', minHeight: '100vh', bgcolor: 'background.default' }}>
      <AppBar
        position="fixed"
        color="inherit"
        elevation={0}
        sx={{
          borderBottom: 1,
          borderColor: 'divider',
          ml: { md: `${DRAWER_WIDTH}px` },
          width: { md: `calc(100% - ${DRAWER_WIDTH}px)` },
        }}
      >
        <Toolbar>
          <IconButton
            edge="start"
            onClick={() => setMobileOpen(true)}
            sx={{ mr: 1, display: { md: 'none' } }}
            aria-label={es.common.openMenu}
          >
            <MenuOutlined />
          </IconButton>
          <Typography variant="h3" sx={{ flexGrow: 1 }} noWrap>
            {title}
          </Typography>
          {variant === 'tenant' && <NotificationBell />}
          <UserMenu />
        </Toolbar>
      </AppBar>
      <Drawer
        variant="permanent"
        open
        sx={{ display: { xs: 'none', md: 'block' }, width: DRAWER_WIDTH, flexShrink: 0, '& .MuiDrawer-paper': paperSx }}
      >
        {drawer}
      </Drawer>
      <Drawer
        variant="temporary"
        open={mobileOpen}
        onClose={() => setMobileOpen(false)}
        ModalProps={{ keepMounted: true }}
        sx={{ display: { xs: 'block', md: 'none' }, '& .MuiDrawer-paper': paperSx }}
      >
        {drawer}
      </Drawer>
      <Box component="main" sx={{ flexGrow: 1, p: { xs: 2, md: 3 }, minWidth: 0 }}>
        <Toolbar />
        {variant === 'tenant' && <BillingBanner />}
        {children}
      </Box>
    </Box>
  )
}
