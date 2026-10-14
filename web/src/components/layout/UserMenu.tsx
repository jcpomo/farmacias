'use client'

import LogoutOutlined from '@mui/icons-material/LogoutOutlined'
import PersonOutlined from '@mui/icons-material/PersonOutlined'
import SecurityOutlined from '@mui/icons-material/SecurityOutlined'
import { Avatar, Divider, IconButton, ListItemIcon, Menu, MenuItem, Typography } from '@mui/material'
import Link from 'next/link'
import { signOut, useSession } from 'next-auth/react'
import { useState } from 'react'

import { es } from '@/i18n/es'
import { fullName } from '@/lib/format'

export function UserMenu() {
  const { data } = useSession()
  const [anchor, setAnchor] = useState<HTMLElement | null>(null)
  const user = data?.account?.user

  if (!user) return null

  return (
    <>
      <IconButton onClick={event => setAnchor(event.currentTarget)} aria-label={es.account.menuAria(user.name)}>
        <Avatar sx={{ width: 34, height: 34, bgcolor: 'primary.main' }}>{user.name.charAt(0).toUpperCase()}</Avatar>
      </IconButton>
      <Menu anchorEl={anchor} open={!!anchor} onClose={() => setAnchor(null)}>
        <MenuItem disabled sx={{ opacity: '1 !important', flexDirection: 'column', alignItems: 'flex-start' }}>
          <Typography fontWeight={600}>{fullName(user)}</Typography>
          <Typography variant="body2" color="text.secondary">
            {user.email}
          </Typography>
        </MenuItem>
        <Divider />
        {user.is_superadmin ? (
          <MenuItem component={Link} href="/platform/seguridad" onClick={() => setAnchor(null)}>
            <ListItemIcon>
              <SecurityOutlined fontSize="small" />
            </ListItemIcon>
            {es.account.security}
          </MenuItem>
        ) : (
          <MenuItem component={Link} href="/perfil" onClick={() => setAnchor(null)}>
            <ListItemIcon>
              <PersonOutlined fontSize="small" />
            </ListItemIcon>
            {es.account.profile}
          </MenuItem>
        )}
        <MenuItem onClick={() => void signOut({ callbackUrl: '/login' })}>
          <ListItemIcon>
            <LogoutOutlined fontSize="small" />
          </ListItemIcon>
          {es.common.logout}
        </MenuItem>
      </Menu>
    </>
  )
}
