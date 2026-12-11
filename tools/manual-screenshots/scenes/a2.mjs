// Admin book, chapters 5-7: orders and payments, e-mail notifications, reports.
// Start after a1. Runs the reminder and send routines once (mail goes to the local SMTP sink).
import { book } from '../setup.mjs';
import { as, go, shot, click } from '../lib.mjs';
import { card } from './a1.mjs';

const JSM = '/administrator/index.php?option=com_jsm';

export default async function a2() {
  book('admin');
  const p = await as('admin:apaadmin');

  // ---- chapter 5: orders
  await go(p, JSM + '&view=orders');
  await shot(p, '5-1', {
    caption: 'หน้ารายการคำสั่งซื้อ (Orders)',
    marks: [
      { n: 1, loc: p.locator('#filter_search') },
      { n: 2, loc: p.getByRole('button', { name: 'Filter Options' }) },
      { n: 3, loc: p.locator('main table tbody tr').first().locator('a').first() },
      { n: 4, loc: p.locator('main table tbody tr').first().locator('.badge').first() },
    ],
  });
  await go(p, JSM + '&view=orders&filter[search]=Nattaya');
  await click(p.locator('main table tbody tr').first().locator('a').first());
  await shot(p, '5-2', {
    caption: 'หน้ารายละเอียดคำสั่งซื้อที่ยังรอชำระเงิน',
    fullPage: true,
    marks: [
      { n: 1, loc: p.locator('main .card').first() },
      { n: 2, loc: card(p, 'Item') },
      { n: 3, loc: card(p, 'Payments') },
      { n: 4, loc: p.getByRole('button', { name: /Cancel order/ }) },
    ],
  });
  await go(p, JSM + '&view=orders&filter[search]=');

  // ---- payments
  await go(p, JSM + '&view=payments');
  await shot(p, '5-3', {
    caption: 'หน้ารายการการชำระเงิน (Payments)',
    marks: [
      { n: 1, loc: p.locator('#filter_search') },
      { n: 2, loc: p.getByRole('button', { name: 'Filter Options' }) },
      { n: 3, loc: p.locator('main table tbody tr').first().locator('a').first() },
      { n: 4, loc: p.locator('main table tbody tr').first().locator('.badge').first() },
    ],
  });
  await go(p, JSM + '&view=payments&filter[search]=J3P-1001');
  await click(p.locator('main table tbody tr').first().locator('a').first());
  await shot(p, '5-4', {
    caption: 'หน้ารายละเอียดการชำระเงินผ่าน 2C2P',
    fullPage: true,
    marks: [
      // toolbar first: it is sticky, measure before anything scrolls
      { n: 5, loc: p.locator('#toolbar-order') },
      { n: 1, loc: p.locator('main .card').first() },
      { n: 2, loc: p.locator('main .card').first().locator('code, .font-monospace').first() },
      { n: 3, loc: card(p, 'Transactions') },
      { n: 4, loc: card(p, 'Record refund') },
    ],
  });
  await go(p, JSM + '&view=payments&filter[search]=');

  // ---- chapter 6: e-mail notifications (send the queue once, as the scheduled task would)
  await go(p, JSM + '&view=automation');
  for (const name of ['Send renewal reminders', 'Send notifications']) {
    await click(p.locator('main tr', { hasText: name }).getByRole('button', { name: 'Run now' }));
  }
  await go(p, JSM + '&view=notifications');
  await shot(p, '6-1', {
    caption: 'หน้ารายการอีเมลแจ้งเตือน (Notifications)',
    marks: [
      { n: 1, loc: p.locator('#filter_search') },
      { n: 2, loc: p.getByRole('button', { name: 'Filter Options' }) },
      { n: 3, loc: p.locator('main table thead th').nth(1) },
      { n: 4, loc: p.locator('main table tbody .badge').first() },
      { n: 5, loc: p.locator('#toolbar-mail-templates') },
    ],
  });

  // ---- chapter 7: reports
  await go(p, JSM + '&view=reports');
  await p.locator('#report-from').fill('2024-01-01');
  await p.locator('#report-to').fill('2026-12-31');
  await p.locator('#report-granularity').selectOption('month');
  await shot(p, '7-1', {
    caption: 'การเลือกช่วงเวลาของรายงาน (Reports)',
    clip: [p.locator('#report-from'), p.getByRole('button', { name: 'Show report' })],
    marks: [
      { n: 1, loc: p.locator('#report-from') },
      { n: 2, loc: p.locator('#report-to') },
      { n: 3, loc: p.locator('#report-granularity') },
      { n: 4, loc: p.getByRole('button', { name: 'Show report' }) },
    ],
  });
  await click(p.getByRole('button', { name: 'Show report' }));
  await shot(p, '7-2', {
    caption: 'รายงานรายได้ (Revenue) แยกตามเดือน',
    clip: [card(p, 'Revenue'), p.locator('#report-from')],
    marks: [
      { n: 1, loc: card(p, 'Revenue').locator('table').first() },
      { n: 2, loc: card(p, 'Revenue').locator('table').nth(1) },
      { n: 3, loc: card(p, 'Revenue').getByRole('button', { name: 'Export CSV' }).first() },
    ],
  });
  await shot(p, '7-3', {
    caption: 'รายงานแยกตามแผน ช่องทางชำระเงิน สมาชิก และการเป็นสมาชิก',
    clip: [card(p, 'Revenue by plan'), card(p, 'Subscriptions')],
    marks: [
      { n: 1, loc: card(p, 'Revenue by plan') },
      { n: 2, loc: card(p, 'Revenue by payment method') },
      { n: 3, loc: card(p, 'Members') },
      { n: 4, loc: card(p, 'Subscriptions') },
    ],
  });
}
