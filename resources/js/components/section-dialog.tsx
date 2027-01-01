import { useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import type { Section } from '@/components/section-tabs';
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
import {
    destroy,
    folders as fetchFolder,
    show,
    store,
    suggestions as fetchSuggestions,
    update,
} from '@/actions/App/Http/Controllers/SectionController';

interface Suggestion {
    path: string;
    site: string;
    type: string;
    repositories: number;
}

interface Project {
    name: string;
    path: string;
    is_repository?: boolean;
    section_id?: number | null;
    used_in?: string | null;
}

interface Folder {
    path: string;
    display_path: string;
    projects: Project[];
}

interface SectionDialogProps {
    /** The section to edit, or null to create one. */
    section: Section | null;
    onSaved: () => void;
    onClose: () => void;
}

/**
 * Creates or edits a section: a name and the project folders it shows.
 */
export default function SectionDialog({
    section,
    onSaved,
    onClose,
}: SectionDialogProps) {
    const form = useForm<{ name: string; paths: string[] }>({
        name: section?.name ?? '',
        paths: [],
    });
    const { setData } = form;
    const [suggestions, setSuggestions] = useState<Suggestion[]>([]);
    const [current, setCurrent] = useState<Project[]>([]);
    const [loadingCurrent, setLoadingCurrent] = useState(section !== null);
    const [folders, setFolders] = useState<Folder[]>([]);
    const [folderPath, setFolderPath] = useState('');
    const [scanning, setScanning] = useState(false);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [confirmingDelete, setConfirmingDelete] = useState(false);
    const sectionId = section?.id;

    useEffect(() => {
        let cancelled = false;

        fetch(fetchSuggestions.url())
            .then((response) => response.json())
            .then((data: { suggestions: Suggestion[] }) => {
                if (!cancelled) {
                    setSuggestions(data.suggestions);
                }
            })
            .catch(() => {
                // Suggestions are a shortcut, typing a path still works
            });

        if (sectionId !== undefined) {
            fetch(show.url(sectionId))
                .then((response) => {
                    if (!response.ok) {
                        throw new Error(`Section returned ${response.status}`);
                    }

                    return response.json();
                })
                .then((data: { projects: Project[] }) => {
                    if (!cancelled) {
                        setCurrent(data.projects);
                        setData(
                            'paths',
                            data.projects.map((project) => project.path),
                        );
                        setLoadingCurrent(false);
                    }
                })
                .catch(() => {
                    // Saving stays disabled, it would empty the section
                    if (!cancelled) {
                        setLoadError('Could not load the section.');
                    }
                });
        }

        return () => {
            cancelled = true;
        };
    }, [sectionId, setData]);

    async function scan(path: string, suggestedName?: string) {
        setScanning(true);
        setLoadError(null);

        try {
            const response = await fetch(fetchFolder.url({ query: { path } }), {
                headers: { Accept: 'application/json' },
            });
            const folder: Folder & { error?: string } = await response.json();

            if (!response.ok) {
                setLoadError(folder.error ?? 'Could not read the folder.');

                return;
            }

            setFolders((prev) => [
                ...prev.filter((item) => item.path !== folder.path),
                folder,
            ]);
            setFolderPath('');

            // Your own projects are the ones with a repository, so a new
            // section starts out with exactly those
            if (section === null) {
                const repositories = folder.projects
                    .filter((project) => project.is_repository)
                    .filter((project) => !project.used_in)
                    .map((project) => project.path);

                setData((data) => ({
                    name: data.name || (suggestedName ?? ''),
                    paths: [...new Set([...data.paths, ...repositories])],
                }));
            }
        } catch {
            setLoadError('Could not read the folder.');
        } finally {
            setScanning(false);
        }
    }

    function toggle(path: string) {
        setData((data) => ({
            ...data,
            paths: data.paths.includes(path)
                ? data.paths.filter((item) => item !== path)
                : [...data.paths, path],
        }));
    }

    function handleSubmit(event: FormEvent) {
        event.preventDefault();

        if (section) {
            form.put(update.url(section.id), { onSuccess: onSaved });
        } else {
            form.post(store.url(), { onSuccess: onSaved });
        }
    }

    const currentPaths = current.map((project) => project.path);
    const groups = [
        ...(current.length > 0
            ? [{ key: 'current', title: 'In this section', projects: current }]
            : []),
        ...folders.map((folder) => ({
            key: folder.path,
            title: folder.display_path,
            projects: folder.projects.filter(
                (project) => !currentPaths.includes(project.path),
            ),
        })),
    ];
    const errors = [
        ...new Set([
            ...(loadError ? [loadError] : []),
            ...Object.values(form.errors),
        ]),
    ];

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {section ? `Edit ${section.name}` : 'New section'}
                    </DialogTitle>
                    <DialogDescription>
                        Choose a folder, then tick the projects to show.
                    </DialogDescription>
                </DialogHeader>

                <div className="flex min-w-0 flex-col gap-4">
                    <form
                        id="section-form"
                        onSubmit={handleSubmit}
                        className="flex flex-col gap-1.5"
                    >
                        <label
                            htmlFor="section-name"
                            className="text-[13px] font-medium"
                        >
                            Name
                        </label>
                        <Input
                            id="section-name"
                            value={form.data.name}
                            maxLength={40}
                            placeholder="Plugins"
                            onChange={(e) => setData('name', e.target.value)}
                        />
                    </form>

                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            void scan(folderPath);
                        }}
                        className="flex flex-col gap-1.5"
                    >
                        <label
                            htmlFor="section-folder"
                            className="text-[13px] font-medium"
                        >
                            Add projects from
                        </label>
                        {suggestions.length > 0 && (
                            <div className="flex max-h-24 flex-wrap gap-1.5 overflow-y-auto">
                                {suggestions.map((suggestion) => (
                                    <Button
                                        key={suggestion.path}
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        className="h-7"
                                        disabled={scanning}
                                        onClick={() =>
                                            scan(
                                                suggestion.path,
                                                suggestion.type,
                                            )
                                        }
                                    >
                                        {suggestion.site} /{' '}
                                        {suggestion.type.toLowerCase()}
                                        {suggestion.repositories > 0 && (
                                            <span className="font-mono text-[11px] text-muted-foreground">
                                                {suggestion.repositories} git
                                            </span>
                                        )}
                                    </Button>
                                ))}
                            </div>
                        )}
                        <div className="flex gap-2">
                            <Input
                                id="section-folder"
                                value={folderPath}
                                placeholder="~/Herd/my-site/wp-content/plugins"
                                className="font-mono text-xs md:text-xs"
                                onChange={(e) => setFolderPath(e.target.value)}
                            />
                            <Button
                                type="submit"
                                variant="outline"
                                disabled={scanning || folderPath.trim() === ''}
                            >
                                {scanning ? 'Reading...' : 'Show projects'}
                            </Button>
                        </div>
                    </form>

                    {groups.length > 0 && (
                        <div className="max-h-72 overflow-y-auto rounded-lg border border-border py-1">
                            {groups.map((group) => (
                                <div key={group.key}>
                                    <div className="truncate px-3 pt-2 pb-1 font-mono text-[11px] text-muted-foreground">
                                        {group.title}
                                    </div>
                                    {group.projects.length === 0 && (
                                        <p className="px-3 py-1.5 text-[13px] text-muted-foreground">
                                            No more projects in this folder.
                                        </p>
                                    )}
                                    {group.projects.map((project) => {
                                        const usedElsewhere =
                                            Boolean(project.used_in) &&
                                            (project.section_id ?? null) !==
                                                (sectionId ?? 0);

                                        return (
                                            <label
                                                key={project.path}
                                                className={`flex items-center gap-2.5 px-3 py-1.5 text-[13px] ${
                                                    usedElsewhere
                                                        ? 'opacity-50'
                                                        : 'cursor-pointer hover:bg-accent'
                                                }`}
                                            >
                                                <Checkbox
                                                    checked={form.data.paths.includes(
                                                        project.path,
                                                    )}
                                                    disabled={usedElsewhere}
                                                    onCheckedChange={() =>
                                                        toggle(project.path)
                                                    }
                                                />
                                                <span className="min-w-0 flex-1 truncate">
                                                    {project.name}
                                                </span>
                                                <span className="shrink-0 text-xs text-muted-foreground">
                                                    {usedElsewhere
                                                        ? `In ${project.used_in}`
                                                        : project.is_repository ===
                                                            false
                                                          ? 'No git repo'
                                                          : ''}
                                                </span>
                                            </label>
                                        );
                                    })}
                                </div>
                            ))}
                        </div>
                    )}

                    {errors.map((error) => (
                        <p
                            key={error}
                            role="alert"
                            className="text-[13px] break-words text-destructive"
                        >
                            {error}
                        </p>
                    ))}

                    {confirmingDelete && (
                        <p className="text-[13px] text-muted-foreground">
                            This only removes the tab. The project folders stay
                            on disk.
                        </p>
                    )}
                </div>

                <DialogFooter>
                    {section && (
                        <Button
                            variant={confirmingDelete ? 'destructive' : 'ghost'}
                            className="sm:mr-auto"
                            disabled={form.processing}
                            onClick={() =>
                                confirmingDelete
                                    ? form.delete(destroy.url(section.id), {
                                          onSuccess: onClose,
                                      })
                                    : setConfirmingDelete(true)
                            }
                        >
                            {confirmingDelete
                                ? 'Confirm delete'
                                : 'Delete section'}
                        </Button>
                    )}
                    <Button variant="outline" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="section-form"
                        disabled={
                            form.processing ||
                            loadingCurrent ||
                            form.data.name.trim() === '' ||
                            form.data.paths.length === 0
                        }
                    >
                        {section
                            ? 'Save'
                            : `Create${form.data.paths.length > 0 ? ` with ${form.data.paths.length}` : ''}`}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
