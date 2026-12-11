// Member book, chapters 1-3: the site, creating an account, logging in, subscribing up to the 2C2P button.
// Mutates the DB (new user, new order). Start from snapshot 01-ready.
import { book } from '../setup.mjs';
import { as, go, shot, click, config } from '../lib.mjs';
import { state } from './state.mjs';

const NEW = { name: 'Nattaya Kaewmanee', username: 'nattaya.kaewmanee', email: 'nattaya.kaewmanee@example.org' };

export default async function m1() {
  book('member');
  const anon = await as(null);
  const side = anon.locator('.container-sidebar-right');

  // ---- chapter 1: the site
  await go(anon, '/');
  await shot(anon, '1-1', {
    caption: 'หน้าแรกของเว็บไซต์สมาชิก Asian Population Association',
    marks: [
      { n: 1, loc: anon.locator('.navbar-brand, .brand-logo').first() },
      { n: 2, loc: side.locator('.card, .moduletable').filter({ hasText: 'Main Menu' }).first() },
      { n: 3, loc: side.locator('.card, .moduletable').filter({ hasText: 'Login Form' }).first() },
    ],
  });

  // ---- chapter 2: create an account
  await click(side.getByRole('link', { name: 'Create an account' }));
  const form = anon.locator('form.com-users-registration__form, #member-registration').first();
  await form.locator('#jform_name').fill(NEW.name);
  await form.locator('#jform_username').fill(NEW.username);
  await form.locator('#jform_password1').fill(config.memberPass); // masked on screen
  await form.locator('#jform_password2').fill(config.memberPass);
  await form.locator('#jform_email1').fill(NEW.email);
  await shot(anon, '2-1', {
    caption: 'แบบฟอร์มสร้างบัญชีผู้ใช้ (Create an account)',
    clip: form,
    marks: [
      { n: 1, loc: form.locator('#jform_name') },
      { n: 2, loc: form.locator('#jform_username') },
      { n: 3, loc: form.locator('#jform_password1') },
      { n: 4, loc: form.locator('#jform_password2') },
      { n: 5, loc: form.locator('#jform_email1') },
      { n: 6, loc: form.getByRole('button', { name: 'Register' }) },
    ],
  });
  await click(form.getByRole('button', { name: 'Register' }));
  await shot(anon, '2-2', {
    caption: 'ข้อความยืนยันเมื่อสร้างบัญชีผู้ใช้สำเร็จ',
    marks: [{ n: 1, loc: anon.locator('#system-message-container .alert, joomla-alert').first() }],
  });

  // ---- log in from the sidebar form
  const login = side.locator('form').filter({ has: anon.locator('input[name=username]') }).first();
  await login.locator('input[name=username]').fill(NEW.username);
  await login.locator('input[name=password]').fill('••••••••••');
  await shot(anon, '2-3', {
    caption: 'กล่องเข้าสู่ระบบ (Login Form) ด้านขวาของทุกหน้า',
    clip: side.locator('.card, .moduletable').filter({ hasText: 'Login Form' }).first(),
    marks: [
      { n: 1, loc: login.locator('input[name=username]') },
      { n: 2, loc: login.locator('input[name=password]') },
      { n: 3, loc: login.getByRole('button', { name: 'Log in' }) },
      { n: 4, loc: login.getByRole('link', { name: 'Forgot your password?' }) },
      { n: 5, loc: login.getByRole('link', { name: 'Forgot your username?' }) },
    ],
  });

  const me = await as(NEW.username);
  await go(me, '/');
  const meSide = me.locator('.container-sidebar-right');
  await shot(me, '2-4', {
    caption: 'เมนูสำหรับสมาชิกที่ปรากฏหลังเข้าสู่ระบบ',
    clip: meSide,
    marks: [
      { n: 1, loc: meSide.getByRole('link', { name: 'Membership Plans' }) },
      { n: 2, loc: meSide.getByRole('link', { name: 'My Membership' }) },
      { n: 3, loc: meSide.getByRole('link', { name: 'My Orders' }) },
      { n: 4, loc: meSide.getByRole('link', { name: 'My Payments' }) },
      { n: 5, loc: meSide.getByRole('link', { name: 'Billing Profile' }) },
      { n: 6, loc: meSide.getByRole('link', { name: 'Your Profile' }) },
      { n: 7, loc: meSide.getByRole('button', { name: 'Log out' }) },
    ],
  });

  // ---- chapter 3: choose a plan and place the order
  await click(meSide.getByRole('link', { name: 'Membership Plans' }));
  await shot(me, '3-1', {
    caption: 'หน้ารายการแผนสมาชิก (Membership Plans)',
    marks: [
      { n: 1, loc: me.locator('main').getByRole('heading', { name: '3 Years Student Membership' }) },
      { n: 2, loc: me.locator('main').getByRole('heading', { name: '3 Years Regular Membership' }) },
      { n: 3, loc: me.locator('main').getByText(/^Ends every/).last() },
      { n: 4, loc: me.locator('main').getByRole('link', { name: 'View details' }).last() },
    ],
  });
  await click(me.locator('main').getByRole('link', { name: 'View details' }).last());
  await shot(me, '3-2', {
    caption: 'หน้ารายละเอียดแผนสมาชิก',
    marks: [{ n: 1, loc: me.getByRole('link', { name: 'Subscribe' }) }, { n: 2, loc: me.getByRole('link', { name: /All plans/ }) }],
  });
  await click(me.getByRole('link', { name: 'Subscribe' }));
  await shot(me, '3-3', {
    caption: 'หน้ายืนยันการสั่งซื้อ (Checkout)',
    marks: [
      { n: 1, loc: me.locator('main h2').first() },
      { n: 2, loc: me.locator('main').getByText(/^Valid until/) },
      { n: 3, loc: me.locator('#jsm-coupon') },
      { n: 4, loc: me.getByRole('button', { name: 'Apply' }) },
      { n: 5, loc: me.getByRole('button', { name: 'Place order' }) },
    ],
  });
  await click(me.getByRole('button', { name: 'Place order' }));
  state.newOrderUrl = me.url();
  state.newOrderNumber = (await me.locator('main h1').first().innerText()).replace(/^Order\s+/, '').trim();
  await shot(me, '3-4', {
    caption: 'หน้าคำสั่งซื้อที่รอชำระเงิน และปุ่มชำระเงินผ่าน 2C2P',
    marks: [
      { n: 1, loc: me.locator('main .badge').first() },
      { n: 2, loc: me.locator('main .alert-info, main .alert').filter({ hasText: 'waiting for payment' }).first() },
      { n: 3, loc: me.locator('main input[name=method]').first().locator('xpath=..') },
      { n: 4, loc: me.getByRole('button', { name: /^Pay / }) },
      { n: 5, loc: me.getByRole('button', { name: 'Cancel order' }) },
    ],
  });
  await go(me, '/index.php/my-membership');
  await shot(me, '3-5', {
    caption: 'หน้าสมาชิกภาพของฉัน ขณะคำสั่งซื้อยังรอชำระเงิน',
    marks: [
      { n: 1, loc: me.locator('main .alert').first() },
      { n: 2, loc: me.locator('main td .badge, main td span').filter({ hasText: 'Pending' }).first() },
      { n: 3, loc: me.getByRole('link', { name: 'Pay open order' }).or(me.getByRole('button', { name: 'Pay open order' })).first() },
    ],
  });
}
