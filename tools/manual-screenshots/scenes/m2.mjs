// Member book, chapters 4-6: checking membership, orders and payments, renewing, billing profile and account.
// Mutates the DB (renewal order for Aiko, billing profile for Somchai).
import { book } from '../setup.mjs';
import { as, go, shot, click } from '../lib.mjs';

export default async function m2() {
  book('member');

  // ---- chapter 4: an active member checks their membership
  const s = await as('somchai.rattanakul');
  await go(s, '/index.php/my-membership');
  await shot(s, '4-1', {
    caption: 'หน้าสมาชิกภาพของฉัน (My Membership) ของสมาชิกที่สมาชิกภาพยังมีผล',
    marks: [
      { n: 1, loc: s.locator('main .alert').first() },
      { n: 2, loc: s.locator('main table tbody tr').first().locator('td').nth(1) },
      { n: 3, loc: s.locator('main table tbody tr').first().locator('td').nth(3) },
      { n: 4, loc: s.locator('main table tbody tr').first().locator('td').last() },
      { n: 5, loc: s.locator('main .btn-group, main nav, main .mb-3').filter({ has: s.getByRole('link', { name: 'My Orders' }) }).first() },
    ],
  });

  await go(s, '/index.php/my-orders');
  await shot(s, '4-2', {
    caption: 'หน้ารายการคำสั่งซื้อ (My Orders)',
    marks: [{ n: 1, loc: s.locator('main table a').first() }, { n: 2, loc: s.locator('main table tbody .badge').first() }],
  });
  await click(s.locator('main table a').first());
  await shot(s, '4-3', {
    caption: 'รายละเอียดคำสั่งซื้อที่ชำระเงินแล้ว',
    fullPage: true,
    marks: [{ n: 1, loc: s.locator('main .badge').first() }, { n: 2, loc: s.locator('main table').first() }],
  });

  await go(s, '/index.php/my-payments');
  await shot(s, '4-4', {
    caption: 'หน้ารายการการชำระเงิน (My Payments)',
    marks: [
      { n: 1, loc: s.locator('main table tbody tr').first().locator('a').first() },
      { n: 2, loc: s.locator('main table tbody tr').first().locator('td').nth(1) },
      { n: 3, loc: s.locator('main table tbody .badge').first() },
    ],
  });

  // ---- chapter 5: renewing a membership that ends soon (Aiko ends 24 December 2026)
  const a = await as('aiko.morikawa');
  await go(a, '/index.php/my-membership');
  await shot(a, '5-1', {
    caption: 'ปุ่มต่ออายุ (Renew) ในหน้าสมาชิกภาพของฉัน',
    marks: [
      { n: 1, loc: a.locator('main table tbody tr').first().locator('td').nth(3) },
      { n: 2, loc: a.getByRole('button', { name: 'Renew' }) },
      { n: 3, loc: a.getByRole('button', { name: 'Cancel' }) },
      { n: 4, loc: a.getByRole('link', { name: 'Change plan' }) },
    ],
  });
  await click(a.getByRole('button', { name: 'Renew' }));
  await shot(a, '5-2', {
    caption: 'คำสั่งซื้อต่ออายุสมาชิกที่รอชำระเงิน',
    marks: [
      { n: 1, loc: a.locator('main .badge').first().locator('xpath=..') },
      { n: 2, loc: a.getByRole('button', { name: /^Pay / }) },
    ],
  });

  // ---- chapter 6: billing profile and account
  await go(s, '/index.php/billing-profile');
  const f = s.locator('main form').first();
  await f.locator('#jform_phone').fill('+66 81 234 5678');
  await f.locator('#jform_company').fill('Institute for Population Studies (example)');
  await f.locator('#jform_address').fill('99 Example Road, Salaya');
  await f.locator('#jform_city').fill('Nakhon Pathom');
  await f.locator('#jform_postcode').fill('73170');
  await f.locator('#jform_country').fill('TH');
  await shot(s, '6-1', {
    caption: 'แบบฟอร์มข้อมูลสำหรับออกใบเสร็จ (Billing Profile)',
    fullPage: true,
    marks: [
      { n: 1, loc: f.locator('#jform_phone') },
      { n: 2, loc: f.locator('#jform_company') },
      { n: 3, loc: f.locator('#jform_address') },
      { n: 4, loc: f.locator('#jform_country') },
      { n: 5, loc: f.getByRole('button', { name: 'Save' }) },
      { n: 6, loc: s.getByRole('link', { name: 'Edit your account' }) },
    ],
  });
  await click(f.getByRole('button', { name: 'Save' }));
  await shot(s, '6-2', {
    caption: 'ข้อความยืนยันการบันทึกข้อมูลสำหรับออกใบเสร็จ',
    clip: [s.locator('#system-message-container'), s.locator('main h1, main h2').first()],
    marks: [{ n: 1, loc: s.locator('#system-message-container .alert, joomla-alert').first() }],
  });

  await go(s, '/index.php/your-profile');
  await click(s.getByRole('link', { name: 'Edit Profile' }));
  await shot(s, '6-3', {
    caption: 'แบบฟอร์มแก้ไขบัญชีผู้ใช้ (Edit Profile): ชื่อ รหัสผ่าน และอีเมล',
    clip: [s.locator('#jform_name'), s.locator('#jform_email1')],
    marks: [
      { n: 1, loc: s.locator('#jform_name') },
      { n: 2, loc: s.locator('#jform_password1') },
      { n: 3, loc: s.locator('#jform_password2') },
      { n: 4, loc: s.locator('#jform_email1') },
    ],
  });
  await shot(s, '6-4', {
    caption: 'ปุ่มบันทึก (Save) ท้ายแบบฟอร์มแก้ไขบัญชีผู้ใช้',
    clip: s.locator('main form .com-users-profile__edit-submit, main form .control-group').last(),
    marks: [{ n: 1, loc: s.locator('main form').getByRole('button', { name: 'Save' }) }],
  });
}
