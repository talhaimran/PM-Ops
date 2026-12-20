import CustomFieldInput from '@/Components/CustomFieldInput';
import InputError from '@/Components/InputError';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { displayValue, isEmpty, splitByValue } from '@/customFields';
import type { FieldDef, Issue } from '@/types';
import { Fragment, ReactNode, useState } from 'react';

/**
 * The issue's custom fields in the Details list (spec 5.1, 11-R20): the type's fields with a value in type order, the empty
 * ones behind "Show N more fields". The drawer (`full` off) shows only the filled ones. Every edit is one `custom_fields` key
 * saved through the page's own save, so Undo, version conflicts and refusals work as for the built-in fields.
 */
export default function CustomFields({
    issue,
    defs,
    members,
    full,
    canEdit,
    row,
    errors,
    save,
    settled,
    proseClass,
}: {
    issue: Issue;
    defs: FieldDef[];
    members: { name: string; email: string }[];
    full: boolean;
    canEdit: boolean;
    /** IssueView's label/value row. */
    row: (label: string, children: ReactNode, error?: string) => ReactNode;
    errors: Record<string, string>;
    save: (data: Record<string, unknown>, onSuccess?: () => void, version?: number) => void;
    /** Bumps when a conflict settles, remounting the blur-saved inputs. */
    settled: number;
    proseClass: string;
}) {
    const [more, setMore] = useState(false);
    // A long text opens an editor with its own Save, at the version it read (as the description does).
    const [editing, setEditing] = useState<{ key: string; text: string; version: number } | null>(null);
    const values = issue.custom_fields ?? {};
    const { filled, empty } = splitByValue(defs, values);
    const shown = full && more ? defs : filled;
    const send = (key: string, value: unknown) => save({ custom_fields: { [key]: value } });

    const one = (def: FieldDef) => {
        const value = values[def.key];
        const error = errors[`custom_fields.${def.key}`];
        if (def.type === 'long_text') {
            const html = issue.custom_fields_html?.[def.key];
            return row(
                def.name,
                editing?.key === def.key ? (
                    <div className="space-y-2">
                        <CustomFieldInput def={def} value={editing.text} members={members} id={`cf-${def.key}`} onChange={(v) => setEditing({ ...editing, text: (v as string | null) ?? '' })} />
                        <div className="flex gap-2">
                            <PrimaryButton onClick={() => save({ custom_fields: { [def.key]: editing.text || null } }, () => setEditing(null), editing.version)}>Save</PrimaryButton>
                            <SecondaryButton onClick={() => setEditing(null)}>Cancel</SecondaryButton>
                        </div>
                    </div>
                ) : (
                    <button
                        type="button"
                        disabled={!canEdit}
                        aria-label={`Edit ${def.name}`}
                        onClick={() => setEditing({ key: def.key, text: typeof value === 'string' ? value : '', version: issue.version })}
                        className="block min-h-8 w-full rounded-ctl px-2 py-1 text-start enabled:hover:bg-card-2"
                    >
                        {html ? <span className={`block ${proseClass}`} dangerouslySetInnerHTML={{ __html: html }} /> : <span className="text-muted">{canEdit ? 'Add…' : 'None'}</span>}
                    </button>
                ),
                error,
            );
        }
        // Read-only people see the value as text; editors get the input (a checkbox carries its own label).
        return row(
            def.name,
            canEdit ? (
                <CustomFieldInput key={`${settled}-${JSON.stringify(value ?? null)}`} def={def} value={value} members={members} id={`cf-${def.key}`} onCommit={(v) => !sameValue(v, value) && send(def.key, v)} error={error} />
            ) : (
                <span className="block pt-2 text-text">{displayValue(def, value) || <span className="text-muted">None</span>}</span>
            ),
            canEdit ? undefined : error,
        );
    };

    if (defs.length === 0) return null;
    return (
        <>
            {shown.map((def) => (
                <Fragment key={def.key}>{one(def)}</Fragment>
            ))}
            {full && empty.length > 0 && (
                <div className="py-1">
                    <button type="button" aria-expanded={more} onClick={() => setMore(!more)} className="rounded-ctl px-1 text-sm text-primary hover:underline">
                        {more ? 'Hide empty fields' : `Show ${empty.length} more ${empty.length === 1 ? 'field' : 'fields'}`}
                    </button>
                </div>
            )}
            <InputError message={errors.custom_fields} />
        </>
    );
}

/** A value as the page holds it (a person as {name, email}) against what the input sent (an email). */
const sameValue = (sent: unknown, held: unknown) => {
    const was = typeof held === 'object' && held !== null && !Array.isArray(held) ? (held as { email?: string }).email : held;
    const norm = (v: unknown) => (Array.isArray(v) ? JSON.stringify(v) : String(v));
    return isEmpty(sent) ? isEmpty(was) : !isEmpty(was) && norm(sent) === norm(was);
};
