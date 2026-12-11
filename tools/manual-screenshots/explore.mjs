// node explore.mjs <user|-> <path> [shot.png]  — list visible controls (and optionally a small screenshot)
import './setup.mjs';
import { launch, close, as, go, explore } from './lib.mjs';
const [user, url, png] = process.argv.slice(2);
await launch();
const p = await as(user === '-' ? null : user);
await go(p, url.startsWith('/') || url.startsWith('http') ? url : '/' + url);
await explore(p, url);
if (png) await p.screenshot({ path: png, fullPage: true });
await close();
