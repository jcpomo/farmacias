import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import { OWNER_ROLE } from '@/lib/auth/roles'
import { requiredString } from '@/lib/forms/fields'

export const roleSchema = z.object({
  name: requiredString(100).refine(
    name => name.toLocaleLowerCase('es') !== OWNER_ROLE.toLocaleLowerCase('es'),
    es.roles.reservedName
  ),
  permissions: z.array(z.string()),
})
export type RoleInput = z.infer<typeof roleSchema>

export const ROLE_FIELDS = ['name', 'permissions'] as const satisfies readonly Path<RoleInput>[]
