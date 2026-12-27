// Flat shapes as SVG text, for the covers of the sample music and the posters of the sample films.

export const rect = (x, y, width, height, fill) => `<rect x="${x}" y="${y}" width="${width}" height="${height}" fill="${fill}"/>`;
export const disc = (cx, cy, r, fill) => `<circle cx="${cx}" cy="${cy}" r="${r}" fill="${fill}"/>`;
export const ring = (cx, cy, r, stroke, width) => `<circle cx="${cx}" cy="${cy}" r="${r}" fill="none" stroke="${stroke}" stroke-width="${width}"/>`;
export const polygon = (points, fill) => `<polygon points="${points.map(point => point.join(',')).join(' ')}" fill="${fill}"/>`;
export const stroke = (x1, y1, x2, y2, color, width) => `<line x1="${x1}" y1="${y1}" x2="${x2}" y2="${y2}" stroke="${color}" stroke-width="${width}" stroke-linecap="round"/>`;
export const path = (d, fill) => `<path d="${d}" fill="${fill}"/>`;
export const curve = (d, color, width) => `<path d="${d}" fill="none" stroke="${color}" stroke-width="${width}" stroke-linecap="round" stroke-linejoin="round"/>`;
export const turned = (degrees, shape, cx = 500, cy = 500) => `<g transform="rotate(${degrees} ${cx} ${cy})">${shape}</g>`;
export const range = count => Array.from({ length: count }, (_, index) => index);
