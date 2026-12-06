const fs=require('node:fs'),os=require('node:os'),path=require('node:path'),net=require('node:net'),assert=require('node:assert/strict');
const {spawn}=require('node:child_process');
(async()=>{
 const base=fs.mkdtempSync(path.join(os.tmpdir(),'vega-audit-admin-')),site=path.join(base,'site'),root=path.resolve(__dirname,'..');
 fs.mkdirSync(site);fs.mkdirSync(path.join(site,'admin'));fs.mkdirSync(path.join(site,'services'));
 for(const f of ['app.php','admin/auth.php','admin/navigation.php','admin/destruction.php','services/DiagnosticLog.php','services/SessionStorage.php','services/DestructionAudit.php','services/DestructionAuditDocuments.php'])fs.copyFileSync(path.join(root,f),path.join(site,f));
 fs.writeFileSync(path.join(site,'bd.php'),`<?php file_put_contents(__DIR__.'/loaded','1'); $pdo=new PDO('sqlite::memory:'); $pdo->exec('CREATE TABLE destruction_runs(run_id TEXT,started_at TEXT,finished_at TEXT,status TEXT); CREATE TABLE destruction_events(run_id TEXT)');`);
 fs.writeFileSync(path.join(site,'seed.php'),`<?php require __DIR__.'/app.php'; appStartSession(); $_SESSION['admin_id']=1; $_SESSION['admin_last_activity']=time(); echo 'ok';`);
 const listener=net.createServer();await new Promise(r=>listener.listen(0,'127.0.0.1',r));const port=listener.address().port;await new Promise(r=>listener.close(r));
 const server=spawn(process.env.PHP_BINARY||'php',['-S',`127.0.0.1:${port}`,'-t',site],{stdio:'ignore'}),url=`http://127.0.0.1:${port}`;
 try{
  let ready=false;for(let i=0;i<60;i++){try{await fetch(url+'/seed.php');ready=true;break;}catch{await new Promise(r=>setTimeout(r,100));}}assert(ready);
  let res=await fetch(url+'/admin/destruction.php',{redirect:'manual'});assert.equal(res.status,302);assert(!fs.existsSync(path.join(site,'loaded')));
  res=await fetch(url+'/seed.php');const cookie=res.headers.get('set-cookie').split(';')[0];const headers={cookie};
  res=await fetch(url+'/admin/destruction.php',{headers});assert.equal(res.status,200);assert.match(res.headers.get('cache-control'),/no-store/);assert.match(await res.text(),/Журнал уничтожения/);
  for(const suffix of ['?format=bad','?format=html&run[]=x','?page=0']){res=await fetch(url+'/admin/destruction.php'+suffix,{headers});assert.equal(res.status,400);}
  res=await fetch(url+'/admin/destruction.php',{headers,method:'POST'});assert.equal(res.status,405);
  res=await fetch(url+'/admin/destruction.php?format=html&run='+'a'.repeat(32),{headers});assert.equal(res.status,503);
  console.log('PASS: isolated HTTP admin auth-before-DB, list UTF-8, no-store, input guards, GET-only and missing-private-config refusal');
 }finally{server.kill();}
})().catch(e=>{console.error(e);process.exitCode=1;});
