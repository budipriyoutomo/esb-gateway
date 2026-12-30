import { Link } from '@inertiajs/react';
import { usePermissions } from '@/hooks/use-permissions';
import { cn } from '@/lib/utils';
import { index, payments } from '@/routes/pos-masters';

/**
 * Moves between what the POS sent (ADR-045). The menus are compared with
 * the ESB's, so that page needs esb.invoke.
 */
export function PosMasterNav({ current }: { current: 'menus' | 'payments' }) {
    const { can } = usePermissions();
    const links = [
        ...(can('esb.invoke')
            ? [
                  {
                      key: 'menus',
                      label: 'Menus & products',
                      href: index().url,
                  },
              ]
            : []),
        { key: 'payments', label: 'Payment methods', href: payments().url },
    ];

    return (
        <nav aria-label="POS masters" className="flex flex-wrap gap-1">
            {links.map((link) => (
                <Link
                    key={link.key}
                    href={link.href}
                    aria-current={link.key === current ? 'page' : undefined}
                    className={cn(
                        'rounded-md px-3 py-1.5 text-sm',
                        link.key === current
                            ? 'bg-muted font-medium'
                            : 'text-muted-foreground hover:bg-muted/50',
                    )}
                >
                    {link.label}
                </Link>
            ))}
        </nav>
    );
}
