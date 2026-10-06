import { Chip } from '@mui/material'

export type ChipColor = 'default' | 'success' | 'warning' | 'error' | 'info'

export function StatusChip({ label, color }: { label: string; color: ChipColor }) {
  return <Chip size="small" label={label} color={color} variant={color === 'default' ? 'outlined' : 'filled'} />
}
