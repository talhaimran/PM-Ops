export const R = 50;

/** Each non-zero slice with its SVG path in a 120x120 box; `d` is null for a slice that is the whole circle (an arc to its own start draws nothing). */
export function slicePaths<T extends { count: number }>(slices: T[]): (T & { d: string | null })[] {
    const total = slices.reduce((n, s) => n + s.count, 0);
    let from = 0;

    return slices.filter((s) => s.count > 0).map((s) => {
        const a0 = (from / total) * 2 * Math.PI;
        from += s.count;
        const a1 = (from / total) * 2 * Math.PI;
        const point = (a: number) => `${+(60 + R * Math.sin(a)).toFixed(2)} ${+(60 - R * Math.cos(a)).toFixed(2)}`;

        return { ...s, d: s.count === total ? null : `M60 60 L${point(a0)} A${R} ${R} 0 ${a1 - a0 > Math.PI ? 1 : 0} 1 ${point(a1)} Z` };
    });
}
