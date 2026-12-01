const {chromium}=require('playwright'),assert=require('assert/strict'),fs=require('fs'),path=require('path'),os=require('os'),net=require('net');
const {spawn,execFileSync}=require('child_process');
(async()=>{
 const root=fs.mkdtempSync(path.join(os.tmpdir(),'post-condition-test-')),ini=path.resolve('php.ini');
 for(const dir of ['app','public','migrations'])fs.cpSync(path.resolve(dir),path.join(root,dir),{recursive:true});
 const fixture=(mode='seed')=>JSON.parse(execFileSync('php',['-c',ini,'tests/post-conditions-fixture.php',root,mode],{encoding:'utf8'}));
 const ids=fixture();console.log('PASS: inheritance, isolation, validation, numeric boundaries and immutable snapshots');
 const port=await new Promise(r=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const n=s.address().port;s.close(()=>r(n));});}),base=`http://127.0.0.1:${port}`;
 const server=spawn('php',['-c',ini,'-S',`127.0.0.1:${port}`,'-t',path.join(root,'public')],{windowsHide:true,stdio:['ignore','pipe','pipe']});let logs='',browser;server.stderr.on('data',d=>logs+=d);
 try{
  for(let i=0;i<40;i++){try{await fetch(base);break;}catch{await new Promise(r=>setTimeout(r,100));}}
  browser=await chromium.launch({headless:true,channel:'msedge'});const admin=await browser.newPage({viewport:{width:1440,height:1000}});const errors=[];admin.on('pageerror',e=>errors.push(e.message));
  await admin.goto(base+'/index.php?page=login');await admin.locator('[name=username]').fill('admin');await admin.locator('[name=password]').fill('admin123');await admin.locator('.login-submit').click();await admin.waitForURL('**/index.php');
  const configUrl=base+`/index.php?page=posts&conditions=${ids.posts[0]}`;await admin.goto(configUrl);
  await admin.locator('.pc-card summary').first().click();const card=admin.locator('.pc-card').first();assert(await card.locator('[data-field=must]').isChecked());
  const csrf=await admin.locator('[name=csrf]').inputValue();
  async function start(n,post='甲'){
   const p=await browser.newPage();await p.goto(base+'/h5.php?m=apply&t='+encodeURIComponent('conditions-'+post));
   await p.request.post(p.url()+'&step=verify',{form:{csrf:await p.locator('[name=csrf]').inputValue(),name:'岗位条件测试'+n,mobile:'1391234500'+n,'profile[gender]':'男','profile[age]':'30','profile[edu]':'本科','profile[major]':'会计','profile[school_name]':'测试大学'}});
   await p.goto(base+'/h5.php?m=apply&t='+encodeURIComponent('conditions-'+post)+'&step=form');return p;
  }
  const old=await start(1);assert.equal(await old.locator('.must-condition,.must-condition-help,.candidate-qualification-feedback').count(),0);assert.equal(await old.locator('[name="conditions[license]"]').count(),1);
  const modified=structuredClone(ids.groups);modified.license[0].post_config.accepted=['无'];
  await admin.request.post(configUrl,{form:{csrf,revision:'1',groups_json:JSON.stringify(modified)}});
  async function submit(p,value){
   await p.locator('select[name^="conditions"]').selectOption(value);
   for(const t of await p.locator('form.h5-form textarea:not([disabled]),form.h5-form input[type=text]').all())await t.fill('测试补充说明');
   const fields=await p.locator('input[type=radio]').evaluateAll(xs=>Object.fromEntries(xs.map(x=>[x.name,x.value])));
   const fieldsForm=await p.locator('form.h5-form').evaluate(f=>Object.fromEntries(new FormData(f)));
   const response=await p.request.post(await p.locator('form.h5-form').getAttribute('action').then(s=>new URL(s,p.url()).href),{form:{...fieldsForm,...fields}});const html=await response.text();if(!response.url().includes('step=done'))console.log('SUBMIT ERROR',html.match(/class="form-error"[^>]*>([^<]*)/g),Object.keys(fieldsForm));return html;
  }
  const failedHtml=await submit(old,'无');assert(failedHtml.includes('暂未符合本岗位基本条件'));assert(failedHtml.includes('岗位要求：有'));let state=fixture('inspect');assert.equal(state.results.length,1);assert.equal(state.results[0].qualification_status,'failed');assert(state.results[0].total_score>60);assert.equal(state.results[0].review_status,'first_reject');
  const fresh=await start(2);const passedHtml=await submit(fresh,'无');assert(passedHtml.includes('符合本岗位基本条件'));assert(!passedHtml.includes('暂未符合'));state=fixture('inspect');assert.equal(state.results[1].qualification_status,'passed');assert.equal(state.results[1].review_status,'first_pass');
  const numeric=await start(3,'乙');assert.equal(await numeric.locator('input[name="conditions[years]"]').count(),1);assert.equal(await numeric.locator('select[name="conditions[license]"]').count(),0);
  const fail=state.results[0];await admin.goto(base+'/index.php?page=talent&tab=unqualified');assert.equal(await admin.locator('a[href*="tab=unqualified"]').count(),0);assert(!(await admin.locator('body').innerText()).includes('岗位条件测试1'));
  await admin.request.post(base+'/index.php?page=talent&action=review',{form:{csrf,result_id:String(fail.id),stage:'first',op:'pass',current:'first_reject'}});assert.equal(fixture('inspect').results[0].review_status,'first_reject');
  const eligible=await (await admin.request.get(base+'/index.php?page=interviews&action=eligible_candidates')).json();assert(!eligible.some(r=>r.name==='岗位条件测试1'));assert(eligible.some(r=>r.name==='岗位条件测试2'));
  await admin.goto(base+`/index.php?page=preregister&answer_id=${fail.answer_id}`);assert((await admin.locator('.qualification-report').innerText()).includes('会计资格'));
  await admin.goto(configUrl);await admin.locator('.pc-card summary').first().click();
  await card.locator('[data-field=name]').fill('会计专业资格');await admin.getByRole('button',{name:'保存本岗位基本条件'}).click();await admin.waitForLoadState('networkidle');assert.equal(fixture('inspect').configs.find(c=>c.post_id===ids.posts[0]).revision,3);
  fs.mkdirSync('output',{recursive:true});
  for(const width of [1440,390]){await admin.setViewportSize({width,height:1000});await admin.locator('.pc-card').first().evaluate(e=>e.open=true);assert(await admin.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));await admin.screenshot({path:`output/post-conditions-${width}.png`,fullPage:true});}
  assert.deepEqual(errors,[]);assert.deepEqual(fixture('inspect').fk,[]);assert(!/Fatal error|Warning:|Uncaught/.test(logs),logs);
  console.log('PASS: independent configuration UI, session snapshots, high-score failure, fresh rule application, review/eligibility gates, numeric fields, reports, desktop/mobile');
 }finally{if(browser)await browser.close();server.kill();}
})().catch(e=>{console.error(e);process.exit(1)});
