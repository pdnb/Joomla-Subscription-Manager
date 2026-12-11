// Admin book, chapters 1, 3 and 4: logging in, the JSM dashboard, members, subscriptions.
// Start from snapshot 02-after-member. Mutates the DB (one member suspended and reactivated).
import { book } from '../setup.mjs';
import { as, go, shot, click } from '../lib.mjs';

const JSM = '/administrator/index.php?option=com_jsm';
/** The whole Bootstrap card around a heading (not its .card-header). */
export const card = (page, text) => page.locator('main h2', { hasText: text }).first().locator("xpath=ancestor::*[contains(concat(' ', normalize-space(@class), ' '), ' card ')][1]");

export default async function a1() {
  book('admin');

  // ---- chapter 1: logging in
  const anon = await as(null);
  await go(anon, '/administrator/');
  await shot(anon, '1-1', {
    caption: 'หน้าเข้าสู่ระบบผู้ดูแล (Administrator Login)',
    marks: [
      { n: 1, loc: anon.locator('#mod-login-username') },
      { n: 2, loc: anon.locator('#mod-login-password') },
      { n: 3, loc: anon.locator('#btn-login-submit') },
    ],
  });

  const p = await as('admin:apaadmin');
  await go(p, '/administrator/index.php');
  const side = p.locator('#sidebarmenu');
  await side.getByRole('link', { name: 'Components', exact: true }).click().catch(() => {});
  await p.waitForTimeout(400);
  await shot(p, '1-2', {
    caption: 'เมนู Components > Subscription Manager ในแถบเมนูด้านซ้าย',
    clip: side,
    marks: [{ n: 1, loc: side.getByRole('link', { name: 'Components', exact: true }) }, { n: 2, loc: side.getByRole('link', { name: 'Subscription Manager' }) }],
  });

  await go(p, JSM + '&view=dashboard');
  // The stacked dashboard is taller than the viewport; a tall viewport keeps the sticky toolbar where it is measured.
  await p.setViewportSize({ width: 1440, height: 1500 });
  await shot(p, '1-3', {
    caption: 'หน้าภาพรวม (Dashboard) ของระบบสมาชิก',
    clip: [p.locator('#toolbar-options'), card(p, 'Recent Transactions'), card(p, 'Upcoming Expirations')],
    marks: [
      { n: 1, loc: p.locator('main .row').first() },
      { n: 2, loc: card(p, 'Recent Transactions') },
      { n: 3, loc: card(p, 'Upcoming Expirations') },
      { n: 4, loc: p.locator('#toolbar-options') },
    ],
  });
  await p.setViewportSize({ width: 1440, height: 810 });

  // ---- chapter 3: members
  await go(p, JSM + '&view=members');
  await shot(p, '3-1', {
    caption: 'หน้ารายชื่อสมาชิก (Members)',
    marks: [
      { n: 1, loc: p.locator('#filter_search') },
      { n: 2, loc: p.getByRole('button', { name: 'Filter Options' }) },
      { n: 3, loc: p.locator('#subhead-container').getByRole('button', { name: 'Export CSV' }) },
      { n: 4, loc: p.locator('main table thead') },
      { n: 5, loc: p.locator('main table tbody tr').first().locator('a').first() },
    ],
  });
  await click(p.getByRole('button', { name: 'Filter Options' }));
  await shot(p, '3-2', {
    caption: 'ตัวกรองรายชื่อสมาชิก (Filter Options)',
    clip: [p.locator('#filter_search'), p.locator('.js-stools-container-filters, .js-stools-container-list').first()],
    marks: [{ n: 1, loc: p.locator('.js-stools-container-filters select').first() }, { n: 2, loc: p.locator('.js-stools-container-filters select').nth(1) }],
  });
  await p.locator('#filter_search').fill('Somchai');
  await click(p.getByRole('button', { name: 'Search' }));
  await click(p.locator('main table tbody tr').first().locator('a').first());
  await shot(p, '3-3', {
    caption: 'หน้าข้อมูลสมาชิก (Member)',
    fullPage: true,
    marks: [
      // toolbar first: it is sticky, measure before anything scrolls
      { n: 5, loc: p.locator('#toolbar-edit') },
      { n: 1, loc: card(p, 'Account') },
      { n: 2, loc: card(p, 'Subscriptions') },
      { n: 3, loc: card(p, 'Payments') },
      { n: 4, loc: card(p, 'Billing Profile') },
    ],
  });
  // reset the search so later list shots are unfiltered
  await go(p, JSM + '&view=members&filter[search]=');

  // suspend / reactivate on a member with an expired membership (Maria Dela Cruz)
  await go(p, JSM + '&view=members&filter[search]=Maria');
  await click(p.locator('main table tbody tr').first().locator('a').first());
  const reason = p.locator('main textarea').first();
  await reason.fill('Duplicate account, confirmed with the member by e-mail');
  await shot(p, '3-4', {
    caption: 'การระงับสมาชิก (Suspend member) ต้องระบุเหตุผล',
    clip: p.locator('main textarea').first().locator("xpath=ancestor::*[contains(concat(' ', normalize-space(@class), ' '), ' card ')][1]"),
    marks: [{ n: 1, loc: reason }, { n: 2, loc: p.getByRole('button', { name: 'Suspend member' }) }],
  });
  await click(p.getByRole('button', { name: 'Suspend member' }));
  await shot(p, '3-5', {
    caption: 'สมาชิกที่ถูกระงับ และปุ่มยกเลิกการระงับ (Reactivate)',
    clip: [p.locator('#system-message-container'), card(p, 'Account'), p.locator('main textarea, main button').filter({ hasText: /Reactivate/ }).first()],
    marks: [
      { n: 1, loc: p.locator('main .badge').filter({ hasText: 'Suspended' }).first() },
      { n: 2, loc: p.getByRole('button', { name: /Reactivate/ }) },
    ],
  });
  await click(p.getByRole('button', { name: /Reactivate/ }));
  await go(p, JSM + '&view=members&filter[search]=');

  // ---- chapter 4: subscriptions
  await go(p, JSM + '&view=subscriptions');
  await shot(p, '4-1', {
    caption: 'หน้ารายการการเป็นสมาชิก (Subscriptions)',
    marks: [
      { n: 1, loc: p.locator('#filter_search') },
      { n: 2, loc: p.getByRole('button', { name: 'Filter Options' }) },
      { n: 3, loc: p.locator('main table thead th').nth(3) },
      { n: 4, loc: p.locator('main table thead th').nth(5) },
    ],
  });
  await click(p.getByRole('button', { name: 'Filter Options' }));
  await shot(p, '4-2', {
    caption: 'ตัวกรองการเป็นสมาชิก เช่น สถานะ แผน และใกล้หมดอายุ (Ending soon)',
    clip: [p.locator('#filter_search'), p.locator('.js-stools-container-filters').first()],
    marks: [
      { n: 1, loc: p.locator('.js-stools-container-filters select').first() },
      { n: 2, loc: p.locator('.js-stools-container-filters select').nth(1) },
      { n: 3, loc: p.locator('.js-stools-container-filters select').last() },
    ],
  });
  await go(p, JSM + '&view=subscriptions&filter[search]=Somchai');
  await click(p.locator('main table tbody tr').first().locator('a').first());
  await shot(p, '4-3', {
    caption: 'หน้ารายละเอียดการเป็นสมาชิก (Subscription)',
    fullPage: true,
    marks: [
      { n: 1, loc: p.locator('main .card').first() },
      { n: 2, loc: p.getByRole('link', { name: 'View member' }) },
      { n: 3, loc: p.locator('main textarea').first() },
      { n: 4, loc: p.getByRole('button', { name: /^Suspend/ }) },
      { n: 5, loc: p.getByRole('button', { name: 'Cancel now' }) },
      { n: 6, loc: card(p, 'Orders') },
      { n: 7, loc: card(p, 'Subscription History') },
    ],
  });
  await go(p, JSM + '&view=subscriptions&filter[search]=');
}
