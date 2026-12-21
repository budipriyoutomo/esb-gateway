import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@/components/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { usePermissions } from '@/hooks/use-permissions';

type ConnectionSource =
    | 'disabled'
    | 'database'
    | 'override'
    | 'config'
    | 'none';

type Connection = {
    family: string;
    baseUrl: string | null;
    configured: boolean;
    active: boolean;
    probeAvailable: boolean;
    source: ConnectionSource;
    authMechanism: string;
    /** What this family may use (ADR-039): only core logs in, only the others inherit. */
    authMechanisms: string[];
    /** The credential the family is actually sent; never the credential itself. */
    effectiveAuth: {
        mechanism: string | null;
        inherited: boolean;
        error: string | null;
    };
    hasCredential: boolean;
    note: string | null;
};

/** Labels for EsbAuthMechanism on the server. */
const AUTH_MECHANISM_LABELS: Record<string, string> = {
    login: 'Username and password (login)',
    static_token: 'Static token',
    basic: 'Basic auth (backend username and password)',
    inherit: 'Same credential as core',
};

/** What the vendor documents for each host family (ADR-039). */
const FAMILY_AUTH_HINT: Record<string, string> = {
    core: 'ESB Core takes the access token of its Login API: use a dedicated integration account, never a person’s.',
    fnb_backend:
        'The vendor documents a static token from the ESB project PIC. Until one is issued, use the core credential.',
    pos: 'The vendor documents Basic auth with a backend username and password from the ESB team.',
    voucher:
        'No operations are documented on this host any more; the core credential is the safe default.',
};

function effectiveAuthLabel(connection: Connection): string {
    const { mechanism, inherited } = connection.effectiveAuth;
    const label =
        mechanism === null
            ? 'Unusable'
            : (AUTH_MECHANISM_LABELS[mechanism] ?? mechanism);

    if (inherited) {
        return `Same as core: ${label}`;
    }

    const stored = connection.hasCredential ? 'stored' : 'from environment';

    return `${label}, ${stored}`;
}

type ProbeResult = {
    family: string;
    connection?: string;
    reachable: boolean | null;
    outcome: string | null;
    message: string;
};

type Props = {
    connection: string;
    connectionNames: string[];
    connections: Connection[];
    defaultBaseUrls: Record<string, string | null> | null;
    environment: string;
    authMechanism: string;
    canManage: boolean;
};

const DEFAULT_CONNECTION = 'default';

/** Mirrors EsbConnectionName::PATTERN on the server. */
const CONNECTION_NAME_PATTERN = /^[a-z][a-z0-9_-]{0,31}$/;

/**
 * Sent with every write so a named connection's rows are the ones changed.
 * Left out for the default connection, which is what an absent name means.
 */
function connectionPayload(connection: string): { connection?: string } {
    return connection === DEFAULT_CONNECTION ? {} : { connection };
}

const SOURCE_LABEL: Record<ConnectionSource, string> = {
    disabled: 'Edited here',
    database: 'Edited here',
    override: 'Env override',
    config: 'Configuration',
    none: 'Undocumented',
};

/**
 * A database row outranks an environment override, which outranks the family
 * table. Saying which one won is what stops an operator debugging an override
 * that has no effect by guesswork.
 */
const SOURCE_HINT: Record<ConnectionSource, string> = {
    disabled:
        'A connection saved in this screen and switched off. The gateway refuses every call to this family.',
    database:
        'A connection saved in this screen, which takes precedence over the environment override and config/esb.php.',
    override: 'An ESB_BASE_URL_* environment override.',
    config: 'The family table in config/esb.php.',
    none: 'No base URL is documented for this family in this environment.',
};

/**
 * What a failure means when the ESB did answer. Authentication and
 * authorization send an operator to different places.
 */
const OUTCOME_HINT: Record<string, string> = {
    authentication:
        'The ERP service answered, so the host is up. It rejected the gateway credential: check the stored token, or the username and password.',
    authorization:
        "The ERP service answered, so the host is up. What failed is the gateway credential's privileges for this operation.",
};

export default function EsbConnectionsIndex({
    connection,
    connectionNames,
    connections,
    defaultBaseUrls,
    environment,
    authMechanism,
    canManage,
}: Props) {
    const { can } = usePermissions();
    const { flash } = usePage().props;
    const probe = flash.probe as ProbeResult | null;
    const [editing, setEditing] = useState<Connection | null>(null);
    const [probing, setProbing] = useState<string | null>(null);
    const [addingConnection, setAddingConnection] = useState(false);
    const isDefault = connection === DEFAULT_CONNECTION;
    const names = connectionNames.includes(connection)
        ? connectionNames
        : [...connectionNames, connection];

    function openConnection(name: string) {
        router.get(
            '/esb-connections',
            name === DEFAULT_CONNECTION ? {} : { connection: name },
        );
    }

    function runProbe(family: string) {
        router.post(
            `/esb-connections/${family}/test`,
            connectionPayload(connection),
            {
                preserveScroll: true,
                onStart: () => {
                    setProbing(family);
                },
                onFinish: () => {
                    setProbing(null);
                },
            },
        );
    }

    return (
        <>
            <Head title="ESB connections" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="ESB connections"
                    description={`Environment: ${environment}. Authentication: ${authMechanism}.`}
                />

                <div className="flex flex-wrap items-end gap-2">
                    <div className="grid gap-2">
                        <Label htmlFor="connection">Connection</Label>
                        <Select
                            value={connection}
                            onValueChange={openConnection}
                        >
                            <SelectTrigger id="connection" className="w-56">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {names.map((name) => (
                                    <SelectItem key={name} value={name}>
                                        {name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    {canManage && (
                        <Button
                            variant="outline"
                            onClick={() => {
                                setAddingConnection(true);
                            }}
                        >
                            New connection
                        </Button>
                    )}
                </div>

                {isDefault ? (
                    <p className="text-muted-foreground max-w-3xl text-sm">
                        A connection saved here overrides{' '}
                        <code>config/esb.php</code> for this environment, so an
                        ESB can be repointed without a deploy. Credentials are
                        encrypted at rest and never shown again after they are
                        saved &mdash; the most this screen will tell you is
                        whether one is stored. Every change is recorded in the
                        audit log.
                    </p>
                ) : (
                    <p className="text-muted-foreground max-w-3xl text-sm">
                        The <code>{connection}</code> connection reaches another
                        ESB database with its own credential. It uses only the
                        families saved here and{' '}
                        <strong>never falls back</strong> to{' '}
                        <code>config/esb.php</code> or the default connection.
                        Save at least the <code>core</code> family with a
                        credential. Credentials are encrypted at rest, never
                        shown again, and every change is audited.
                    </p>
                )}

                {flash.status && (
                    <p className="border-success/30 bg-success/10 rounded-xl border p-3 text-sm">
                        {flash.status}
                    </p>
                )}

                {probe && (
                    <div className="border-sidebar-border/70 dark:border-sidebar-border rounded-xl border p-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="font-mono text-xs">
                                {probe.connection &&
                                probe.connection !== DEFAULT_CONNECTION
                                    ? `${probe.connection} / ${probe.family}`
                                    : probe.family}
                            </span>
                            <Badge
                                variant={
                                    probe.reachable === true
                                        ? 'default'
                                        : probe.reachable === false
                                          ? 'destructive'
                                          : 'secondary'
                                }
                            >
                                {probe.reachable === true
                                    ? 'Reachable'
                                    : probe.reachable === false
                                      ? 'Unreachable'
                                      : 'Not probed'}
                            </Badge>
                            {probe.outcome && (
                                <span className="text-muted-foreground text-xs">
                                    {probe.outcome}
                                </span>
                            )}
                        </div>
                        <p className="text-muted-foreground mt-2 text-sm">
                            {probe.message}
                        </p>
                        {probe.reachable === true && probe.outcome && (
                            <p className="text-muted-foreground mt-1 text-xs">
                                {OUTCOME_HINT[probe.outcome] ??
                                    'The ERP service answered, so the host is up, but it reported an error.'}
                            </p>
                        )}
                    </div>
                )}

                <div className="border-sidebar-border/70 dark:border-sidebar-border rounded-xl border p-2">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Family</TableHead>
                                <TableHead>Base URL</TableHead>
                                <TableHead>Source</TableHead>
                                <TableHead>Credential</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {connections.map((connection) => (
                                <TableRow key={connection.family}>
                                    <TableCell className="font-mono text-xs">
                                        {connection.family}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground font-mono text-xs">
                                        {connection.baseUrl ?? '—'}
                                    </TableCell>
                                    <TableCell>
                                        <span
                                            className="text-muted-foreground text-xs"
                                            title={
                                                SOURCE_HINT[connection.source]
                                            }
                                        >
                                            {!isDefault &&
                                            connection.source === 'none'
                                                ? 'Not set'
                                                : SOURCE_LABEL[
                                                      connection.source
                                                  ]}
                                        </span>
                                    </TableCell>
                                    <TableCell>
                                        {connection.effectiveAuth.error ===
                                        null ? (
                                            <span className="text-muted-foreground text-xs">
                                                {connection.hasCredential ||
                                                isDefault ||
                                                connection.effectiveAuth
                                                    .inherited
                                                    ? effectiveAuthLabel(
                                                          connection,
                                                      )
                                                    : 'Not stored'}
                                            </span>
                                        ) : (
                                            <span
                                                className="text-destructive text-xs"
                                                title={
                                                    connection.effectiveAuth
                                                        .error
                                                }
                                            >
                                                Unusable credential setting
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            variant={
                                                !connection.active
                                                    ? 'outline'
                                                    : connection.configured
                                                      ? 'default'
                                                      : 'secondary'
                                            }
                                        >
                                            {!connection.active
                                                ? 'Disabled'
                                                : connection.configured
                                                  ? 'Active'
                                                  : 'Not configured'}
                                        </Badge>
                                        {connection.note && (
                                            <p className="text-muted-foreground mt-1 max-w-md text-xs">
                                                {connection.note}
                                            </p>
                                        )}
                                    </TableCell>
                                    <TableCell className="space-x-2 text-right">
                                        {can('esb-connections.test') && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                disabled={
                                                    !connection.active ||
                                                    !connection.configured ||
                                                    !connection.probeAvailable ||
                                                    probing !== null
                                                }
                                                onClick={() => {
                                                    runProbe(connection.family);
                                                }}
                                            >
                                                {probing === connection.family
                                                    ? 'Testing…'
                                                    : 'Test'}
                                            </Button>
                                        )}
                                        {canManage && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() => {
                                                    setEditing(connection);
                                                }}
                                            >
                                                Edit
                                            </Button>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>

            {editing && (
                <EditConnectionDialog
                    connectionName={connection}
                    connection={editing}
                    defaultBaseUrl={defaultBaseUrls?.[editing.family] ?? null}
                    environment={environment}
                    onClose={() => {
                        setEditing(null);
                    }}
                />
            )}

            {addingConnection && (
                <NewConnectionDialog
                    existing={names}
                    onOpen={openConnection}
                    onClose={() => {
                        setAddingConnection(false);
                    }}
                />
            )}
        </>
    );
}

/**
 * Starting a connection only opens it: nothing is stored until a family is
 * saved, so an abandoned name leaves no trace.
 */
function NewConnectionDialog({
    existing,
    onOpen,
    onClose,
}: {
    existing: string[];
    onOpen: (name: string) => void;
    onClose: () => void;
}) {
    const [name, setName] = useState('');
    const trimmed = name.trim();
    const error =
        trimmed === ''
            ? null
            : !CONNECTION_NAME_PATTERN.test(trimmed)
              ? 'Use a lowercase slug: a letter, then letters, digits, "-" or "_", at most 32 characters.'
              : existing.includes(trimmed)
                ? 'A connection with this name already exists.'
                : null;

    function submit(event: React.FormEvent) {
        event.preventDefault();

        if (trimmed === '' || error !== null) {
            return;
        }

        onClose();
        onOpen(trimmed);
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent>
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>New connection</DialogTitle>
                        <DialogDescription>
                            A named connection reaches another ESB database with
                            its own credential, for example <code>db2</code>. It
                            is saved when you save its first family.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2 py-4">
                        <Label htmlFor="new_connection_name">Name</Label>
                        <Input
                            id="new_connection_name"
                            autoComplete="off"
                            value={name}
                            onChange={(event) => {
                                setName(event.target.value);
                            }}
                            placeholder="db2"
                        />
                        {error && (
                            <p className="text-destructive text-xs">{error}</p>
                        )}
                    </div>

                    <DialogFooter>
                        <Button
                            type="submit"
                            disabled={trimmed === '' || error !== null}
                        >
                            Open
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function EditConnectionDialog({
    connectionName,
    connection,
    defaultBaseUrl,
    environment,
    onClose,
}: {
    connectionName: string;
    connection: Connection;
    defaultBaseUrl: string | null;
    environment: string;
    onClose: () => void;
}) {
    const isDefault = connectionName === DEFAULT_CONNECTION;
    const form = useForm({
        ...connectionPayload(connectionName),
        base_url: connection.baseUrl ?? '',
        auth_mechanism: connection.authMechanism,
        static_token: '',
        username: '',
        password: '',
        is_active: connection.active,
    });

    function submit(event: React.FormEvent) {
        event.preventDefault();

        form.put(`/esb-connections/${connection.family}`, {
            preserveScroll: true,
            onSuccess: onClose,
        });
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent>
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>
                            {isDefault
                                ? `Edit the ${connection.family} connection`
                                : `Edit ${connection.family} on the "${connectionName}" connection`}
                        </DialogTitle>
                        <DialogDescription>
                            This repoints the {connection.family} family
                            {isDefault
                                ? ''
                                : ` of the "${connectionName}" connection`}{' '}
                            in the {environment} environment. Traffic moves as
                            soon as you save.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 py-4">
                        <div className="grid gap-2">
                            <Label htmlFor="base_url">Base URL</Label>
                            <Input
                                id="base_url"
                                value={form.data.base_url}
                                onChange={(event) => {
                                    form.setData(
                                        'base_url',
                                        event.target.value,
                                    );
                                }}
                                placeholder="https://"
                            />
                            {!isDefault &&
                                defaultBaseUrl !== null &&
                                form.data.base_url !== defaultBaseUrl && (
                                    <Button
                                        type="button"
                                        variant="link"
                                        size="sm"
                                        className="h-auto justify-start p-0 text-xs"
                                        onClick={() => {
                                            form.setData(
                                                'base_url',
                                                defaultBaseUrl,
                                            );
                                        }}
                                    >
                                        Use the default connection&apos;s host (
                                        {defaultBaseUrl})
                                    </Button>
                                )}
                            {form.errors.base_url && (
                                <p className="text-destructive text-xs">
                                    {form.errors.base_url}
                                </p>
                            )}
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="auth_mechanism">
                                Authentication
                            </Label>
                            <Select
                                value={form.data.auth_mechanism}
                                onValueChange={(value) => {
                                    form.setData('auth_mechanism', value);
                                }}
                            >
                                <SelectTrigger id="auth_mechanism">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {connection.authMechanisms.map(
                                        (mechanism) => (
                                            <SelectItem
                                                key={mechanism}
                                                value={mechanism}
                                            >
                                                {AUTH_MECHANISM_LABELS[
                                                    mechanism
                                                ] ?? mechanism}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                            {FAMILY_AUTH_HINT[connection.family] && (
                                <p className="text-muted-foreground text-xs">
                                    {FAMILY_AUTH_HINT[connection.family]}
                                </p>
                            )}
                            {form.errors.auth_mechanism && (
                                <p className="text-destructive text-xs">
                                    {form.errors.auth_mechanism}
                                </p>
                            )}
                        </div>

                        {form.data.auth_mechanism === 'inherit' ? (
                            <p className="text-muted-foreground text-xs">
                                Calls to {connection.family} are sent the core
                                credential of this connection. Nothing is stored
                                on this row.
                            </p>
                        ) : form.data.auth_mechanism === 'static_token' ? (
                            <div className="grid gap-2">
                                <Label htmlFor="static_token">
                                    Static token
                                </Label>
                                <Input
                                    id="static_token"
                                    type="password"
                                    autoComplete="off"
                                    value={form.data.static_token}
                                    onChange={(event) => {
                                        form.setData(
                                            'static_token',
                                            event.target.value,
                                        );
                                    }}
                                    placeholder={
                                        connection.hasCredential
                                            ? 'Stored — leave blank to keep it'
                                            : ''
                                    }
                                />
                                {form.errors.static_token && (
                                    <p className="text-destructive text-xs">
                                        {form.errors.static_token}
                                    </p>
                                )}
                            </div>
                        ) : (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="username">
                                        {form.data.auth_mechanism === 'basic'
                                            ? 'Backend username'
                                            : 'Username'}
                                    </Label>
                                    <Input
                                        id="username"
                                        autoComplete="off"
                                        value={form.data.username}
                                        onChange={(event) => {
                                            form.setData(
                                                'username',
                                                event.target.value,
                                            );
                                        }}
                                    />
                                    {form.errors.username && (
                                        <p className="text-destructive text-xs">
                                            {form.errors.username}
                                        </p>
                                    )}
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="password">
                                        {form.data.auth_mechanism === 'basic'
                                            ? 'Backend password'
                                            : 'Password'}
                                    </Label>
                                    <Input
                                        id="password"
                                        type="password"
                                        autoComplete="off"
                                        value={form.data.password}
                                        onChange={(event) => {
                                            form.setData(
                                                'password',
                                                event.target.value,
                                            );
                                        }}
                                        placeholder={
                                            connection.hasCredential
                                                ? 'Stored — leave blank to keep it'
                                                : ''
                                        }
                                    />
                                    {form.errors.password && (
                                        <p className="text-destructive text-xs">
                                            {form.errors.password}
                                        </p>
                                    )}
                                </div>
                            </>
                        )}

                        <div className="flex items-start gap-2">
                            <Checkbox
                                id="is_active"
                                checked={form.data.is_active}
                                onCheckedChange={(checked) => {
                                    form.setData('is_active', checked === true);
                                }}
                            />
                            <div className="grid gap-1">
                                <Label htmlFor="is_active">Active</Label>
                                <p className="text-muted-foreground text-xs">
                                    When off, the gateway refuses every call to
                                    the {connection.family} family
                                    {isDefault ? '' : ` of this connection`}. It
                                    does not fall back to configuration.
                                </p>
                            </div>
                        </div>

                        <p className="text-muted-foreground text-xs">
                            A saved credential is encrypted and never shown
                            again. Leaving a credential field blank keeps the
                            one already stored.
                        </p>
                    </div>

                    <DialogFooter className="gap-2">
                        {(connection.source === 'database' ||
                            connection.source === 'disabled') && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => {
                                    router.delete(
                                        `/esb-connections/${connection.family}`,
                                        {
                                            data: connectionPayload(
                                                connectionName,
                                            ),
                                            preserveScroll: true,
                                            onSuccess: onClose,
                                        },
                                    );
                                }}
                            >
                                {isDefault
                                    ? 'Revert to configuration'
                                    : 'Remove from this connection'}
                            </Button>
                        )}
                        <Button type="submit" disabled={form.processing}>
                            Save
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
