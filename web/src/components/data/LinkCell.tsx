'use client'

import { Link as MuiLink } from '@mui/material'
import NextLink from 'next/link'
import type { ReactNode } from 'react'

/** Enlace a la ficha dentro de una celda: se alcanza con el teclado y no dispara además el clic de la fila. */
export function LinkCell({ href, children }: { href: string; children: ReactNode }) {
  return (
    <MuiLink component={NextLink} href={href} onClick={event => event.stopPropagation()}>
      {children}
    </MuiLink>
  )
}
