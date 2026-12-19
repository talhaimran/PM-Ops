/** "member → admin", or "name: Acme → Acme Co" for before/after changes. */
export function detail(m: Record<string, unknown> | null): string | null {
    if (!m) return null;
    if (m.from && m.to) return `${m.from} → ${m.to}`;
    // 10-R10: project.planning_changed for one column's WIP limit.
    if (m.wip_limit) {
        const w = m.wip_limit as { column: string; from: number | null; to: number | null };
        return `${w.column} WIP limit: ${w.from ?? 'none'} → ${w.to ?? 'none'}`;
    }
    if (typeof m.before === 'string' && typeof m.after === 'string') return `${m.before} → ${m.after}`;
    if (m.before && m.after) {
        const before = m.before as Record<string, unknown>;
        const after = m.after as Record<string, unknown>;
        // Step 11: a type's fields and a field's options are lists.
        const shown = (v: unknown) => (Array.isArray(v) ? v.join(', ') || 'none' : String(v));
        const parts = Object.keys(after).map((k) => `${k.replaceAll('_', ' ')}: ${shown(before[k])} → ${shown(after[k])}`);
        // A version's description is never logged, only that it changed.
        if (m.description_changed) parts.push('description changed');
        return parts.join('; ') || null;
    }
    // 11-R19: a type's description template is never logged, only that it changed.
    if (m.template_changed) return 'description template changed';
    // Staff and system actions from Platform management carry a reason (3-R18).
    if (typeof m.reason === 'string') return m.reason;
    return null;
}
