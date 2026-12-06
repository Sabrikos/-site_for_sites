const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const { spawn } = require('node:child_process');

(async () => {
  const fixture = fs.mkdtempSync(path.join(os.tmpdir(), 'vega-session-http-'));
  const root = path.resolve(__dirname, '..').replaceAll('\\', '/').replaceAll("'", "\\'");
  // Test-only endpoint is served from a fresh OS temp directory, never the site.
  fs.writeFileSync(path.join(fixture, 'index.php'), `<?php
require '${root}/app.php';
require_once '${root}/services/SessionStorage.php';
putenv('ADMIN_SESSION_IDLE_SECONDS=1800');
SessionStorage::start(__DIR__);
$action=$_GET['action']??'';
if($action==='seed') { $_SESSION['chat_session_key']='synthetic-chat'; $_SESSION['home_lead_csrf']='synthetic-csrf'; }
if($action==='age') $_SESSION['vega_last_request_at']=time()-86400;
if($action==='admin') { $_SESSION['admin_id']=1; $_SESSION['admin_last_activity']=time()-1801; }
$result=['chat'=>$_SESSION['chat_session_key']??null,'csrf'=>$_SESSION['home_lead_csrf']??null];
if($action==='admin') $result['admin_active']=appAdminSessionActive();
session_write_close();
header('Content-Type: application/json'); echo json_encode($result);
`);
  const listener = net.createServer();
  await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
  const port = listener.address().port;
  await new Promise(resolve => listener.close(resolve));
  const php = process.env.PHP_BINARY || 'php';
  const server = spawn(php, ['-S', `127.0.0.1:${port}`, '-t', fixture], { windowsHide: true, stdio: ['ignore', 'ignore', 'pipe'] });
  let stderr = ''; let spawnError;
  server.stderr.on('data', chunk => { stderr += chunk; });
  server.on('error', error => { spawnError = error; });
  let cookie=''; let lastCookies=[];
  const request = async action => {
    const response=await fetch(`http://127.0.0.1:${port}/?action=${action}`, {headers:cookie?{Cookie:cookie}:{}});
    assert.equal(response.status,200);
    lastCookies=response.headers.getSetCookie();
    for(const item of lastCookies) if(item.startsWith('PHPSESSID=')) cookie=item.split(';')[0];
    return response.json();
  };
  try {
    let ready=false;
    for(let i=0;i<60;i++) {
      if(spawnError) throw spawnError;
      try { await request(''); ready=true; break; } catch { await new Promise(resolve=>setTimeout(resolve,50)); }
    }
    assert.ok(ready, 'isolated server starts: '+stderr);
    await request('seed');
    const initialCookie=cookie;
    const header=lastCookies.findLast(value=>value.startsWith('PHPSESSID='));
    assert.match(header,/Max-Age=86400/i); assert.match(header,/HttpOnly/i); assert.match(header,/SameSite=Lax/i);
    const expires=Date.parse(header.match(/expires=([^;]+)/i)[1]);
    assert.ok(Math.abs(expires-Date.now()-86400000)<5000);
    assert.equal((await request('')).chat,'synthetic-chat');
    assert.equal(cookie,initialCookie);
    const reconnect=await request('');
    assert.equal(reconnect.csrf,'synthetic-csrf');
    console.log('PASS: persistent 24-hour cookie, same-browser chat and CSRF retained across requests');
    await request('age');
    const expired=await request('');
    assert.equal(expired.chat,null); assert.equal(expired.csrf,null); assert.notEqual(cookie,initialCookie);
    console.log('PASS: expired session payload cleared and ID replaced');
    assert.equal((await request('admin')).admin_active,false);
    console.log('PASS: independent 30-minute administrator timeout remains');
  } finally {
    const closed = new Promise(resolve=>server.once('close',resolve));
    if(server.exitCode===null && !spawnError) { server.kill(); await closed; }
    // Only this random test root and its derived test session directory are removed.
    const crypto=require('node:crypto');
    const hash=crypto.createHash('sha256').update(fixture).digest('hex').slice(0,16);
    const sessionDir=path.join(os.tmpdir(),'vega-sessions-'+hash);
    if(fs.existsSync(sessionDir)) {
      for(const name of fs.readdirSync(sessionDir)) {
        assert.match(name,/^sess_[a-zA-Z0-9,-]{16,256}$/);
        fs.unlinkSync(path.join(sessionDir,name));
      }
      fs.rmdirSync(sessionDir);
    }
    fs.unlinkSync(path.join(fixture,'index.php')); fs.rmdirSync(fixture);
  }
})().catch(error=>{ console.error(error); process.exitCode=1; });
