import { createFileRoute } from '@tanstack/react-router'
import { SwitchedOff } from '@/components/switched-off'
import { Reviews } from '@/features/reviews'

export const Route = createFileRoute('/_authenticated/reviews')({
  component: () => (
    <SwitchedOff flag='seller_ratings' title='Ratings'>
      <Reviews />
    </SwitchedOff>
  ),
})
