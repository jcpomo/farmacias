import HomeOutlined from '@mui/icons-material/HomeOutlined'

import { filterNav, isActive, platformNav, tenantNav, type NavItem } from './nav'

const items: NavItem[] = [
  { label: 'Inicio', href: '/', icon: HomeOutlined },
  { label: 'Usuarios', href: '/users', icon: HomeOutlined, permission: 'users.view' },
  {
    label: 'Centros',
    href: '/centers',
    icon: HomeOutlined,
    permission: ['centers.view', 'centers.view_assigned_only'],
  },
]

describe('navegación', () => {
  it('el menú de cliente enseña cada módulo solo con su permiso', () => {
    expect(filterNav(tenantNav, []).map(i => i.href)).toEqual(['/'])
    expect(
      filterNav(tenantNav, [
        'pharmacies.view',
        'centers.view',
        'shipments.view',
        'incidents.view',
        'users.view',
        'roles.manage',
        'audit.view',
        'billing.manage',
      ]).map(i => i.href)
    ).toEqual([
      '/',
      '/farmacias',
      '/centros',
      '/albaranes',
      '/incidencias',
      '/usuarios',
      '/roles',
      '/auditoria',
      '/suscripcion',
    ])
    expect(filterNav(tenantNav, ['audit.view']).map(i => i.href)).toEqual(['/', '/auditoria'])
  })

  it('filtra por permisos', () => {
    expect(filterNav(items, ['centers.view']).map(i => i.href)).toEqual(['/', '/centers'])
    expect(filterNav(items, []).map(i => i.href)).toEqual(['/'])
  })

  it('marca activa la ruta exacta y sus hijas, pero / solo en exacto', () => {
    expect(isActive('/', '/')).toBe(true)
    expect(isActive('/users', '/')).toBe(false)
    expect(isActive('/users/5', '/users')).toBe(true)
    expect(isActive('/users-invitations', '/users')).toBe(false)
  })

  it('la plataforma tiene clientes, solicitudes de demo y errores', () => {
    expect(platformNav.map(i => i.href)).toEqual(['/platform/tenants', '/platform/demo-requests', '/platform/errores'])
  })
})
