import SavedFilters from '@/Components/SavedFilters';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import { activeFields, addable, chipValue, def, type Estimate, type FieldDef, type Filter, type FilterOptions, type FilterValue, presetRanges, type Range, type SavedFilterItem, withField } from '@/filters';
import { Listbox, ListboxButton, ListboxOption, ListboxOptions, Menu, MenuButton, MenuItem, MenuItems, Popover, PopoverButton, PopoverPanel } from '@headlessui/react';
import { Check, Plus, Search, X } from 'lucide-react';
import { FormEvent, useEffect, useRef, useState } from 'react';

const panel = 'z-30 rounded-ctl border border-line bg-card shadow-pop [--anchor-gap:4px]';
const valueButton = 'flex h-full min-w-0 max-w-48 items-center border-s border-line px-2 hover:bg-well sm:max-w-64';

/** What a field's inputs hold as text, and what they send back. */
const forms = {
    date: {
        inputs: [{ name: 'from', label: 'From' }, { name: 'to', label: 'To' }],
        hint: 'YYYY-MM-DD, today or -7d',
        read: (v: Range) => ({ from: v.from ?? '', to: v.to ?? '' }),
        parse: (t: Record<string, string>): Range => Object.fromEntries(Object.entries(t).map(([k, v]) => [k, v.trim()]).filter(([, v]) => v)),
    },
    estimate: {
        inputs: [{ name: 'min', label: 'At least' }, { name: 'max', label: 'At most' }],
        hint: 'Story points',
        read: (v: Estimate) => ({ min: v.min?.toString() ?? '', max: v.max?.toString() ?? '' }),
        parse: (t: Record<string, string>): Estimate => Object.fromEntries(Object.entries(t).filter(([, v]) => v.trim() !== '' && !isNaN(Number(v))).map(([k, v]) => [k, Number(v)])),
    },
    keys: {
        inputs: [{ name: 'keys', label: 'Issue keys' }],
        hint: 'Like WEB-12, separated by commas',
        read: (v: string[]) => ({ keys: v.join(', ') }),
        parse: (t: Record<string, string>) => t.keys.split(/[\s,]+/).filter(Boolean),
    },
} as const;

/** A pending chip opens its menu as soon as it appears, so choosing a field leads straight to its value. */
function useOpenOnce(ref: React.RefObject<HTMLButtonElement | null>, open: boolean) {
    useEffect(() => {
        if (!open) return;
        const t = setTimeout(() => ref.current?.click(), 50);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
}

function ListValue({ d, value, options, text, open, onSet }: { d: FieldDef; value: string[]; options: FilterOptions; text: string; open: boolean; onSet: (v: FilterValue) => void }) {
    const button = useRef<HTMLButtonElement>(null);
    useOpenOnce(button, open);
    const choices = d.choices!(options);
    return (
        <Listbox multiple value={value} onChange={onSet}>
            <ListboxButton ref={button} aria-label={`${d.label}: ${text}`} className={valueButton}>
                <span className="truncate">{text}</span>
            </ListboxButton>
            <ListboxOptions anchor="bottom start" className={`${panel} max-h-72 min-w-48 overflow-auto py-1`}>
                {choices.length === 0 && <p className="px-3 py-2 text-muted">Nothing to choose from.</p>}
                {choices.map((c) => (
                    <ListboxOption key={c.value} value={c.value} className="group flex cursor-pointer items-center gap-2 px-3 py-1.5 data-[focus]:bg-card-2">
                        <Check className="h-4 w-4 shrink-0 opacity-0 group-data-[selected]:opacity-100" aria-hidden="true" />
                        <span className="truncate">{c.label}</span>
                    </ListboxOption>
                ))}
            </ListboxOptions>
        </Listbox>
    );
}

function BoolValue({ d, value, text, open, onSet }: { d: FieldDef; value: boolean | undefined; text: string; open: boolean; onSet: (v: FilterValue) => void }) {
    const button = useRef<HTMLButtonElement>(null);
    useOpenOnce(button, open);
    return (
        <Listbox value={value === undefined ? '' : value ? 'yes' : 'no'} onChange={(v) => onSet(v === 'yes')}>
            <ListboxButton ref={button} aria-label={`${d.label}: ${text}`} className={valueButton}>
                {text}
            </ListboxButton>
            <ListboxOptions anchor="bottom start" className={`${panel} min-w-32 py-1`}>
                {(['yes', 'no'] as const).map((v) => (
                    <ListboxOption key={v} value={v} className="group flex cursor-pointer items-center gap-2 px-3 py-1.5 data-[focus]:bg-card-2">
                        <Check className="h-4 w-4 shrink-0 opacity-0 group-data-[selected]:opacity-100" aria-hidden="true" />
                        {v === 'yes' ? 'Yes' : 'No'}
                    </ListboxOption>
                ))}
            </ListboxOptions>
        </Listbox>
    );
}

/** Dates, estimates and issue keys: a small form in a popover. */
function FormValue({ d, value, text, open, onSet }: { d: FieldDef; value: FilterValue | undefined; text: string; open: boolean; onSet: (v: FilterValue) => void }) {
    const button = useRef<HTMLButtonElement>(null);
    useOpenOnce(button, open);
    const kind = forms[d.kind as 'date' | 'estimate' | 'keys'];
    const [draft, setDraft] = useState<Record<string, string>>(() => (kind.read as (v: unknown) => Record<string, string>)(value ?? (d.kind === 'keys' ? [] : {})));
    // A preset or another visit changed the value: the inputs show it.
    const shown = JSON.stringify(value);
    useEffect(() => setDraft((kind.read as (v: unknown) => Record<string, string>)(value ?? (d.kind === 'keys' ? [] : {}))), [shown]);
    const submit = (e: FormEvent, close: () => void) => {
        e.preventDefault();
        onSet(kind.parse(draft) as FilterValue);
        close();
    };
    return (
        <Popover className="flex">
            <PopoverButton ref={button} aria-label={`${d.label}: ${text}`} className={valueButton}>
                <span className="truncate">{text}</span>
            </PopoverButton>
            <PopoverPanel anchor="bottom start" className={`${panel} w-72 max-w-[calc(100vw-2rem)] p-3`}>
                {({ close }) => (
                    <form onSubmit={(e) => submit(e, close)} className="space-y-3">
                        {d.kind === 'date' && (
                            <div className="flex flex-wrap gap-1.5">
                                {presetRanges.map((p) => (
                                    <button
                                        key={p.label}
                                        type="button"
                                        className="h-control-h-sm rounded-ctl border border-line px-2.5 text-sm hover:bg-card-2"
                                        onClick={() => {
                                            onSet(p.value);
                                            close();
                                        }}
                                    >
                                        {p.label}
                                    </button>
                                ))}
                            </div>
                        )}
                        <div className="flex gap-2">
                            {kind.inputs.map((input) => (
                                <label key={input.name} className="min-w-0 flex-1 text-xs text-muted">
                                    {input.label}
                                    <TextInput
                                        className="mt-1 w-full !h-control-h-sm"
                                        value={draft[input.name] ?? ''}
                                        inputMode={d.kind === 'estimate' ? 'decimal' : undefined}
                                        onChange={(e) => setDraft({ ...draft, [input.name]: e.target.value })}
                                    />
                                </label>
                            ))}
                        </div>
                        <p className="text-xs text-muted">{kind.hint}</p>
                        <SecondaryButton type="submit" className="w-full">
                            Apply
                        </SecondaryButton>
                    </form>
                )}
            </PopoverPanel>
        </Popover>
    );
}

function Chip({ d, value, options, open, onSet, onRemove }: { d: FieldDef; value: FilterValue | undefined; options: FilterOptions; open: boolean; onSet: (v: FilterValue) => void; onRemove: () => void }) {
    const text = value === undefined ? 'Choose…' : chipValue(d, value, options);
    return (
        <span className="inline-flex h-control-h-sm max-w-full items-stretch overflow-hidden rounded-sm border border-line-2 bg-card text-sm font-semibold">
            <span className="flex shrink-0 items-center pe-2 ps-2.5 text-muted">{d.label}</span>
            {d.kind === 'list' && <ListValue d={d} value={(value as string[]) ?? []} options={options} text={text} open={open} onSet={onSet} />}
            {d.kind === 'bool' && <BoolValue d={d} value={value as boolean | undefined} text={text} open={open} onSet={onSet} />}
            {(d.kind === 'date' || d.kind === 'estimate' || d.kind === 'keys') && <FormValue d={d} value={value} text={text} open={open} onSet={onSet} />}
            <button
                type="button"
                aria-label={`Remove ${d.label} filter`}
                className="flex w-7 shrink-0 items-center justify-center border-s border-line text-muted hover:bg-well hover:text-text"
                onClick={onRemove}
            >
                <X className="h-3.5 w-3.5" aria-hidden="true" />
            </button>
        </span>
    );
}

/**
 * The one filter bar (4-R10): a search box, a chip per filter (several values in a chip are OR, chips are AND), Add filter and Clear.
 * `filter` is what the server normalized from the URL; `onChange` gets the whole next filter and the page visits the URL with it.
 * `count` is announced politely after each change. `actions` sits on the right (Export). `saved` adds the Saved filters menu and Save view.
 */
export default function FilterBar({
    filter,
    options,
    onChange,
    onClear,
    count,
    actions,
    saved,
}: {
    filter: Filter;
    options: FilterOptions;
    onChange: (next: Filter) => void;
    onClear: () => void;
    count?: number;
    actions?: React.ReactNode;
    saved?: { items: SavedFilterItem[]; saveTo: string[] };
}) {
    const [search, setSearch] = useState((filter.q as string | undefined) ?? '');
    // The latest filter, so a debounced search never sends an older one.
    const latest = useRef(filter);
    latest.current = filter;
    const [pending, setPending] = useState<string[]>([]);
    const active = activeFields(filter);
    const pendingNow = pending.filter((name) => !active.includes(name));

    // The layout's search box changes q too.
    useEffect(() => setSearch((s) => (s.trim() === ((filter.q as string | undefined) ?? '') ? s : ((filter.q as string | undefined) ?? ''))), [filter.q]);
    useEffect(() => {
        if (search.trim() === ((latest.current.q as string | undefined) ?? '')) return;
        const t = setTimeout(() => onChange(withField(latest.current, 'q', search.trim())), 300);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const choose = addable(filter, options).filter((d) => !pending.includes(d.name));

    return (
        <div className="flex flex-wrap items-center gap-2">
            <div className="relative w-full sm:w-52">
                <Search className="pointer-events-none absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                <TextInput type="search" aria-label="Filter issues by text" placeholder="Filter issues" className="w-full !h-control-h ps-9" value={search} onChange={(e) => setSearch(e.target.value)} />
            </div>
            {/* Task 5: the plain-English search box goes here, hidden without an AI provider. */}
            {[...active, ...pendingNow].map((name) => {
                const d = def(name)!;
                return (
                    <Chip
                        key={name}
                        d={d}
                        value={filter[name]}
                        options={options}
                        open={pendingNow.includes(name)}
                        onSet={(v) => {
                            setPending((p) => p.filter((n) => n !== name));
                            onChange(withField(filter, name, v));
                        }}
                        onRemove={() => {
                            setPending((p) => p.filter((n) => n !== name));
                            if (active.includes(name)) onChange(withField(filter, name, undefined));
                        }}
                    />
                );
            })}
            {choose.length > 0 && (
                <Menu>
                    <MenuButton className="inline-flex h-control-h-sm items-center gap-1.5 rounded-ctl px-2.5 text-sm font-semibold text-muted hover:bg-card-2 hover:text-text">
                        <Plus className="h-4 w-4" aria-hidden="true" />
                        Add filter
                    </MenuButton>
                    <MenuItems anchor="bottom start" className={`${panel} max-h-72 min-w-48 overflow-auto py-1`}>
                        {choose.map((d) => (
                            <MenuItem key={d.name}>
                                <button type="button" className="block w-full px-3 py-1.5 text-start data-[focus]:bg-card-2" onClick={() => setPending((p) => [...p, d.name])}>
                                    {d.label}
                                </button>
                            </MenuItem>
                        ))}
                    </MenuItems>
                </Menu>
            )}
            <span className="ms-auto flex flex-wrap items-center justify-end gap-2">
                {(active.length > 0 || search.trim() !== '') && (
                    <button
                        type="button"
                        className="h-control-h-sm whitespace-nowrap rounded-ctl px-2.5 text-sm font-semibold text-muted hover:bg-card-2 hover:text-text"
                        onClick={() => {
                            setSearch('');
                            setPending([]);
                            onClear();
                        }}
                    >
                        Clear
                    </button>
                )}
                {saved && (
                    <SavedFilters
                        filter={filter}
                        items={saved.items}
                        saveTo={saved.saveTo}
                        // A shared filter picked where the Project field exists (Search) shows its project as a chip.
                        onApply={(item) => onChange({ ...item.filter, ...(item.project && options.projects.length > 0 ? { project: [item.project] } : {}) })}
                    />
                )}
                {actions}
            </span>
            <p role="status" aria-live="polite" className="sr-only">
                {count === undefined ? '' : `${count} ${count === 1 ? 'issue' : 'issues'}`}
            </p>
        </div>
    );
}
