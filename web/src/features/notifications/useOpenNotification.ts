'use client'

import { useRouter } from 'next/navigation'

import type { AppNotification } from '@/lib/api/types'

import { useMarkNotificationRead } from './api'
import { internalPath } from './url'

/**
 * Abre un aviso (panel y fila de `/notificaciones`): lo marca como leído si no lo estaba, sin esperar ni avisar si
 * falla (seguirá sin leer), y navega con el router de Next solo si su `url` es una ruta interna. Devuelve si ha
 * navegado: quien lo llama decide si cierra el panel.
 */
export function useOpenNotification(): (notification: AppNotification) => boolean {
  const router = useRouter()
  const markRead = useMarkNotificationRead()

  return notification => {
    if (notification.read_at === null) markRead.mutate(notification.id)

    const path = internalPath(notification.url)

    if (path === null) return false

    router.push(path)

    return true
  }
}
