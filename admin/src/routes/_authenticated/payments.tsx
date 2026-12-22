import { createFileRoute } from '@tanstack/react-router'
import { SwitchedOff } from '@/components/switched-off'
import { Payments } from '@/features/payments'

export const Route = createFileRoute('/_authenticated/payments')({
  component: () => (
    <SwitchedOff flag='boosts' title='Payments'>
      <Payments />
    </SwitchedOff>
  ),
})
