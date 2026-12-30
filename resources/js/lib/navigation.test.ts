import { describe, expect, it } from 'vite-plus/test';
import {
    documentTargets,
    flattenNavigation,
    mainNavigation,
    visibleNavigation,
} from '@/lib/navigation';
import { toUrl } from '@/lib/utils';
import type { NavEntry, NavGroup, Permission } from '@/types';

const allowAll = () => true;

function groupTitles(entries: NavEntry[]): string[] {
    return entries.map((entry) => entry.title);
}

function group(entries: NavEntry[], title: string): NavGroup {
    const found = entries.find((entry) => entry.title === title);

    if (!found || !('items' in found)) {
        throw new Error(`No group ${title}`);
    }

    return found;
}

describe('mainNavigation', () => {
    it('groups the modules in the agreed order, with the gateway pages under System', () => {
        expect(
            groupTitles(visibleNavigation(mainNavigation, allowAll)),
        ).toEqual([
            'Dashboard',
            'Master data',
            'Purchase',
            'Inventory',
            'Production',
            'Finance',
            'Accounting',
            'POS',
            'Sales',
            'System',
        ]);

        expect(
            group(
                visibleNavigation(mainNavigation, allowAll),
                'System',
            ).items.map((item) => item.title),
        ).toEqual([
            'Integration logs',
            'Endpoint catalog',
            'ESB connections',
            'Transaction sync',
            'Master sync',
            'Users',
        ]);
    });

    it('lists simple sales first under Sales', () => {
        expect(
            group(
                visibleNavigation(mainNavigation, allowAll),
                'Sales',
            ).items.map((item) => item.title),
        ).toEqual([
            'Simple sales',
            'Sales pushes',
            'Closing recaps',
            'Closing mappings',
            'POS masters',
        ]);
    });

    it('lists cash received, receipts, intercash and disbursements under Finance', () => {
        expect(
            group(
                visibleNavigation(mainNavigation, allowAll),
                'Finance',
            ).items.map((item) => item.title),
        ).toEqual(['Cash received', 'Receipts', 'Intercash', 'Disbursements']);

        const links = flattenNavigation(
            visibleNavigation(mainNavigation, allowAll),
        );

        expect(links).toContainEqual({
            title: 'Cash received',
            group: 'Finance',
            href: '/cash-received',
        });
        expect(links).toContainEqual({
            title: 'Receipts',
            group: 'Finance',
            href: '/receipts',
        });
        expect(links).toContainEqual({
            title: 'Intercash',
            group: 'Finance',
            href: '/intercash',
        });
    });

    it('lists the PR outstanding report under Purchase, after the requests', () => {
        const purchase = group(
            visibleNavigation(mainNavigation, allowAll),
            'Purchase',
        ).items;
        const titles = purchase.map((item) => item.title);

        expect(titles.indexOf('PR outstanding')).toBe(
            titles.indexOf('Purchase requests') + 1,
        );
        expect(
            flattenNavigation(visibleNavigation(mainNavigation, allowAll)),
        ).toContainEqual({
            title: 'PR outstanding',
            group: 'Purchase',
            href: '/pr-outstanding',
        });
    });

    it('lists branches under Master data and visit purposes under POS', () => {
        const links = flattenNavigation(
            visibleNavigation(mainNavigation, allowAll),
        );

        expect(links).toContainEqual({
            title: 'Branches',
            group: 'Master data',
            href: '/branches',
        });
        expect(links).toContainEqual({
            title: 'Visit purposes',
            group: 'POS',
            href: '/visit-purposes',
        });
        expect(links).toContainEqual({
            title: 'Payment methods',
            group: 'POS',
            href: '/payment-methods',
        });
    });

    it('gives every group an icon', () => {
        for (const entry of mainNavigation) {
            expect(entry.icon, entry.title).toBeTruthy();
        }
    });
});

describe('visibleNavigation', () => {
    it('keeps only what the person may open and drops groups left empty', () => {
        const granted: Permission[] = ['dashboard.view', 'users.view'];

        const visible = visibleNavigation(mainNavigation, (permission) =>
            granted.includes(permission),
        );

        expect(groupTitles(visible)).toEqual(['Dashboard', 'System']);
        expect(
            group(visible, 'System').items.map((item) => item.title),
        ).toEqual(['Users']);
    });
});

describe('flattenNavigation', () => {
    it('lists every link once with the group it sits in', () => {
        const links = flattenNavigation(
            visibleNavigation(mainNavigation, allowAll),
        );

        expect(links[0]).toEqual({
            title: 'Dashboard',
            group: null,
            href: '/dashboard',
        });
        expect(links).toContainEqual({
            title: 'Disbursements',
            group: 'Finance',
            href: '/disbursements',
        });
        expect(new Set(links.map((link) => link.href)).size).toBe(links.length);
    });
});

describe('documentTargets', () => {
    it('opens a document by its number on the module show page', () => {
        const disbursements = documentTargets.find(
            (target) => target.title === 'Disbursements',
        );

        expect(disbursements?.permission).toBe('esb.invoke');
        expect(toUrl(disbursements!.href('DB202603200001'))).toBe(
            '/disbursements/DB202603200001',
        );

        const receipts = documentTargets.find(
            (target) => target.title === 'Receipts',
        );
        expect(toUrl(receipts!.href('RC202611010001'))).toBe(
            '/receipts/RC202611010001',
        );

        const intercash = documentTargets.find(
            (target) => target.title === 'Intercash',
        );
        expect(toUrl(intercash!.href('IC202611010001'))).toBe(
            '/intercash/IC202611010001',
        );
    });

    it('covers the documents that are opened by number', () => {
        expect(documentTargets.map((target) => target.title)).toEqual([
            'Purchase requests',
            'Purchase orders',
            'Purchase invoices',
            'Simple purchases',
            'Goods transfer requests',
            'Goods deliveries',
            'Goods receipts',
            'Simple transfers',
            'Item journals',
            'Simple manufacturing',
            'Simple sales',
            'Receipts',
            'Intercash',
            'Disbursements',
            'Memorial journals',
            'Proposed prices',
        ]);
    });
});
