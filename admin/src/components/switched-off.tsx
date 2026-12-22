import { Link } from '@tanstack/react-router'
import { useAuthStore } from '@/stores/auth-store'
import { Page } from '@/components/layout/page'
import { Button } from '@/components/ui/button'

type Flag = 'boosts' | 'shops' | 'seller_ratings'

/**
 * A screen of a feature that is switched OFF (opened by its address; the menu hides it): says so instead of
 * an empty list, and does not ask the server for data it refuses (bug hunt 2026-12-22).
 */
export function SwitchedOff({ flag, title, children }: { flag: Flag; title: string; children: React.ReactNode }) {
  const on = useAuthStore((s) => Boolean(s.user?.[flag]))
  if (on) return <>{children}</>

  return (
    <Page title={title}>
      <div className='max-w-xl space-y-3 rounded-lg border p-5'>
        <p>This is switched OFF, so there is nothing to show here.</p>
        <p className='text-sm text-muted-foreground'>Turn it ON in Feature switches if you want to use it.</p>
        <Button asChild variant='outline'>
          <Link to='/features'>Open Feature switches</Link>
        </Button>
      </div>
    </Page>
  )
}
