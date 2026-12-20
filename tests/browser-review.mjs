import {spawn} from 'node:child_process';
import {mkdir,writeFile} from 'node:fs/promises';
import {setTimeout as delay} from 'node:timers/promises';

const directory = new URL('../docs/screenshots/', import.meta.url);
await mkdir(directory,{recursive:true});
const browser = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe',[
  '--headless=new','--no-sandbox','--disable-gpu','--disable-extensions','--disable-background-networking','--no-first-run','--no-default-browser-check',
  '--remote-debugging-port=9356',`--user-data-dir=${process.env.TEMP}/peopleos-review-${Date.now()}`,'about:blank',
],{windowsHide:true,stdio:'ignore'});
let socket, sequence=0;
const pending=new Map();
const results=[];
async function command(method,params={}) {
  const id=++sequence;
  return new Promise((resolve,reject)=>{
    const timer=setTimeout(()=>{pending.delete(id);reject(new Error(method+' timeout'));},20000);
    pending.set(id,{resolve,reject,timer});socket.send(JSON.stringify({id,method,params}));
  });
}
async function evaluate(expression) {
  const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
  if(r.exceptionDetails)throw new Error(JSON.stringify(r.exceptionDetails));
  return r.result.value;
}
function assert(ok,message){if(!ok)throw new Error(message);results.push(message);}
async function until(expression){for(let i=0;i<100;i++){if(await evaluate(expression))return;await delay(100);}throw new Error('Not ready: '+expression);}
async function navigate(path){await command('Page.navigate',{url:'http://127.0.0.1:8000'+path});await until('document.readyState==="complete"');await delay(200);}
async function shot(name){await evaluate('document.fonts.ready.then(()=>true)');const r=await command('Page.captureScreenshot',{format:'png'});await writeFile(new URL(name+'.png',directory),Buffer.from(r.data,'base64'));}
async function login(email){await command('Network.clearBrowserCookies');await navigate('/login');await until('!!document.querySelector("input[name=email]")');await evaluate(`document.querySelector('input[name=email]').value=${JSON.stringify(email)};document.querySelector('input[name=password]').value='PeopleOS!2026';document.querySelector('form').requestSubmit();true`);await until('location.pathname!=="/login"&&!!document.querySelector(".sidebar")');}
async function forbidden(path){const status=await evaluate(`fetch(${JSON.stringify(path)}).then(r=>r.status)`);assert(status===403,'403 for '+path);}
try{
  let target;
  for(let i=0;i<80;i++){try{target=(await(await fetch('http://127.0.0.1:9356/json/list')).json()).find(t=>t.type==='page');}catch{}if(target)break;await delay(100);}
  if(!target)throw new Error('Chrome unavailable');
  socket=new WebSocket(target.webSocketDebuggerUrl);await new Promise((resolve,reject)=>{socket.onopen=resolve;socket.onerror=reject;});
  socket.onmessage=event=>{const r=JSON.parse(event.data),p=pending.get(r.id);if(!p)return;clearTimeout(p.timer);pending.delete(r.id);r.error?p.reject(new Error(JSON.stringify(r.error))):p.resolve(r.result);};
  await command('Runtime.enable');await command('Network.enable');
  await command('Emulation.setDeviceMetricsOverride',{width:1440,height:1020,deviceScaleFactor:1,mobile:false});
  await login('karyawan@peopleos.test');
  const menus=await evaluate('[...document.querySelectorAll(".sidebar nav .nav-link")].map(e=>e.innerText.trim())');
  assert(menus.length===3&&menus[0]==='Pengajuan cuti','Employee has exactly three main menus');
  await shot('01-karyawan-absensi');await navigate('/requests');await shot('02-karyawan-cuti');
  await forbidden('/payroll');await forbidden('/data/documents');await forbidden('/data/legal');
  await navigate('/data/performance');await shot('03-karyawan-kpi');
  await command('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:true});
  await navigate('/attendance');assert(await evaluate('document.documentElement.scrollWidth<=innerWidth'),'Employee attendance fits mobile viewport');await shot('04-absensi-mobile');
  await command('Emulation.setDeviceMetricsOverride',{width:1440,height:1020,deviceScaleFactor:1,mobile:false});
  await login('hrd.legal@peopleos.test');await navigate('/data/vacancies');
  assert(await evaluate('document.body.innerText.includes("Lowongan pekerjaan")'),'Legal can access recruitment');await shot('05-legal-rekrutmen');
  await navigate('/data/legal/create');assert(await evaluate('!!document.querySelector("textarea[name=activity]")'),'Legal has legality management input');await shot('06-legal-laporan');
  await login('hrd.payroll@peopleos.test');await forbidden('/data/vacancies');
  await navigate('/requests');assert(!(await evaluate('[...document.querySelectorAll("button")].some(e=>e.innerText.trim()==="Verifikasi"||e.innerText.trim()==="Tinjau")')),'Payroll has no leave review buttons');
  await navigate('/payroll');await shot('07-payroll-periode');
  const periodLink=await evaluate("[...document.links].find(a=>a.pathname.startsWith('/payroll/'))?.pathname");
  if(periodLink){await navigate(periodLink);assert(await evaluate('document.body.innerText.includes("Rekap otomatis kehadiran")'),'Payroll shows automatic monthly recap');await evaluate("[...document.querySelectorAll('h2')].find(e=>e.innerText.includes('Rekap otomatis')).closest('section').scrollIntoView();true");await shot('08-payroll-rekap');}
  await login('spv.hrd@peopleos.test');await navigate('/data/indicators/create');await shot('09-spv-indikator');
  await navigate('/requests');await shot('10-spv-verifikasi');
  await login('manager@peopleos.test');await navigate('/data/performance');await shot('11-manager-kpi');
  await login('owner@peopleos.test');await navigate('/payroll');assert(await evaluate('!!document.querySelector("main .panel")'),'Owner can read payroll periods');
  await writeFile(new URL('../browser-results.json',directory),JSON.stringify({status:'PASS',checks:results},null,2));
  console.log(JSON.stringify({status:'PASS',checks:results,screenshots:directory.pathname},null,2));
} finally {socket?.close();browser.kill();}
