/** 10-R12: precedes arrows between timeline bars, from the end of one to the start of the next. Sizes are CSS pixels. */
export default function TimelineArrows({
    arrows,
    width,
    height,
}: {
    arrows: { from: string; to: string; x1: number; y1: number; x2: number; y2: number }[];
    width: number;
    height: number;
}) {
    if (!arrows.length) return null;

    return (
        <>
            <svg width={width} height={height} className="pointer-events-none absolute left-0 top-0" aria-hidden="true">
                {arrows.map((a) => {
                    // Out to the right, down (or up) to the other row, then in to the bar's start.
                    const bend = a.x1 + 8;
                    return (
                        <g key={`${a.from}-${a.to}`} stroke="var(--muted)" fill="none" strokeWidth="1.5">
                            <path d={`M${a.x1},${a.y1} H${bend} V${a.y2} H${a.x2 - 1}`} />
                            <path d={`M${a.x2 - 6},${a.y2 - 4} L${a.x2 - 1},${a.y2} L${a.x2 - 6},${a.y2 + 4}`} />
                        </g>
                    );
                })}
            </svg>
            {/* Colour and lines are never the only signal: the same links as text. */}
            <ul className="sr-only">
                {arrows.map((a) => (
                    <li key={`${a.from}-${a.to}`}>
                        {a.from} precedes {a.to}
                    </li>
                ))}
            </ul>
        </>
    );
}
