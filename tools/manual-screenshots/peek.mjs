import { chromium } from 'playwright';
const [url, out, w='1440'] = process.argv.slice(2);
const b = await chromium.launch({ channel: 'chrome' });
const p = await b.newPage({ viewport: { width: +w, height: 900 } });
await p.goto(url, { waitUntil: 'networkidle' }).catch(e=>console.log(e.message));
await p.screenshot({ path: out, fullPage: true });
console.log(await p.title());
await b.close();
