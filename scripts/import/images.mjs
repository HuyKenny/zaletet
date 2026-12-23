// Sizes for photos added by run.php: 768 and 400 px next to the original (3 files per photo).
import { existsSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import sharp from 'sharp';
const D = 'src/data/posts/'; let n = 0;
for (const f of readdirSync(D)) {
	const raw = readFileSync(D + f, 'utf8'); if (!raw.includes('"sizes":{}')) continue;
	const p = JSON.parse(raw), src = 'public' + p.img.src; if (!existsSync(src)) continue;
	for (const [k, w] of [['medium_large', 768], ['zt4-400', 400]]) {
		if (p.img.w <= w) continue;
		const h = Math.round(p.img.h * w / p.img.w), u = p.img.src.replace(/(\.\w+)$/, `-${w}x${h}$1`);
		if (!existsSync('public' + u)) await sharp(src).resize(w, h).jpeg({ quality: 82 }).toFile('public' + u);
		p.img.sizes[k] = [u, w, h];
	}
	writeFileSync(D + f, JSON.stringify(p)); n++;
}
console.log(`images: ${n} posts resized`);
