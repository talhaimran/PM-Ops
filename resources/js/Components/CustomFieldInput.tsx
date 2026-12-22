import InputError from '@/Components/InputError';
import { inlineField, selectClass } from '@/Components/IssueFormModal';
import TextInput from '@/Components/TextInput';
import { linkable, numberProblem } from '@/customFields';
import type { FieldDef } from '@/types';
import { ExternalLink } from 'lucide-react';
import { useState } from 'react';

type Member = { name: string; email: string };

/**
 * One input per field kind (spec 7.6, 11-R20), for the create form, the issue page and the bulk bar. A value is what the API takes:
 * option names, a person's email, true, text, a date as YYYY-MM-DD; '' / null / [] are empty. Text-like kinds keep their own draft
 *: `onChange` fires as the value changes, `onCommit` when it is final
 * (a choice, a blur). A number the server would refuse is shown and never committed (the server stays the authority).
 */
export default function CustomFieldInput({
    def,
    value,
    members,
    onChange,
    onCommit,
    disabled = false,
    required = false,
    inline = false,
    id,
}: {
    def: FieldDef;
    value: unknown;
    members: Member[];
    onChange?: (value: unknown) => void;
    onCommit?: (value: unknown) => void;
    disabled?: boolean;
    /** The create form marks a field required on create (11-R11). */
    required?: boolean;
    /** The issue page's in-place look (borderless until hovered). */
    inline?: boolean;
    id: string;
}) {
    const [problem, setProblem] = useState<string | null>(null);
    const both = (v: unknown) => {
        onChange?.(v);
        onCommit?.(v);
    };
    const box = inline ? inlineField : `${selectClass} w-full`;
    const common = { id, disabled, required, 'aria-label': def.name };
    const text = typeof value === 'string' ? value : value === null || value === undefined ? '' : String(value);

    switch (def.type) {
        case 'select':
            return (
                <select {...common} className={box} value={text} onChange={(e) => both(e.target.value === '' ? null : e.target.value)}>
                    <option value="">None</option>
                    {def.options.map((o) => (
                        <option key={o}>{o}</option>
                    ))}
                </select>
            );
        case 'multi_select': {
            const chosen = Array.isArray(value) ? (value as string[]) : [];
            return (
                <div id={id} role="group" aria-label={def.name} className="flex flex-wrap gap-1 pt-1.5">
                    {def.options.map((o) => {
                        const on = chosen.includes(o);
                        return (
                            <button
                                key={o}
                                type="button"
                                disabled={disabled}
                                aria-pressed={on}
                                onClick={() => both(on ? chosen.filter((c) => c !== o) : def.options.filter((x) => x === o || chosen.includes(x)))}
                                className={`inline-flex h-control-h-sm max-w-full items-center truncate rounded-pill border px-2.5 text-xs ${on ? 'border-transparent bg-well text-text' : 'border-dashed border-line-2 text-muted hover:text-text'}`}
                            >
                                {o}
                            </button>
                        );
                    })}
                </div>
            );
        }
        case 'user': {
            const email = typeof value === 'object' && value !== null ? ((value as { email?: string }).email ?? '') : text;
            return (
                <select {...common} className={box} value={email} onChange={(e) => both(e.target.value === '' ? null : e.target.value)}>
                    <option value="">Nobody</option>
                    {members.map((m) => (
                        <option key={m.email} value={m.email}>
                            {m.name}
                        </option>
                    ))}
                </select>
            );
        }
        case 'checkbox':
            return (
                <span className="flex min-h-control-h items-center">
                    <input {...common} type="checkbox" className="h-4 w-4 rounded-xs border-line-2 bg-card text-primary focus:ring-0 focus:ring-offset-0" checked={value === true} onChange={(e) => both(e.target.checked ? true : null)} />
                </span>
            );
        case 'long_text':
            return <textarea {...common} rows={4} className={`${selectClass} w-full font-mono`} defaultValue={text} onChange={(e) => onChange?.(e.target.value === '' ? null : e.target.value)} />;
        case 'number':
            return (
                <div>
                    <TextInput
                        {...common}
                        inputMode="decimal"
                        className={inline ? `${inlineField} py-1.5` : 'block w-full'}
                        defaultValue={text}
                        aria-invalid={problem ? true : undefined}
                        onChange={(e) => {
                            setProblem(numberProblem(def.name, e.target.value));
                            // The form checks numberProblem again before it sends; the server has the last word.
                            onChange?.(e.target.value.trim() === '' ? null : e.target.value.trim());
                        }}
                        onBlur={(e) => {
                            const v = e.target.value.trim();
                            if (!numberProblem(def.name, v)) onCommit?.(v === '' ? null : v);
                        }}
                    />
                    <InputError className="mt-1" message={problem ?? undefined} />
                </div>
            );
        default: {
            const input = (
                <TextInput
                    {...common}
                    type={def.type === 'date' ? 'date' : 'text'}
                    inputMode={def.type === 'url' ? 'url' : undefined}
                    className={inline ? `${inlineField} py-1.5` : 'block w-full'}
                    maxLength={def.type === 'url' ? 2048 : def.type === 'short_text' ? 255 : undefined}
                    defaultValue={text}
                    onChange={(e) => onChange?.(e.target.value === '' ? null : e.target.value)}
                    onBlur={(e) => onCommit?.(e.target.value === '' ? null : e.target.value)}
                />
            );
            return linkable(def, text) ? (
                <div className="flex items-center gap-2">
                    <div className="min-w-0 flex-1">{input}</div>
                    <a href={text} target="_blank" rel="noopener noreferrer" aria-label={`Open ${def.name} in a new tab`} className="flex h-8 w-8 shrink-0 items-center justify-center rounded-ctl text-muted hover:bg-card-2">
                        <ExternalLink className="h-4 w-4" aria-hidden="true" />
                    </a>
                </div>
            ) : (
                input
            );
        }
    }
}
