import IssueTypeIcon from '@/Components/IssueTypeIcon';
import { IssueLink } from '@/types';
import { Combobox, ComboboxInput, ComboboxOption, ComboboxOptions } from '@headlessui/react';
import { X } from 'lucide-react';
import { useEffect, useState } from 'react';

type Option = { key: string; title: string; type: string };

/**
 * 9-R6: the parent of an issue, picked from what the server offers (IssueTreeService::parentOptions: visible issues one level up,
 * same project below level 2). Typing searches by key or title; picking saves through `onChange`, the clear button sends null.
 */
export default function ParentPicker({
    issueKey,
    value,
    disabled = false,
    clearable = true,
    className,
    onChange,
}: {
    issueKey: string;
    value: IssueLink | null;
    disabled?: boolean;
    /** False for a Sub-task, which always needs a parent. */
    clearable?: boolean;
    className: string;
    onChange: (key: string | null) => void;
}) {
    const [query, setQuery] = useState('');
    const [options, setOptions] = useState<Option[] | null>(null);
    const [open, setOpen] = useState(false);
    const [failed, setFailed] = useState(false);

    // Loaded when the list opens and on each pause in typing; a slower, older answer never replaces a newer one.
    useEffect(() => {
        if (!open) return;
        let current = true;
        const timer = setTimeout(async () => {
            try {
                const response = await fetch(`${route('issues.parent-options', issueKey)}?q=${encodeURIComponent(query)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!response.ok) throw new Error('load failed');
                const body = (await response.json()) as { data: Option[] };
                if (current) {
                    setFailed(false);
                    setOptions(body.data);
                }
            } catch {
                if (current) setFailed(true);
            }
        }, query === '' ? 0 : 200);
        return () => {
            current = false;
            clearTimeout(timer);
        };
    }, [open, query, issueKey]);

    return (
        <div className="relative flex items-center gap-1">
            <Combobox<Option | null>
                value={value && { key: value.key, title: value.title, type: value.type ?? '' }}
                by="key"
                disabled={disabled}
                onChange={(picked) => picked && picked.key !== value?.key && onChange(picked.key)}
                onClose={() => {
                    setQuery('');
                    setOpen(false);
                }}
            >
                <ComboboxInput
                    aria-label="Parent"
                    className={className}
                    placeholder={value ? undefined : 'None. Search by key or title'}
                    displayValue={(o: Option | null) => (o ? `${o.key} ${o.title}` : '')}
                    onFocus={() => setOpen(true)}
                    onChange={(e) => {
                        setOpen(true);
                        setQuery(e.target.value);
                    }}
                    autoComplete="off"
                />
                <ComboboxOptions anchor="bottom start" className="z-30 mt-1 max-h-60 w-[var(--input-width)] overflow-auto rounded-ctl border border-line bg-card py-1 shadow-pop [--anchor-gap:4px]">
                    {failed && <p className="px-3 py-2 text-sm text-muted">Could not load. Try again.</p>}
                    {!failed && options?.length === 0 && (
                        <p className="px-3 py-2 text-sm text-muted">{query.trim() === '' ? 'No issue can be the parent.' : 'No match. Type a key like WEB-2 or part of a title.'}</p>
                    )}
                    {!failed && options?.map((o) => (
                        <ComboboxOption key={o.key} value={o} className="flex cursor-pointer items-center gap-2 px-3 py-1.5 text-sm data-[focus]:bg-card-2">
                            <IssueTypeIcon type={o.type} />
                            <span className="shrink-0 font-medium">{o.key}</span>
                            <span className="truncate">{o.title}</span>
                        </ComboboxOption>
                    ))}
                </ComboboxOptions>
            </Combobox>
            {value && !disabled && clearable && (
                <button type="button" aria-label={`Remove parent ${value.key}`} onClick={() => onChange(null)} className="flex h-8 w-8 shrink-0 items-center justify-center rounded-ctl text-muted hover:bg-card-2 hover:text-text">
                    <X className="h-4 w-4" aria-hidden="true" />
                </button>
            )}
        </div>
    );
}
