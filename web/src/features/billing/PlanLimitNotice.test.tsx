import { render, screen } from '@testing-library/react'

import { es } from '@/i18n/es'
import type { SessionData } from '@/lib/api/types'
import { makeAccount } from '@/test/fixtures'

import { PlanLimitNotice } from './PlanLimitNotice'

let account: SessionData = makeAccount()

vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))

describe('PlanLimitNotice', () => {
  it('quien gestiona la suscripción ve el texto del recurso y el enlace a Mi suscripción', () => {
    account = makeAccount({ permissions: ['billing.manage'] })
    render(<PlanLimitNotice resource="users" />)

    expect(screen.getByRole('alert')).toHaveTextContent(es.plan.usersReached)
    expect(screen.getByRole('alert')).not.toHaveTextContent(es.plan.askOwner)
    expect(screen.getByRole('link', { name: es.plan.goToSubscription })).toHaveAttribute('href', '/suscripcion')
  })

  it('sin billing.manage pide al titular que amplíe el plan y no enlaza a Mi suscripción', () => {
    account = makeAccount({ permissions: ['pharmacies.create'] })
    render(<PlanLimitNotice resource="pharmacies" />)

    expect(screen.getByRole('alert')).toHaveTextContent(`${es.plan.pharmaciesReached} ${es.plan.askOwner}`)
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
  })

  it('tiene texto propio para los centros', () => {
    account = makeAccount({ permissions: ['billing.manage'] })
    render(<PlanLimitNotice resource="centers" />)

    expect(screen.getByRole('alert')).toHaveTextContent(es.plan.centersReached)
  })
})
