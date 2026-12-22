import Checkbox from '@/Components/Checkbox';
import InputError from '@/Components/InputError';
import { type FieldChoice, columnsKey, fieldChoices, MAX_COLUMNS, parseSaved } from '@/fieldColumns';
import type { PageProps } from '@/types';
import { Popover, PopoverButton, PopoverPanel } from '@headlessui/react';
import { usePage } from '@inertiajs/react';
import { Columns3 } from 'lucide-react';
import { useEffect, useState } from 'react';

const read = (page: string) => {
    try {
        return localStorage.getItem(columnsKey(page));
    } catch {
        return null; // storage blocked: columns just aren't remembered
    }
};

/**
 * 11-R15: "Columns" adds up to 8 custom field columns to a list. The choice is the URL's (`columns=a,b`, so links and the CSV
 * export carry it) and is remembered per `page` in localStorage: a visit without `columns` restores it.
 */
export default function ColumnPicker({ page, columns, onChange }: { page: string; columns: FieldChoice[]; onChange: (keys: string[]) => void }) {
    const { field_defs, errors } = usePage<PageProps>().props;
    const choices = fieldChoices(field_defs);
    const chosen = columns.map((c) => c.key);
    // The refusal is flashed once and a background reload drops it; keep it until the person changes the columns.
    const [error, setError] = useState<string | undefined>(errors?.columns);
    useEffect(() => { if (errors?.columns) setError(errors.columns); }, [errors?.columns]);

    useEffect(() => {
        // A visit that came back with errors keeps them: a restoring visit would drop them (they are flashed once).
        if (chosen.length > 0 || new URLSearchParams(window.location.search).has('columns') || Object.keys(errors ?? {}).length > 0) return;
        const saved = parseSaved(read(page), choices.map((c) => c.key));
        if (saved.length > 0) onChange(saved);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    if (choices.length === 0) return null;
    const toggle = (key: string) => {
        setError(undefined);
        const next = chosen.includes(key) ? chosen.filter((k) => k !== key) : [...chosen, key];
        try {
            localStorage.setItem(columnsKey(page), JSON.stringify(next));
        } catch {
            /* not remembered */
        }
        onChange(next);
    };

    return (
        <Popover className="relative">
            <PopoverButton className="inline-flex h-control-h-sm items-center gap-1.5 whitespace-nowrap rounded-ctl border border-line-2 bg-card px-2.5 text-sm font-semibold text-text hover:bg-card-2">
                <Columns3 className="h-4 w-4" aria-hidden="true" />
                Columns{chosen.length > 0 && ` (${chosen.length})`}
            </PopoverButton>
            <PopoverPanel anchor="bottom end" className="z-30 max-h-80 w-64 max-w-[calc(100vw-2rem)] overflow-auto rounded-ctl border border-line bg-card py-1 shadow-pop [--anchor-gap:4px]">
                <p className="px-3 py-1.5 text-xs text-muted">Show up to {MAX_COLUMNS} custom fields as columns.</p>
                {choices.map((c) => (
                    <label key={c.key} className="flex cursor-pointer items-center gap-2 px-3 py-1.5 hover:bg-card-2">
                        <Checkbox checked={chosen.includes(c.key)} disabled={!chosen.includes(c.key) && chosen.length >= MAX_COLUMNS} onChange={() => toggle(c.key)} />
                        <span className="truncate">{c.name}</span>
                    </label>
                ))}
                <InputError className="px-3 py-1.5" message={error} />
            </PopoverPanel>
        </Popover>
    );
}
