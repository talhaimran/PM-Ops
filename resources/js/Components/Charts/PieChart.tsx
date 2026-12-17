/** A pie of counts for the breakdown widget: palette colours only; the widget lists each slice's label, count and share beside it. */
export default function PieChart({ slices, summary }: { slices: { label: string; count: number; color: string }[]; summary: string }) {
    const total = slices.reduce((n, s) => n + s.count, 0);
    let from = 0;
    const R = 50;
    const arcs = slices.filter((s) => s.count > 0).map((s) => {
        const a0 = (from / total) * 2 * Math.PI;
        from += s.count;
        const a1 = (from / total) * 2 * Math.PI;
        const point = (a: number) => `${60 + R * Math.sin(a)} ${60 - R * Math.cos(a)}`;
        // One slice is the whole circle: an arc from a point to itself draws nothing.
        return { ...s, d: s.count === total ? null : `M60 60 L${point(a0)} A${R} ${R} 0 ${a1 - a0 > Math.PI ? 1 : 0} 1 ${point(a1)} Z` };
    });

    return (
        <svg viewBox="0 0 120 120" role="img" aria-label={summary} className="block h-32 w-32 shrink-0">
            {arcs.map((a) =>
                a.d ? <path key={a.label} d={a.d} fill={a.color} className="stroke-card" strokeWidth="1" /> : <circle key={a.label} cx="60" cy="60" r={R} fill={a.color} />,
            )}
        </svg>
    );
}
