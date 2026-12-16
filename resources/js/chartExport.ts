// 10-R16: image export is client side. The chart's SVG is serialised with its token colours resolved (an SVG drawn as an
// image can't see the page's CSS variables), drawn onto a canvas and saved as a PNG. No server route.

/** `pmops-WEB-burndown-2026-12-16.png` */
export function exportName(project: string, report: string, ext: 'png' | 'svg', date = new Date()): string {
    return `pmops-${project}-${report}-${date.toISOString().slice(0, 10)}.${ext}`;
}

/** The standalone SVG document: namespace, size, and a solid background so a PNG isn't transparent. */
export function svgDocument(inner: string, width: number, height: number, background: string): string {
    return `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}"><rect width="${width}" height="${height}" fill="${background}"/>${inner}</svg>`;
}

const PROPS = ['fill', 'stroke', 'stroke-width', 'stroke-dasharray', 'fill-opacity', 'font-size', 'font-family', 'text-anchor'];

/** Serialises a live chart: every element gets its computed paint inline. */
export function serializeSvg(svg: SVGSVGElement): string {
    const clone = svg.cloneNode(true) as SVGSVGElement;
    const from = [svg, ...svg.querySelectorAll('*')];
    [clone, ...clone.querySelectorAll('*')].forEach((el, i) => {
        const css = getComputedStyle(from[i]);
        PROPS.forEach((p) => css.getPropertyValue(p) && (el as SVGElement).style.setProperty(p, css.getPropertyValue(p)));
        el.removeAttribute('class');
    });
    const { width, height } = svg.viewBox.baseVal;
    return svgDocument(clone.innerHTML, width, height, getComputedStyle(document.body).backgroundColor);
}

/** Draws the chart at 2x onto a canvas and downloads it. */
export async function downloadPng(svg: SVGSVGElement, filename: string): Promise<void> {
    const { width, height } = svg.viewBox.baseVal;
    const url = URL.createObjectURL(new Blob([serializeSvg(svg)], { type: 'image/svg+xml;charset=utf-8' }));
    try {
        const image = new Image();
        await new Promise<void>((resolve, reject) => {
            image.onload = () => resolve();
            image.onerror = () => reject(new Error('The chart could not be drawn.'));
            image.src = url;
        });
        const canvas = document.createElement('canvas');
        canvas.width = width * 2;
        canvas.height = height * 2;
        canvas.getContext('2d')!.drawImage(image, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/png'));
        if (!blob) throw new Error('The chart could not be saved.');
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = filename;
        link.click();
        // After a tick: revoking at once cancels the download in some browsers.
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    } finally {
        URL.revokeObjectURL(url);
    }
}
