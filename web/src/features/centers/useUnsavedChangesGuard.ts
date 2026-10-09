'use client'

import { useEffect } from 'react'

/**
 * Con cambios sin guardar (`active`): el navegador avisa al cerrar o recargar, y seguir un enlace interno pide
 * confirmación. El App Router no tiene eventos de navegación, así que se interceptan los clics en enlaces en fase de
 * captura, antes de que `next/link` navegue. Las navegaciones por código (`router.push` tras guardar) no preguntan.
 */
export function useUnsavedChangesGuard(active: boolean, message: string): void {
  useEffect(() => {
    if (!active) return

    const onBeforeUnload = (event: BeforeUnloadEvent) => {
      event.preventDefault()
      // Navegadores antiguos solo avisan si se asigna un valor.
      event.returnValue = ''
    }

    const onClick = (event: MouseEvent) => {
      if (event.defaultPrevented || event.button !== 0) return
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return

      const anchor = event.target instanceof Element ? event.target.closest('a[href]') : null

      if (!(anchor instanceof HTMLAnchorElement) || anchor.target === '_blank' || anchor.hasAttribute('download'))
        return

      const url = new URL(anchor.href, window.location.href)
      const here = window.location

      if (url.origin !== here.origin) return
      if (url.pathname === here.pathname && url.search === here.search) return

      if (!window.confirm(message)) {
        event.preventDefault()
        event.stopPropagation()
      }
    }

    window.addEventListener('beforeunload', onBeforeUnload)
    document.addEventListener('click', onClick, true)

    return () => {
      window.removeEventListener('beforeunload', onBeforeUnload)
      document.removeEventListener('click', onClick, true)
    }
  }, [active, message])
}
