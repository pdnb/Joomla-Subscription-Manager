// Renders the membership life-cycle diagram (HTML -> PNG) into both books:
//   docs/manuals/admin/images/2-1.png and docs/manuals/member/images/1-2.png
import { chromium } from 'playwright';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const out = [path.join(here, '../../docs/manuals/admin/images/2-1.png'), path.join(here, '../../docs/manuals/member/images/1-2.png')];

const steps = [
  ['สร้างบัญชีผู้ใช้ / เข้าสู่ระบบ', 'สมาชิก', 'Create an account / Log in'],
  ['เลือกแผนและสั่งซื้อ', 'สมาชิก', 'คำสั่งซื้อสถานะ Awaiting payment'],
  ['ชำระเงินผ่าน 2C2P', 'สมาชิก', 'บัตร / QR / Mobile Banking'],
  ['สมาชิกภาพมีผล', 'ระบบ (อัตโนมัติ)', 'สถานะ Active'],
  ['อีเมลเตือนก่อนหมดอายุ', 'ระบบ (อัตโนมัติ)', '7 วัน และ 1 วันก่อนวันสิ้นสุด'],
  ['ต่ออายุ (Renew) แล้วชำระเงิน', 'สมาชิก', 'ต่อจากวันสิ้นสุดเดิมเต็มรอบ'],
];
const box = (s, i) => `<div class="box"><span class="n">${i + 1}</span><b>${s[0]}</b><small>${s[1]}</small><i>${s[2]}</i></div>`;
const row = (a) => a.map((s) => box(s, steps.indexOf(s))).join('<div class="arr">→</div>');

const html = `<!doctype html><html><head><meta charset="utf-8"><style>
body{margin:0;font-family:'TH Sarabun New','Sarabun',sans-serif;background:#fff;color:#1f2937}
.wrap{padding:30px 34px 30px 40px;width:1100px}
.row{display:flex;align-items:stretch}
.row.rev{flex-direction:row-reverse}
.box{flex:0 0 300px;border:2px solid #1d4ed8;border-radius:10px;padding:10px 14px 8px;background:#eef4ff;position:relative}
.box b{display:block;font-size:28px;line-height:1.1}
.box small{display:block;font-size:22px;color:#1d4ed8;font-weight:700}
.box i{display:block;font-style:normal;font-size:21px;color:#4b5563}
.n{position:absolute;top:-14px;left:-14px;width:30px;height:30px;border-radius:50%;background:#1d4ed8;color:#fff;font:700 17px/30px Arial;text-align:center}
.arr{flex:0 0 66px;display:flex;align-items:center;justify-content:center;font-size:36px;color:#1d4ed8}
.down{font-size:36px;color:#1d4ed8;line-height:1;padding:4px 0 4px 1010px}
.loop{margin-top:10px;font-size:23px;color:#1d4ed8}
.legend{margin-top:16px;border-top:2px dashed #9ca3af;padding-top:12px;font-size:23px;line-height:1.4}
.legend .g{color:#b45309;font-weight:700}.legend .x{color:#b91c1c;font-weight:700}
</style></head><body><div class="wrap">
<div class="row">${row(steps.slice(0, 3))}</div>
<div class="down">↓</div>
<div class="row rev">${row(steps.slice(3, 6)).replace(/→/g, '←')}</div>
<div class="loop">↺ ขั้นที่ 6 วนกลับไปขั้นที่ 3 (ชำระเงิน) แล้วกลับเข้าสู่ขั้นที่ 4 ด้วยวันสิ้นสุดใหม่</div>
<div class="legend">
หากไม่ต่ออายุ: เมื่อพ้นวันสิ้นสุด สมาชิกภาพเข้าสู่ <span class="g">ระยะผ่อนผัน (Grace period) 3 วัน</span> ซึ่งยังใช้สิทธิ์และต่ออายุได้
หลังจากนั้นเปลี่ยนเป็น <span class="x">หมดอายุ (Expired)</span> และระบบนำสมาชิกออกจากกลุ่ม Regular / Student โดยอัตโนมัติ<br>
คำสั่งซื้อที่ไม่ชำระเงินภายใน 72 ชั่วโมง ระบบยกเลิกให้อัตโนมัติ
</div></div></body></html>`;

const b = await chromium.launch({ channel: 'chrome' });
const p = await b.newPage({ deviceScaleFactor: 2 });
await p.setContent(html);
await p.waitForTimeout(300);
for (const f of out) await p.locator('.wrap').screenshot({ path: f });
await b.close();
console.log('diagram ->', out.join(', '));
