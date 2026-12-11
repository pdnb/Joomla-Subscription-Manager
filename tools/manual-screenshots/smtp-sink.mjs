// Throwaway SMTP sink on 127.0.0.1:2525 for the manual site: accepts every message and discards it,
// logging only the recipient and subject. Keeps registration/notification mail from failing or leaving the machine.
//   node smtp-sink.mjs
import net from 'node:net';

net.createServer((sock) => {
  let data = false, buf = '', to = [], subject = '';
  const say = (s) => sock.write(s + '\r\n');
  say('220 manual-sink ESMTP');
  sock.on('data', (chunk) => {
    buf += chunk.toString('latin1');
    let i;
    while ((i = buf.indexOf('\r\n')) >= 0) {
      const line = buf.slice(0, i); buf = buf.slice(i + 2);
      if (data) {
        if (line === '.') { data = false; console.log(`mail to ${to.join(', ')} | ${subject}`); to = []; subject = ''; say('250 OK queued'); }
        else if (!subject && /^Subject:/i.test(line)) subject = line.slice(8).trim();
        continue;
      }
      const cmd = line.slice(0, 4).toUpperCase();
      if (cmd === 'EHLO') { sock.write('250-manual-sink\r\n250 8BITMIME\r\n'); }
      else if (cmd === 'HELO' || cmd === 'MAIL' || cmd === 'RSET' || cmd === 'NOOP') say('250 OK');
      else if (cmd === 'RCPT') { to.push(line.replace(/^RCPT TO:\s*/i, '')); say('250 OK'); }
      else if (cmd === 'DATA') { data = true; say('354 End data with <CR><LF>.<CR><LF>'); }
      else if (cmd === 'QUIT') { say('221 Bye'); sock.end(); }
      else say('502 Not implemented');
    }
  });
  sock.on('error', () => {});
}).listen(2525, '127.0.0.1', () => console.log('smtp sink on 127.0.0.1:2525'));
