'use client'

import MenuOutlined from '@mui/icons-material/MenuOutlined'
import { AppBar, Box, Drawer, IconButton, Toolbar, Typography, useMediaQuery, useTheme } from '@mui/material'
import { useSession } from 'next-auth/react'
import { useState, type ReactNode } from 'react'

import { filterNav, platformNav, tenantNav } from '@/features/navigation/nav'
import { es } from '@/i18n/es'

import { NavList } from './NavList'
import { UserMenu } from './UserMenu'

const DRAWER_WIDTH = 248

export function AppShell({ variant, children }: { variant: 'tenant' | 'platform'; children: ReactNode }) {
  const theme = useTheme()
  const isDesktop = useMediaQuery(theme.breakpoints.up('md'))
  const [mobileOpen, setMobileOpen] = useState(false)
  const { data } = useSession()

  const items = variant === 'platform' ? platformNav : filterNav(tenantNav, data?.account.permissions ?? [])
  const title = variant === 'platform' ? es.app.platformName : (data?.account.tenant?.name ?? es.app.name)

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
        sx={{ borderBottom: 1, borderColor: 'divider', ml: { md: `${DRAWER_WIDTH}px` }, width: { md: `calc(100% - ${DRAWER_WIDTH}px)` } }}
      >
        <Toolbar>
          {!isDesktop && (
            <IconButton edge="start" onClick={() => setMobileOpen(true)} sx={{ mr: 1 }} aria-label="menu">
              <MenuOutlined />
            </IconButton>
          )}
          <Typography variant="h3" sx={{ flexGrow: 1 }} noWrap>
            {title}
          </Typography>
          <UserMenu />
        </Toolbar>
      </AppBar>
      <Drawer
        variant={isDesktop ? 'permanent' : 'temporary'}
        open={isDesktop || mobileOpen}
        onClose={() => setMobileOpen(false)}
        sx={{ width: DRAWER_WIDTH, flexShrink: 0, '& .MuiDrawer-paper': { width: DRAWER_WIDTH, boxSizing: 'border-box' } }}
      >
        {drawer}
      </Drawer>
      <Box component="main" sx={{ flexGrow: 1, p: { xs: 2, md: 3 }, mt: 8, minWidth: 0 }}>
        {children}
      </Box>
    </Box>
  )
}
