'use client'

import LogoutOutlined from '@mui/icons-material/LogoutOutlined'
import { Avatar, Divider, IconButton, ListItemIcon, Menu, MenuItem, Typography } from '@mui/material'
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
      <IconButton onClick={event => setAnchor(event.currentTarget)} aria-label={user.name}>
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
