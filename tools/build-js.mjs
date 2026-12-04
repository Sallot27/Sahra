// Minifies the game's scripts into public/js/min/ (about 40% smaller to download).
// Each output starts with the SHA-1 of its source; the page only uses a minified file whose hash
// matches the current source (App\Support\Asset), so a stale build can never be served.
//   npm run build:js        build
//   npm run build:js check  fail if any minified file is out of date (used in CI)
import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync, mkdirSync, readdirSync, existsSync } from 'node:fs';
import { transformSync } from 'esbuild';

const dir = new URL('../public/js/', import.meta.url);
const out = new URL('min/', dir);
const check = process.argv[2] === 'check';
mkdirSync(out, { recursive: true });

let stale = 0;
for (const name of readdirSync(dir).filter(f => f.endsWith('.js'))) {
    const src = readFileSync(new URL(name, dir), 'utf8');
    const sha = createHash('sha1').update(src).digest('hex');
    const target = new URL(name.replace(/\.js$/, '.min.js'), out);
    const head = `/*src:${sha}*/`;
    if (existsSync(target) && readFileSync(target, 'utf8').startsWith(head)) continue;
    if (check) { console.error(`stale: ${name} (run npm run build:js)`); stale++; continue; }
    const { code } = transformSync(src, { minify: true, target: 'es2020', charset: 'utf8', legalComments: 'none' });
    writeFileSync(target, head + '\n' + code);
    console.log(`${name}: ${(src.length / 1024).toFixed(0)}KB -> ${(code.length / 1024).toFixed(0)}KB`);
}
if (stale) process.exit(1);
