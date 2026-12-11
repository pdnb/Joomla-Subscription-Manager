// Admin book, chapter 8 (settings): plans, JSM options, e-mail wording. Read-only: every form is closed unsaved.
import { book } from '../setup.mjs';
import { as, go, shot, click } from '../lib.mjs';

const JSM = '/administrator/index.php?option=com_jsm';

export default async function a3() {
  book('admin');
  const p = await as('admin:apaadmin');

  // ---- plans
  await go(p, JSM + '&view=plans');
  const row = p.locator('main table tbody tr', { hasText: '3 Years Regular Membership' });
  await shot(p, '8-1', {
    caption: 'หน้ารายการแผนสมาชิก (Plans)',
    marks: [
      { n: 1, loc: p.locator('#toolbar-new, #subhead-container').getByRole('button', { name: 'New' }).first() },
      { n: 2, loc: row.locator('.tbody-icon, button[class*="js-grid-item-action"], td').nth(1) },
      { n: 3, loc: row.getByRole('link', { name: '3 Years Regular Membership' }) },
      { n: 4, loc: p.locator('#subhead-container').getByRole('button', { name: 'Actions' }) },
    ],
  });
  await click(row.getByRole('link', { name: '3 Years Regular Membership' }));
  await shot(p, '8-2', {
    caption: 'แบบฟอร์มแก้ไขแผนสมาชิก แท็บรายละเอียด (Details)',
    fullPage: true,
    marks: [
      { n: 1, loc: p.locator('#jform_title') },
      { n: 2, loc: p.locator('#jform_price') },
      { n: 3, loc: p.locator('#jform_interval_count') },
      { n: 4, loc: p.locator('#jform_fixed_end_month') },
      { n: 5, loc: p.locator('#jform_fixed_end_day') },
      { n: 6, loc: p.locator('#jform_description').locator('xpath=ancestor::div[contains(@class,"control-group")][1]') },
      { n: 7, loc: p.locator('#jform_state') },
      { n: 8, loc: p.getByRole('button', { name: 'Save & Close' }) },
    ],
  });
  await p.getByRole('tab', { name: 'User Groups' }).or(p.getByRole('button', { name: 'User Groups' })).first().click();
  await p.waitForTimeout(400);
  await shot(p, '8-3', {
    caption: 'แท็บกลุ่มผู้ใช้ (User Groups) ของแผนสมาชิก',
    marks: [{ n: 1, loc: p.getByRole('tab', { name: 'User Groups' }).or(p.getByRole('button', { name: 'User Groups' })).first() }, { n: 2, loc: p.locator('main [role=tabpanel]:visible, main joomla-tab-element[active]').first() }],
  });
  await click(p.getByRole('button', { name: 'Close', exact: true }));

  // ---- options
  await go(p, '/administrator/index.php?option=com_config&view=component&component=com_jsm');
  await shot(p, '8-4', {
    caption: 'หน้าตัวเลือกของระบบ (Options) แท็บทั่วไป (General)',
    marks: [
      { n: 1, loc: p.locator('#jform_default_currency') },
      { n: 2, loc: p.locator('#jform_grace_days') },
      { n: 3, loc: p.locator('#jform_order_expiry_hours') },
      { n: 4, loc: p.locator('#jform_renewal_lead_days') },
      { n: 5, loc: p.getByRole('button', { name: 'Save & Close' }) },
    ],
  });
  await p.getByRole('tab', { name: 'Renewals' }).or(p.getByRole('button', { name: 'Renewals', exact: true })).first().click();
  await p.waitForTimeout(400);
  await shot(p, '8-5', {
    caption: 'แท็บการต่ออายุ (Renewals) ในหน้าตัวเลือก',
    marks: [{ n: 1, loc: p.locator('[id^=jform_reminder_days]').first() }],
  });
  await p.getByRole('tab', { name: 'Notifications' }).or(p.getByRole('button', { name: 'Notifications', exact: true })).first().click();
  await p.waitForTimeout(400);
  await shot(p, '8-6', {
    caption: 'แท็บการแจ้งเตือน (Notifications) ในหน้าตัวเลือก',
    marks: [
      { n: 1, loc: p.locator('[id^=jform_notifications_enabled]').first().locator('xpath=ancestor::div[contains(@class,"control-group")][1]') },
      { n: 2, loc: p.locator('#jform_admin_notification_emails') },
      { n: 3, loc: p.locator('#jform_email_site_url') },
    ],
  });
  await click(p.getByRole('button', { name: 'Close', exact: true }));

  // ---- e-mail wording (Joomla Mail Templates)
  await go(p, '/administrator/index.php?option=com_mails&view=templates&filter[extension]=com_jsm');
  await shot(p, '8-7', {
    caption: 'รายการแม่แบบอีเมลของระบบสมาชิก (Mail Templates)',
    marks: [
      { n: 1, loc: p.locator('#filter_extension') },
      { n: 2, loc: p.getByRole('link', { name: 'JSM: Renewal reminder (manual renewal)' }) },
    ],
  });
  await click(p.getByRole('link', { name: 'JSM: Renewal reminder (manual renewal)' }));
  // the list links to the language list first when several languages exist
  if (await p.getByRole('link', { name: /English/ }).count()) await click(p.getByRole('link', { name: /English/ }).first());
  await shot(p, '8-8', {
    caption: 'การแก้ไขข้อความอีเมลเตือนต่ออายุสมาชิก',
    fullPage: true,
    marks: [
      { n: 1, loc: p.locator('#jform_subject') },
      { n: 2, loc: p.locator('#jform_body').locator('xpath=ancestor::div[contains(@class,"control-group")][1]') },
      { n: 3, loc: p.locator('main').getByText('Insert', { exact: false }).first() },
      { n: 4, loc: p.getByRole('button', { name: 'Save & Close' }) },
    ],
  });
  await click(p.getByRole('button', { name: 'Close', exact: true }));
}
