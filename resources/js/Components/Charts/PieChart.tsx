import { R, slicePaths } from './pie';

/** A pie of counts for the breakdown widget: palette colours only; the widget lists each slice's label, count and share beside it. */
export default function PieChart({ slices, summary }: { slices: { label: string; count: number; color: string }[]; summary: string }) {
    return (
        <svg viewBox="0 0 120 120" role="img" aria-label={summary} className="block h-32 w-32 shrink-0">
            {slicePaths(slices).map((a) =>
                a.d ? <path key={a.label} d={a.d} fill={a.color} className="stroke-card" strokeWidth="1" /> : <circle key={a.label} cx="60" cy="60" r={R} fill={a.color} />,
            )}
        </svg>
    );
}
