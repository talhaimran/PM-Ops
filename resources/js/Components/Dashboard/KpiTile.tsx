/** Design system KPI tile: a label, one number with its unit, and a line of context. */
export default function KpiTile({ label, value, note }: { label: string; value: string; note?: string }) {
    return (
        <div className="rounded-tile bg-tile-sky px-4 py-3 text-on-tile">
            <p className="text-sm">{label}</p>
            <p className="text-heading-4xl">{value}</p>
            {note && <p className="text-sm">{note}</p>}
        </div>
    );
}
