export type VersionOption = { name: string; status: 'unreleased' | 'released' };

/**
 * 8-R7: toggle chips for an issue's versions. `options` is unreleased then released, never archived; a name the issue
 * already has that isn't in it is an archived version, kept visible (and removable) with a note.
 */
export default function VersionPicker({
    options,
    value,
    onChange,
    disabled = false,
    label,
}: {
    options: VersionOption[];
    value: string[];
    onChange: (next: string[]) => void;
    disabled?: boolean;
    label: string;
}) {
    const archived = value.filter((n) => !options.some((o) => o.name === n));
    const chips = [...options.map((o) => ({ ...o, note: o.status === 'released' ? 'released' : '' })), ...archived.map((name) => ({ name, status: 'released' as const, note: 'archived' }))];

    return (
        <div className="flex flex-wrap gap-1 pt-1.5" role="group" aria-label={label}>
            {chips.length === 0 && <span className="text-muted">None</span>}
            {chips.map((v) => {
                const on = value.includes(v.name);
                return (
                    <button
                        key={v.name}
                        type="button"
                        disabled={disabled}
                        onClick={() => onChange(on ? value.filter((n) => n !== v.name) : [...value, v.name])}
                        className={`inline-flex h-control-h-sm max-w-full items-center truncate rounded-pill border px-2.5 text-xs ${on ? 'border-transparent bg-well text-text' : 'border-dashed border-line-2 text-muted hover:text-text'}`}
                        aria-pressed={on}
                        title={on ? `Remove ${v.name}` : `Add ${v.name}`}
                    >
                        {v.name}
                        {v.note && <span className="ms-1 text-faint">({v.note})</span>}
                    </button>
                );
            })}
        </div>
    );
}
