document.addEventListener('DOMContentLoaded',()=>{
 const form=document.getElementById('post-conditions-form');if(!form)return;
 const data=JSON.parse(document.getElementById('pc-data').textContent),root=document.getElementById('pc-rows');
 const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
 const id=()=>`local_${crypto.randomUUID().replaceAll('-','')}`;
 const input=(field,value,type='text',extra='')=>`<input data-field="${field}" type="${type}" value="${esc(value)}" ${extra}>`;
 const check=(field,value,text)=>`<label class="pc-check"><input data-field="${field}" type="checkbox" ${value?'checked':''}>${text}</label>`;
 function optionRow(row,config,question={}){
  let bounds={};try{bounds=JSON.parse(row.match_rule||'{}');}catch{}
  return `<div class="pc-option"><div class="pc-option-main"><label><span data-option-label>选项名称</span>${input('label',row.tier_label,'text','required maxlength="200"')}</label><label>分值${input('score',row.tier_value,'number','required min="0" max="1000000" step="any"')}</label>${check('accepted',(config.accepted||[]).includes(row.tier_label),'此选项合格')}<button type="button" data-action="remove-option" class="table-action">删除选项</button></div><div class="pc-number-only pc-option-main"><label>区间下限（含）${input('range-min',bounds.min??0,'number','min="0" step="any"')}</label><label>区间上限（不含；最后一个区间留空）${input('range-max',bounds.max??'','number','min="0" step="any"')}</label></div><details><summary>追问${question.question?'（已设置）':''}</summary><label>追问内容<textarea data-field="question" maxlength="500" rows="2">${esc(question.question||'')}</textarea></label>${check('question-required',question.required,'<span data-followup-label>选择此选项后必须填写追问</span>')}</details></div>`;
 }
 function bonusRow(key,b){return `<div class="pc-bonus" data-id="${esc(key)}"><label>加分条件${input('label',b.label,'text','required maxlength="200"')}</label><label>加分值${input('score',b.score||1,'number','min="0.01" max="50" step="0.01" required')}</label><label>追问${input('question',b.question||'','text','maxlength="500"')}</label>${check('required',b.required,'追问必填')}<button type="button" data-action="remove-bonus" class="table-action">删除</button></div>`;}
 function add(code,rows,open=false){
  const first=rows[0],c={enabled:true,required:true,must:false,type:'choice',accepted:[],min_inclusive:true,max_inclusive:true,...first.post_config};
  const el=document.createElement('details');el.className='panel pc-card';el.dataset.code=code;el.open=open;el._original=structuredClone(first);
  el.innerHTML=`<summary><b>${esc(first.dim_name)}</b><span class="pc-summary"></span></summary><div class="pc-card-body"><div class="pc-grid"><label>条件名称${input('name',first.dim_name,'text','required maxlength="200"')}</label><label>填写方式<select data-field="type"><option value="choice">选择选项</option><option value="number" ${c.type==='number'?'selected':''}>填写准确数值</option></select></label></div><div class="pc-switches">${check('enabled',c.enabled,'本岗位启用')}${check('required',c.required,'必须回答')}${check('must',c.must,'必须符合（不符合即不合格）')}<button type="button" data-action="up" class="table-action">↑ 上移</button><button type="button" data-action="down" class="table-action">↓ 下移</button><button type="button" data-action="remove" class="table-action pc-delete-condition">删除此条件</button></div><div class="pc-numeric-gate pc-grid"><label>填写单位${input('unit',c.unit||'','text','maxlength="10" placeholder="例如：年"')}</label><label>达标最低值${input('min',c.min??'','number','min="0" step="any"')}${check('min-inclusive',c.min_inclusive,'包含最低值')}</label><label>达标最高值${input('max',c.max??'','number','min="0" step="any"')}${check('max-inclusive',c.max_inclusive,'包含最高值')}</label></div><p class="pc-help"></p><div class="pc-options">${rows.map(r=>optionRow(r,c,first.text_question?.tiers?.[r.tier_label]||(!first.text_question?.tiers?first.text_question:{}))).join('')}</div><button type="button" data-action="add-option" class="btn secondary">＋ 添加选项</button><details class="pc-bonuses"><summary>额外加分项（不能抵消必达项不符合）</summary><div class="pc-bonus-list">${Object.entries(first.bonus_options||{}).map(([k,b])=>bonusRow(k,b)).join('')}</div><button type="button" data-action="add-bonus" class="btn secondary">＋ 添加加分项</button></details></div>`;
  root.append(el);refresh(el);
 }
 function field(el,key){return el.querySelector(`[data-field="${key}"]`);}
 function refresh(el){
  const numeric=field(el,'type').value==='number',must=field(el,'must').checked,enabled=field(el,'enabled').checked;
  el.classList.toggle('is-number',numeric);el.classList.toggle('is-must',must);el.classList.toggle('is-disabled',!enabled);
  if(must)field(el,'required').checked=true;field(el,'required').disabled=must;
  el.querySelector('summary>b').textContent=field(el,'name').value||'未命名条件';
  el.querySelector('.pc-summary').textContent=!enabled?'已停用':must?'必须符合':'普通计分';
  el.querySelectorAll('[data-option-label]').forEach(label=>label.textContent=numeric?'评分区间名称':'选项名称');
  el.querySelectorAll('[data-action=remove-option]').forEach(button=>button.textContent=numeric?'删除评分区间':'删除选项');
  el.querySelector('[data-action=add-option]').textContent=numeric?'＋ 添加评分区间':'＋ 添加选项';
  el.querySelectorAll('[data-followup-label]').forEach(label=>label.textContent=numeric?'填写数值落入此区间后必须填写追问':'选择此选项后必须填写追问');
  el.querySelector('.pc-help').textContent=numeric?'应聘者填写准确数值，系统按以下评分区间自动计分，无需选择区间。区间从 0 开始连续设置，最后一个区间上限留空；达标门槛独立于分值。':must?'请在下方勾选合格选项。应聘者选择其他选项即不合格，选项分值不影响此判断。':'每个选项可设置分值和追问；未设必须符合时，仅参与评分。';
 }
 for(const [code,rows] of Object.entries(data.groups))add(code,rows);
 let dirty=false;form.addEventListener('input',e=>{dirty=true;const el=e.target.closest('.pc-card');if(el)refresh(el);});
 root.addEventListener('click',e=>{const b=e.target.closest('[data-action]');if(!b)return;const el=b.closest('.pc-card');dirty=true;
  switch(b.dataset.action){
   case 'remove':el.remove();break;
   case 'up':if(el.previousElementSibling)root.insertBefore(el,el.previousElementSibling);break;
   case 'down':if(el.nextElementSibling)root.insertBefore(el.nextElementSibling,el);break;
   case 'add-option':el.querySelector('.pc-options').insertAdjacentHTML('beforeend',optionRow({tier_label:'',tier_value:0},{accepted:[]}));refresh(el);break;
   case 'remove-option':b.closest('.pc-option').remove();break;
   case 'add-bonus':el.querySelector('.pc-bonus-list').insertAdjacentHTML('beforeend',bonusRow(id(),{}));break;
   case 'remove-bonus':b.closest('.pc-bonus').remove();break;
  }
 });
 document.getElementById('pc-new').onclick=()=>{dirty=true;add(id(),[{dim_name:'新条件',dim_code:'',tier_label:'有',tier_value:1,category:'skills'},{tier_label:'无',tier_value:0}],true);root.lastElementChild.scrollIntoView({block:'start'});};
 document.getElementById('pc-import').onclick=()=>{const code=document.getElementById('pc-library').value;if(!code)return;if([...root.children].some(e=>e.dataset.code===code)){alert('该条件已在本岗位列表中，可展开编辑或重新启用。');return;}dirty=true;add(code,structuredClone(data.library[code]),true);root.lastElementChild.scrollIntoView({block:'start'});};
 form.addEventListener('invalid',e=>{for(let parent=e.target.parentElement;parent&&parent!==form;parent=parent.parentElement)if(parent.tagName==='DETAILS')parent.open=true;},true);
 let busy=false;
 form.addEventListener('submit',async e=>{
  e.preventDefault();e.stopImmediatePropagation();if(busy)return;if(!form.reportValidity())return;const restore=questionViewPosition();
  try{
   const groups={};
   for(const el of root.children){
    const get=k=>field(el,k).value,checked=k=>field(el,k).checked;
    const cfg={enabled:checked('enabled'),required:checked('required'),must:checked('must'),type:get('type'),accepted:[],min:get('min'),max:get('max'),unit:get('unit'),min_inclusive:checked('min-inclusive'),max_inclusive:checked('max-inclusive')},tiers={},bonuses={};
    const rows=[...el.querySelectorAll('.pc-option')].map(row=>{const val=k=>field(row,k).value,label=val('label').trim();if(field(row,'accepted').checked)cfg.accepted.push(label);if(val('question').trim())tiers[label]={question:val('question').trim(),required:field(row,'question-required').checked};return {dim_name:get('name'),category:el._original.category||'skills',tier_label:label,tier_value:val('score'),match_rule:JSON.stringify({min:val('range-min'),max:val('range-max')})};});
    if(!rows.length)throw new Error(get('name')+(cfg.type==='number'?'至少需要一个评分区间':'至少需要一个选项'));
    for(const b of el.querySelectorAll('.pc-bonus'))bonuses[b.dataset.id]={label:field(b,'label').value,score:field(b,'score').value,question:field(b,'question').value,required:field(b,'required').checked};
    rows[0].post_config=cfg;rows[0].text_question={tiers};rows[0].bonus_options=bonuses;groups[el.dataset.code]=rows;
   }
   form.elements.groups_json.value=JSON.stringify(groups);busy=true;const body=new FormData(form);form.setAttribute('inert','');
   const result=await questionBankRequest(form,body);form.elements.revision.value=result.revision;dirty=false;document.getElementById('pc-error').hidden=true;document.querySelector('.pc-intro b').textContent=`已独立配置 · 版本 ${result.revision}`;showNotification('本岗位基本条件已保存');
  }catch(error){e.preventDefault();const note=document.getElementById('pc-error');note.hidden=false;note.textContent=error.message;}finally{busy=false;form.removeAttribute('inert');restore();}
 },true);
 window.addEventListener('beforeunload',e=>{if(dirty){e.preventDefault();e.returnValue='';}});
});
