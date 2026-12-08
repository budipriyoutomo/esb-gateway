import { router } from '@inertiajs/react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import MasterSyncShow from '@/pages/master-sync/show';

afterEach(() => {
    vi.restoreAllMocks();
});

const UPDATE = {
    action: 'update',
    label: 'Update in db2',
    description:
        'Overwrites supplier category "sayur segar" (id 30) in db2 with the data from default. 1 field below changes; every other field stays as it is.',
    warning: null,
};

const CREATE = {
    action: 'create',
    label: 'Create in db2',
    description:
        'Creates a new supplier category "Sayur Segar" in db2 with the data from default.',
    warning:
        'db2 already has supplier category "sayur segar" (id 30) with the same key. The ERP may refuse the create, or keep both. Choose Update to change that one instead.',
};

function renderShow({
    comparison = 'different',
    status = 'compared',
    actions = [UPDATE, CREATE],
    canRun = true,
}: {
    comparison?: string | null;
    status?: string;
    actions?: (typeof UPDATE | typeof CREATE)[];
    canRun?: boolean;
} = {}) {
    return render(
        <MasterSyncShow
            record={{
                id: 4,
                masterType: 'supplier-category',
                sourceConnection: 'default',
                targetConnection: 'db2',
                sourceLabel: 'Sayur Segar',
                comparison,
                status,
                targetId: comparison === 'new' ? null : 30,
                differenceCount: 1,
                actions: actions.map((option) => option.action),
                pulledAt: '2026-12-09T03:00:00+00:00',
                sourceKey: 'sayur segar',
                sourceId: 3,
                payload: { id: 3, name: 'Sayur Segar', active: true },
                draft: { name: 'Sayur Segar' },
                targetSnapshot:
                    comparison === 'new'
                        ? null
                        : { id: 30, name: 'sayur segar', active: true },
                differences:
                    comparison === 'different'
                        ? [
                              {
                                  field: 'name',
                                  label: 'Name',
                                  target: 'sayur segar',
                                  source: 'Sayur Segar',
                              },
                          ]
                        : [],
                notes: [],
                blockReasons: [],
                comparedHash: 'b'.repeat(64),
                lastError: null,
                chosenAction: null,
                comparedAt: '2026-12-09T03:01:00+00:00',
                sentAt: null,
            }}
            actions={actions}
            events={[]}
            canRun={canRun}
            environment="staging_int"
        />,
    );
}

describe('Master sync record', () => {
    it('explains both actions and shows the fields an update changes', () => {
        renderShow();

        const choose = screen.getByRole('region', { name: 'Choose an action' });
        expect(within(choose).getByText(UPDATE.description)).toBeVisible();
        expect(within(choose).getByText(CREATE.description)).toBeVisible();
        expect(
            within(choose).getByText(CREATE.warning, { exact: false }),
        ).toBeVisible();

        const differences = screen.getByRole('region', {
            name: 'Fields that differ',
        });
        expect(within(differences).getByText('sayur segar')).toBeVisible();
        expect(within(differences).getByText('Sayur Segar')).toBeVisible();
    });

    it('sends the chosen action with the comparison the operator saw, only after confirming', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        renderShow();

        await userEvent.click(
            screen.getByRole('button', { name: 'Update in db2' }),
        );
        expect(post).not.toHaveBeenCalled();

        const dialog = screen.getByRole('dialog');
        expect(within(dialog).getByText(UPDATE.description)).toBeVisible();
        expect(
            within(dialog).getByRole('table', { name: 'Fields that change' }),
        ).toBeVisible();

        await userEvent.click(
            within(dialog).getByRole('button', { name: 'Yes, update in db2' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/master-sync/records/4/send');
        expect(post.mock.calls[0]?.[1]).toEqual({
            action: 'update',
            compared_hash: 'b'.repeat(64),
        });
    });

    it('offers no action when nothing differs, or to someone who may not run a sync', () => {
        const { unmount } = renderShow({ comparison: 'same', actions: [] });
        expect(
            screen.queryByRole('region', { name: 'Choose an action' }),
        ).toBeNull();
        unmount();

        renderShow({ canRun: false });
        expect(
            screen.queryByRole('button', { name: 'Update in db2' }),
        ).toBeNull();
    });

    it('lets an unconfirmed send be settled by comparing again', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        renderShow({ status: 'unconfirmed', actions: [] });

        await userEvent.click(
            screen.getByRole('button', { name: 'I have checked db2' }),
        );

        expect(post.mock.calls[0]?.[0]).toBe('/master-sync/records/4/settle');
    });
});
