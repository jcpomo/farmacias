'use client'

import { Link as MuiLink, type LinkProps } from '@mui/material'
import NextLink from 'next/link'

/**
 * Link de MUI con navegación de Next. Las páginas de servidor no pueden pasar `component={Link}`
 * (una función) a un componente cliente de MUI: usan este envoltorio.
 */
export function RouterLink(props: Omit<LinkProps, 'component'> & { href: string }) {
  return <MuiLink component={NextLink} {...props} />
}
