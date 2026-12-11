// Manual screenshots for JSM on the local fake-data site jsm-manual.test (AsianPA setup).
// Accounts come from the git-ignored .local/manual-site.env.
import fs from 'node:fs';
import { configure } from './lib.mjs';

const env = Object.fromEntries(fs.readFileSync(new URL('../../.local/manual-site.env', import.meta.url), 'utf8')
  .split(/\r?\n/).filter((l) => /^[A-Z_]+=/.test(l)).map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
export const BASE = env.MANUAL_URL;
export const ADMIN = env.MANUAL_ADMIN_USER;

configure({
  base: BASE,
  out: new URL('../../docs/manuals/images', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1'),
  hideCss: '#herd-ai-host,[id^=herd],.herd-widget{display:none!important}',
  hideText: [],
  memberPass: env.MANUAL_PASS,
  blockUrls: ['**/herd-studio/**'], // Herd's 'Edit with Herd' widget
  // user 'admin:<name>' logs into /administrator, anything else into the site.
  login: async (page, user) => {
    const admin = user.startsWith('admin:');
    const name = admin ? user.slice(6) : user;
    await page.goto(BASE + (admin ? '/administrator/' : '/index.php?option=com_users&view=login'));
    const form = admin ? page.locator('#form-login') : page.locator('.com-users-login form, form.com-users-login__form').first();
    await form.locator('input[name=username]').fill(name);
    await form.locator('input[name=passwd], input[name=password]').first().fill(env.MANUAL_PASS);
    await form.locator('button[type=submit]').first().click();
    await page.waitForLoadState('networkidle');
  },
});

/** Switch the image folder: docs/manuals/<name>/images */
export function book(name) {
  configure({ out: new URL(`../../docs/manuals/${name}/images`, import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1') });
}
