'use client'

import { List, ListItemButton, ListItemIcon, ListItemText } from '@mui/material'
import Link from 'next/link'
import { usePathname } from 'next/navigation'

import { isActive, type NavItem } from '@/features/navigation/nav'

export function NavList({ items, onNavigate }: { items: readonly NavItem[]; onNavigate?: () => void }) {
  const pathname = usePathname()

  return (
    <List component="nav" sx={{ px: 1 }}>
      {items.map(({ href, label, icon: Icon }) => (
        <ListItemButton
          key={href}
          component={Link}
          href={href}
          selected={isActive(pathname, href)}
          onClick={onNavigate}
          sx={{ borderRadius: 2, mb: 0.5 }}
        >
          <ListItemIcon sx={{ minWidth: 36 }}>
            <Icon fontSize="small" />
          </ListItemIcon>
          <ListItemText primary={label} />
        </ListItemButton>
      ))}
    </List>
  )
}
