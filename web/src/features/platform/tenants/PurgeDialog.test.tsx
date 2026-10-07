import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { PurgeDialog } from './PurgeDialog'

it('solo permite borrar escribiendo el nombre exacto', async () => {
  const onConfirm = vi.fn()
  render(<PurgeDialog open tenantName="Farmacia Sol" loading={false} onClose={vi.fn()} onConfirm={onConfirm} />)
  const confirm = screen.getByRole('button', { name: es.platform.billing.purgeConfirm })

  await userEvent.type(screen.getByLabelText(es.platform.billing.purgeTypeName), 'farmacia sol')
  expect(confirm).toBeDisabled()

  await userEvent.clear(screen.getByLabelText(es.platform.billing.purgeTypeName))
  await userEvent.type(screen.getByLabelText(es.platform.billing.purgeTypeName), 'Farmacia Sol')
  await userEvent.click(confirm)
  expect(onConfirm).toHaveBeenCalledWith('Farmacia Sol')
})
