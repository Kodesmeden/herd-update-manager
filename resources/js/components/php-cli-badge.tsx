import { useEffect, useState } from 'react';
import SimpleTooltip from '@/components/ui/simple-tooltip';
import { run as runDiagnostic } from '@/actions/App/Http/Controllers/DiagnosticsController';

type PhpCheck = { ok: boolean; output: string };

/**
 * The PHP version every Composer and artisan run uses.
 *
 * Bypasses the diagnostics cache and checks again when the window regains
 * focus, so switching PHP version in Herd shows up right away.
 */
export default function PhpCliBadge() {
    const [check, setCheck] = useState<PhpCheck | null>(null);

    useEffect(() => {
        let cancelled = false;

        async function load() {
            let result: PhpCheck;

            try {
                const response = await fetch(
                    `${runDiagnostic.url('php')}?refresh=1`,
                );
                result = await response.json();
            } catch {
                result = { ok: false, output: 'Request failed' };
            }

            if (!cancelled) {
                setCheck(result);
            }
        }

        void load();
        window.addEventListener('focus', load);

        return () => {
            cancelled = true;
            window.removeEventListener('focus', load);
        };
    }, []);

    if (!check) {
        return null;
    }

    const version = check.output.match(/\d+\.\d+\.\d+/)?.[0];
    const available = check.ok && version;

    return (
        <SimpleTooltip
            content={
                available
                    ? 'PHP version used for Composer and artisan'
                    : check.output || 'PHP CLI not found'
            }
        >
            <span
                className={`inline-flex h-8 items-center gap-1.5 rounded-lg border px-2.5 font-mono text-xs whitespace-nowrap ${
                    available
                        ? 'border-brand/25 bg-brand/10 text-foreground'
                        : 'border-destructive/30 bg-destructive/10 text-destructive'
                }`}
            >
                PHP CLI
                <span className="font-semibold">
                    {available ? version : 'unavailable'}
                </span>
            </span>
        </SimpleTooltip>
    );
}
