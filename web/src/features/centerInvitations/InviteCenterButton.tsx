'use client'

import ForwardToInboxOutlined from '@mui/icons-material/ForwardToInboxOutlined'
import { Button } from '@mui/material'
import { useState } from 'react'

import { es } from '@/i18n/es'
import { usePermissions } from '@/lib/auth/usePermissions'

import { InviteCenterDialog } from './InviteCenterDialog'

/** «Invitar centro» (`centers.create`). El diálogo solo existe mientras está abierto. */
export function InviteCenterButton() {
  const { can } = usePermissions()
  const [open, setOpen] = useState(false)

  if (!can('centers.create')) return null

  return (
    <>
      <Button variant="outlined" startIcon={<ForwardToInboxOutlined />} onClick={() => setOpen(true)}>
        {es.centerInvitations.invite}
      </Button>
      {open && <InviteCenterDialog onClose={() => setOpen(false)} />}
    </>
  )
}
