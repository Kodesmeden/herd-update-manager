import { Link } from '@inertiajs/react';
import { LoaderCircle, Pencil, Plus } from 'lucide-react';
import SimpleTooltip from '@/components/ui/simple-tooltip';
import { index } from '@/actions/App/Http/Controllers/InstallationController';

export interface Section {
    id: number;
    name: string;
}

interface SectionTabsProps {
    sections: Section[];
    activeSectionId: number | null;
    /** Sections with work in progress, where null is the Laravel sites. */
    busySectionIds: (number | null)[];
    onCreate: () => void;
    onEdit: () => void;
}

/**
 * The Laravel sites first, then every section the user made.
 */
export default function SectionTabs({
    sections,
    activeSectionId,
    busySectionIds,
    onCreate,
    onEdit,
}: SectionTabsProps) {
    const tabs: { id: number | null; name: string }[] = [
        { id: null, name: 'Laravel sites' },
        ...sections,
    ];

    return (
        <nav
            aria-label="Sections"
            className="flex h-11 items-stretch gap-1 border-b border-border bg-card px-5"
        >
            {tabs.map((tab) => {
                const active = tab.id === activeSectionId;

                return (
                    <div
                        key={tab.id ?? 'sites'}
                        className={`flex items-center border-b-2 ${active ? 'border-brand' : 'border-transparent'}`}
                    >
                        <Link
                            href={index.url(
                                tab.id === null
                                    ? undefined
                                    : { query: { section: tab.id } },
                            )}
                            preserveState
                            aria-current={active ? 'page' : undefined}
                            className={`flex h-full items-center gap-1.5 px-2.5 text-[13px] whitespace-nowrap transition-colors ${
                                active
                                    ? 'font-semibold text-foreground'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            {tab.name}
                            {busySectionIds.includes(tab.id) && (
                                <LoaderCircle
                                    aria-label="Working"
                                    className="h-3 w-3 animate-spin text-brand"
                                />
                            )}
                        </Link>
                        {active && tab.id !== null && (
                            <SimpleTooltip content="Edit section">
                                <button
                                    onClick={onEdit}
                                    aria-label={`Edit ${tab.name}`}
                                    className="mr-1 inline-flex size-6 cursor-pointer items-center justify-center rounded text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
                                >
                                    <Pencil className="h-3 w-3" />
                                </button>
                            </SimpleTooltip>
                        )}
                    </div>
                );
            })}

            <button
                onClick={onCreate}
                className="my-auto ml-1 inline-flex h-7 cursor-pointer items-center gap-1.5 rounded-md px-2 text-[13px] text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
            >
                <Plus className="h-3.5 w-3.5" />
                New section
            </button>
        </nav>
    );
}
