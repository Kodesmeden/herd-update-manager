import { Head, router, usePoll } from '@inertiajs/react';
import { CloudDownload, RefreshCw, Search, Upload } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import InstallationRow from '@/components/installation-row';
import type { Installation } from '@/components/installation-row';
import InstallationsRail from '@/components/installations-rail';
import type { ViewKey } from '@/components/installations-rail';
import PhpCliBadge from '@/components/php-cli-badge';
import SectionDialog from '@/components/section-dialog';
import SectionTabs from '@/components/section-tabs';
import type { Section } from '@/components/section-tabs';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import SimpleTooltip from '@/components/ui/simple-tooltip';
import { useLastFetch } from '@/hooks/use-last-fetch';
import { getCsrfToken } from '@/lib/utils';
import type { InstallationMeta } from '@/types/git';
import {
    fetchAll,
    hide,
    index,
    push,
    pushAll,
    update,
    updateAll,
} from '@/actions/App/Http/Controllers/InstallationController';

interface Props {
    installations: Installation[];
    showHidden: boolean;
    hiddenCount: number;
    sections: Section[];
    activeSectionId: number | null;
    busySectionIds: (number | null)[];
    herdPath: string;
    claudeEnabled: boolean;
}

type PushDialog =
    | { kind: 'one'; installation: Installation }
    | { kind: 'all' }
    | { kind: 'selected'; ids: number[] }
    | {
          kind: 'pr';
          installation: Installation;
          submit: (
              commitMessage: string | null,
              generateMessage: boolean,
          ) => void;
      };

const DEFAULT_COMMIT_MESSAGE = 'Update';

const COLUMNS =
    'grid grid-cols-[24px_minmax(210px,1.6fr)_56px_minmax(150px,1.2fr)_116px_minmax(140px,1.8fr)_332px] items-center gap-x-3';

const VIEW_TITLES: Record<Exclude<ViewKey, 'all'>, string> = {
    dirty: 'Uncommitted changes',
    behind: 'Behind main',
    pr: 'Open pull requests',
    hidden: 'Hidden',
};

export default function Welcome({
    installations,
    showHidden,
    hiddenCount,
    sections,
    activeSectionId,
    busySectionIds,
    herdPath,
    claudeEnabled,
}: Props) {
    const [metaMap, setMetaMap] = useState<Record<number, InstallationMeta>>(
        {},
    );
    const [view, setView] = useState<ViewKey>(showHidden ? 'hidden' : 'all');
    const [query, setQuery] = useState('');
    const [selected, setSelected] = useState<number[]>([]);
    const [pushDialog, setPushDialog] = useState<PushDialog | null>(null);
    const [commitMessage, setCommitMessage] = useState(DEFAULT_COMMIT_MESSAGE);
    const [claudeWritesMessage, setClaudeWritesMessage] = useState(true);
    const generateMessage = claudeEnabled && claudeWritesMessage;
    const [fetchingSections, setFetchingSections] = useState<(number | null)[]>(
        [],
    );
    const fetching = fetchingSections.includes(activeSectionId);
    const [fetchErrors, setFetchErrors] = useState<
        Record<string, string | null>
    >({});
    const fetchError = fetchErrors[String(activeSectionId)] ?? null;
    const { lastFetch, markFetched } = useLastFetch(activeSectionId);
    const [sectionDialog, setSectionDialog] = useState<
        'create' | 'edit' | null
    >(null);

    // The page stays mounted between sections, which keeps the loaded project
    // info and a running fetch. Filters, selection and dialogs start over.
    const [shownSectionId, setShownSectionId] = useState(activeSectionId);

    if (shownSectionId !== activeSectionId) {
        setShownSectionId(activeSectionId);
        setView(showHidden ? 'hidden' : 'all');
        setQuery('');
        setSelected([]);
        setPushDialog(null);
        setSectionDialog(null);
    }

    const activeSection =
        sections.find((section) => section.id === activeSectionId) ?? null;
    const sectionQuery = activeSection ? { section: activeSection.id } : {};
    const allLabel = activeSection?.name ?? 'All sites';
    const noun = activeSection ? 'project' : 'site';

    const handleMeta = useCallback(
        (installationId: number, meta: InstallationMeta) => {
            setMetaMap((prev) => ({ ...prev, [installationId]: meta }));
        },
        [],
    );

    const visible = installations.filter((i) => !i.hidden);

    const counts: Record<ViewKey, number> = {
        all: visible.length,
        dirty: visible.filter((i) => metaMap[i.id]?.git?.has_changes).length,
        behind: visible.filter(
            (i) => (metaMap[i.id]?.git?.behind_default ?? 0) > 0,
        ).length,
        pr: visible.filter((i) => metaMap[i.id]?.git?.pull_request).length,
        hidden: hiddenCount,
    };

    const rows = useMemo(() => {
        const needle = query.trim().toLowerCase();

        return installations.filter((installation) => {
            const info = metaMap[installation.id]?.git;

            if (
                view === 'hidden' ? !installation.hidden : installation.hidden
            ) {
                return false;
            }

            if (view === 'dirty' && !info?.has_changes) {
                return false;
            }

            if (view === 'behind' && !(info && info.behind_default > 0)) {
                return false;
            }

            if (view === 'pr' && !info?.pull_request) {
                return false;
            }

            if (!needle) {
                return true;
            }

            const haystack = [
                installation.name,
                metaMap[installation.id]?.app_name ?? '',
                info?.branch ?? '',
            ]
                .join(' ')
                .toLowerCase();

            return haystack.includes(needle);
        });
    }, [installations, metaMap, view, query]);

    const selectedInView = selected.filter((id) =>
        rows.some((row) => row.id === id),
    );
    const allSelected =
        rows.length > 0 && selectedInView.length === rows.length;

    const isBusy = installations.some(
        (i) => i.status === 'running' || i.status === 'pushing',
    );
    const hasRecentStatus = installations.some((i) => i.status !== 'idle');
    const anyHasChanges = visible.some((i) => metaMap[i.id]?.git?.has_changes);

    const shouldPoll = hasRecentStatus || busySectionIds.length > 0;

    const { stop, start } = usePoll(2000, {}, { autoStart: false });

    // Only poll while a background job is in flight, in this section or another
    useEffect(() => {
        if (shouldPoll) {
            start();
        } else {
            stop();
        }
    }, [shouldPoll, start, stop]);

    // Updating this app rebuilds its own assets. Inertia keeps the current page
    // when a background poll meets the new asset version, so every poll after
    // the build would be dropped and the progress would freeze
    useEffect(
        () =>
            router.on('location', (event) => {
                if (event.detail.versionChange) {
                    window.location.reload();
                }
            }),
        [],
    );

    function handleViewChange(next: ViewKey) {
        setSelected([]);
        setView(next);

        if (next === 'hidden' && !showHidden) {
            router.get(
                index.url(),
                { ...sectionQuery, show_hidden: 1 },
                { preserveScroll: true, preserveState: true },
            );
        }

        if (next !== 'hidden' && showHidden) {
            router.get(index.url(), sectionQuery, {
                preserveScroll: true,
                preserveState: true,
            });
        }
    }

    function toggleSelect(installationId: number) {
        setSelected((prev) =>
            prev.includes(installationId)
                ? prev.filter((id) => id !== installationId)
                : [...prev, installationId],
        );
    }

    function toggleSelectAll() {
        setSelected(allSelected ? [] : rows.map((row) => row.id));
    }

    async function handleFetchAll() {
        const sectionId = activeSectionId;
        const setFetchError = (error: string | null) =>
            setFetchErrors((prev) => ({ ...prev, [String(sectionId)]: error }));

        setFetchingSections((prev) => [...prev, sectionId]);
        setFetchError(null);

        try {
            const response = await fetch(
                fetchAll.url({ query: sectionQuery }),
                {
                    method: 'POST',
                    headers: { 'X-XSRF-TOKEN': getCsrfToken() },
                },
            );

            if (!response.ok) {
                throw new Error(`Fetch all returned ${response.status}`);
            }

            const { failed }: { failed: string[] } = await response.json();

            if (failed.length > 0) {
                setFetchError(`Failed: ${failed.join(', ')}`);
            } else {
                markFetched();
            }
        } catch {
            setFetchError('Fetch failed');
        }

        router.reload();

        setFetchingSections((prev) => prev.filter((id) => id !== sectionId));
    }

    /**
     * Run a per-installation POST for each id, then pull the list back in.
     */
    async function postForEach(
        ids: number[],
        url: (id: number) => string,
        body?: Record<string, string | boolean | null>,
    ) {
        for (const id of ids) {
            try {
                await fetch(url(id), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-XSRF-TOKEN': getCsrfToken(),
                    },
                    body: body ? JSON.stringify(body) : undefined,
                });
            } catch {
                // silently fail, the reload below shows the real state
            }
        }

        setSelected([]);
        router.reload();
    }

    function handleUpdate(installation: Installation) {
        router.post(update.url(installation.id), {}, { preserveScroll: true });
    }

    function handleUpdateAll() {
        router.post(
            updateAll.url({ query: sectionQuery }),
            {},
            { preserveScroll: true },
        );
    }

    function handleUpdateSelected() {
        postForEach(selectedInView, (id) => update.url(id));
    }

    async function handleHideSelected() {
        for (const id of selectedInView) {
            try {
                await fetch(hide.url(id), {
                    method: 'PATCH',
                    headers: { 'X-XSRF-TOKEN': getCsrfToken() },
                });
            } catch {
                // silently fail, the reload below shows the real state
            }
        }

        setSelected([]);
        router.reload();
    }

    function openPushDialog(dialog: PushDialog) {
        setCommitMessage(DEFAULT_COMMIT_MESSAGE);
        setPushDialog(dialog);
    }

    const canConfirmPush = generateMessage || commitMessage.trim() !== '';

    function handleConfirmPush() {
        if (!pushDialog || !canConfirmPush) {
            return;
        }

        // Left empty, the server falls back to the default if Claude cannot write a message
        const message = generateMessage ? null : commitMessage.trim();
        const data = { message, generate_message: generateMessage };

        if (pushDialog.kind === 'pr') {
            pushDialog.submit(message, generateMessage);
        } else if (pushDialog.kind === 'one') {
            router.post(push.url(pushDialog.installation.id), data, {
                preserveScroll: true,
            });
        } else if (pushDialog.kind === 'all') {
            router.post(pushAll.url({ query: sectionQuery }), data, {
                preserveScroll: true,
            });
        } else {
            postForEach(pushDialog.ids, (id) => push.url(id), data);
        }

        setPushDialog(null);
        setCommitMessage(DEFAULT_COMMIT_MESSAGE);
    }

    const dialogTitle =
        pushDialog?.kind === 'pr'
            ? `Commit and open a PR for ${pushDialog.installation.name}`
            : pushDialog?.kind === 'one'
              ? `Push ${pushDialog.installation.name}`
              : pushDialog?.kind === 'selected'
                ? `Push ${pushDialog.ids.length} ${noun}s`
                : `Push all in ${activeSection?.name ?? 'Laravel sites'}`;

    return (
        <>
            <Head title="Herd Update Manager" />

            <div className="flex min-h-screen">
                <InstallationsRail
                    view={view}
                    counts={counts}
                    allLabel={allLabel}
                    herdPath={herdPath}
                    lastFetch={lastFetch}
                    fetchError={fetchError}
                    onViewChange={handleViewChange}
                />

                <main className="flex min-w-[1180px] flex-1 flex-col">
                    <SectionTabs
                        sections={sections}
                        activeSectionId={activeSectionId}
                        busySectionIds={[
                            ...busySectionIds,
                            ...fetchingSections,
                        ]}
                        onCreate={() => setSectionDialog('create')}
                        onEdit={() => setSectionDialog('edit')}
                    />

                    <header className="flex h-[58px] items-center gap-3.5 border-b border-border bg-card px-5">
                        <h1 className="text-[15px] font-semibold">
                            {view === 'all' ? allLabel : VIEW_TITLES[view]}
                        </h1>
                        <span className="font-mono text-xs text-muted-foreground">
                            {rows.length} of {counts.all}
                        </span>

                        <div className="ml-3 flex h-8 w-72 items-center gap-2 rounded-lg border border-input bg-background px-2.5">
                            <Search className="h-3.5 w-3.5 shrink-0 text-muted-foreground" />
                            <input
                                aria-label={`Filter ${noun}s`}
                                placeholder={`Filter ${noun}s`}
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                className="min-w-0 flex-1 bg-transparent text-[13px] outline-none placeholder:text-muted-foreground"
                            />
                        </div>

                        <div className="ml-auto flex items-center gap-2">
                            <PhpCliBadge />

                            <SimpleTooltip content="Fetch latest from all remotes">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={handleFetchAll}
                                    disabled={fetching}
                                >
                                    <CloudDownload
                                        className={`h-4 w-4 ${fetching ? 'animate-pulse' : ''}`}
                                    />
                                    {fetching ? 'Fetching...' : 'Fetch all'}
                                </Button>
                            </SimpleTooltip>

                            {anyHasChanges && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        openPushDialog({ kind: 'all' })
                                    }
                                    disabled={isBusy}
                                >
                                    <Upload className="h-4 w-4" />
                                    Push all
                                </Button>
                            )}

                            <Button
                                size="sm"
                                onClick={handleUpdateAll}
                                disabled={isBusy || counts.all === 0}
                                className="bg-brand text-brand-foreground hover:bg-brand/90"
                            >
                                <RefreshCw
                                    className={`h-4 w-4 ${isBusy ? 'animate-spin' : ''}`}
                                />
                                Update all ({counts.all})
                            </Button>
                        </div>
                    </header>

                    {selectedInView.length > 0 && (
                        <div className="flex h-11 items-center gap-3 border-b border-border bg-brand/5 px-5">
                            <span className="text-[13px] font-semibold text-brand">
                                {selectedInView.length} selected
                            </span>
                            <Button
                                variant="outline"
                                size="sm"
                                className="h-7"
                                onClick={handleUpdateSelected}
                                disabled={isBusy}
                            >
                                Update packages
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                className="h-7"
                                onClick={() =>
                                    openPushDialog({
                                        kind: 'selected',
                                        ids: selectedInView,
                                    })
                                }
                                disabled={isBusy}
                            >
                                Push
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                className="h-7"
                                onClick={handleHideSelected}
                                disabled={isBusy}
                            >
                                Hide
                            </Button>
                            <Button
                                variant="ghost"
                                size="sm"
                                className="ml-auto h-7"
                                onClick={() => setSelected([])}
                            >
                                Clear
                            </Button>
                        </div>
                    )}

                    <div className="px-5 py-4">
                        <div className="rounded-xl border border-border bg-card shadow-xs">
                            <div
                                className={`${COLUMNS} h-9 rounded-t-xl border-b border-border bg-muted/40 px-3.5 font-mono text-[10px] font-semibold tracking-[0.11em] text-muted-foreground uppercase`}
                            >
                                <Checkbox
                                    aria-label="Select all"
                                    checked={allSelected}
                                    onCheckedChange={toggleSelectAll}
                                />
                                <span>Project</span>
                                <span>
                                    {activeSection ? 'Version' : 'Laravel'}
                                </span>
                                <span>Branch</span>
                                <span>State</span>
                                <span>Last commit</span>
                                <span className="text-right">Actions</span>
                            </div>

                            {rows.map((installation) => (
                                <InstallationRow
                                    key={installation.id}
                                    installation={installation}
                                    meta={metaMap[installation.id] ?? null}
                                    columns={COLUMNS}
                                    selected={selected.includes(
                                        installation.id,
                                    )}
                                    onSelect={toggleSelect}
                                    onMeta={handleMeta}
                                    onUpdate={handleUpdate}
                                    onPush={(inst) =>
                                        openPushDialog({
                                            kind: 'one',
                                            installation: inst,
                                        })
                                    }
                                    onCreatePr={(inst, submit) =>
                                        openPushDialog({
                                            kind: 'pr',
                                            installation: inst,
                                            submit,
                                        })
                                    }
                                />
                            ))}

                            {rows.length === 0 && (
                                <p className="py-12 text-center text-[13px] text-muted-foreground">
                                    {query.trim()
                                        ? `No ${noun}s match “${query.trim()}”.`
                                        : 'Nothing in this view right now.'}
                                </p>
                            )}

                            <div className="flex items-center justify-between rounded-b-xl px-4 py-2.5 font-mono text-[11px] text-muted-foreground/70">
                                <span>
                                    {counts.dirty} uncommitted · {counts.behind}{' '}
                                    behind main · {counts.pr} open PR
                                </span>
                                <span>
                                    {shouldPoll
                                        ? 'Refreshing every 2s while a job runs'
                                        : 'Idle'}
                                </span>
                            </div>
                        </div>
                    </div>
                </main>
            </div>

            {sectionDialog && (
                <SectionDialog
                    section={sectionDialog === 'edit' ? activeSection : null}
                    onSaved={() => {
                        // The redirect leaves the hidden view, so follow it
                        setView('all');
                        setSelected([]);
                        setSectionDialog(null);
                    }}
                    onClose={() => setSectionDialog(null)}
                />
            )}

            <Dialog
                open={pushDialog !== null}
                onOpenChange={(open) => !open && setPushDialog(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{dialogTitle}</DialogTitle>
                    </DialogHeader>
                    <Input
                        aria-label="Commit message"
                        placeholder={
                            generateMessage
                                ? 'Claude writes a message from the changes'
                                : 'Commit message...'
                        }
                        value={generateMessage ? '' : commitMessage}
                        disabled={generateMessage}
                        onChange={(e) => setCommitMessage(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                handleConfirmPush();
                            }
                        }}
                        autoFocus
                    />
                    {claudeEnabled && (
                        <label className="flex cursor-pointer items-center gap-2 text-[13px] text-muted-foreground">
                            <Checkbox
                                checked={claudeWritesMessage}
                                onCheckedChange={(checked) =>
                                    setClaudeWritesMessage(checked === true)
                                }
                            />
                            Let Claude write the commit message
                            {pushDialog?.kind === 'all' ||
                            pushDialog?.kind === 'selected'
                                ? ` for each ${noun}`
                                : ''}
                        </label>
                    )}
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setPushDialog(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            onClick={handleConfirmPush}
                            disabled={!canConfirmPush}
                            autoFocus={generateMessage}
                        >
                            {pushDialog?.kind === 'pr' ? 'Create PR' : 'Push'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
