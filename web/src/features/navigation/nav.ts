import AdminPanelSettingsOutlined from '@mui/icons-material/AdminPanelSettingsOutlined'
import BugReportOutlined from '@mui/icons-material/BugReportOutlined'
import CreditCardOutlined from '@mui/icons-material/CreditCardOutlined'
import HistoryOutlined from '@mui/icons-material/HistoryOutlined'
import HomeOutlined from '@mui/icons-material/HomeOutlined'
import HomeWorkOutlined from '@mui/icons-material/HomeWorkOutlined'
import LocalPharmacyOutlined from '@mui/icons-material/LocalPharmacyOutlined'
import MarkEmailUnreadOutlined from '@mui/icons-material/MarkEmailUnreadOutlined'
import PeopleOutlined from '@mui/icons-material/PeopleOutlined'
import ReceiptLongOutlined from '@mui/icons-material/ReceiptLongOutlined'
import ReportProblemOutlined from '@mui/icons-material/ReportProblemOutlined'
import StorefrontOutlined from '@mui/icons-material/StorefrontOutlined'
import type { SvgIconComponent } from '@mui/icons-material'

import { es } from '@/i18n/es'
import { hasAny } from '@/lib/auth/permissions'

export type NavItem = {
  label: string
  href: string
  icon: SvgIconComponent
  permission?: string | readonly string[]
}

export const tenantNav: NavItem[] = [
  { label: es.nav.home, href: '/', icon: HomeOutlined },
  { label: es.nav.pharmacies, href: '/farmacias', icon: LocalPharmacyOutlined, permission: 'pharmacies.view' },
  { label: es.nav.centers, href: '/centros', icon: HomeWorkOutlined, permission: 'centers.view' },
  { label: es.nav.shipments, href: '/albaranes', icon: ReceiptLongOutlined, permission: 'shipments.view' },
  { label: es.nav.incidents, href: '/incidencias', icon: ReportProblemOutlined, permission: 'incidents.view' },
  { label: es.nav.users, href: '/usuarios', icon: PeopleOutlined, permission: 'users.view' },
  { label: es.nav.roles, href: '/roles', icon: AdminPanelSettingsOutlined, permission: 'roles.manage' },
  { label: es.nav.audit, href: '/auditoria', icon: HistoryOutlined, permission: 'audit.view' },

  { label: es.nav.subscription, href: '/suscripcion', icon: CreditCardOutlined, permission: 'billing.manage' },
]

export const platformNav: NavItem[] = [
  { label: es.nav.tenants, href: '/platform/tenants', icon: StorefrontOutlined },
  { label: es.nav.demoRequests, href: '/platform/demo-requests', icon: MarkEmailUnreadOutlined },
  { label: es.nav.errors, href: '/platform/errores', icon: BugReportOutlined },
]

export function filterNav(items: readonly NavItem[], permissions: readonly string[]): NavItem[] {
  return items.filter(item => hasAny(permissions, item.permission))
}

export function isActive(pathname: string, href: string): boolean {
  if (href === '/') return pathname === '/'

  return pathname === href || pathname.startsWith(`${href}/`)
}
