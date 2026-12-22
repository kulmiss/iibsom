import { createFileRoute } from '@tanstack/react-router'
import { SwitchedOff } from '@/components/switched-off'
import { Shops } from '@/features/shops'

export const Route = createFileRoute('/_authenticated/shops')({
  component: () => (
    <SwitchedOff flag='shops' title='Shops'>
      <Shops />
    </SwitchedOff>
  ),
})
