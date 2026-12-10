(() => {
  const dialog = document.querySelector('.appendix-modal');
  if (!dialog) return;
  const form = dialog.querySelector('form');
  const type = form.elements.type;
  const options = form.elements.options;
  let opener=null,busy=false,continueData=null,restoreView=()=>{};const bank=document.querySelector('.appendix-library');
  function updateType() {
    const select = type.value === 'select';
    form.querySelector('[data-appendix-options]').hidden = !select;
    options.disabled = !select;
    options.required = select;
    if (!select) {
      options.removeAttribute('aria-invalid');
      options.closest('label').querySelectorAll('.field-error').forEach(el => el.remove());
    }
  }
  function show(data, button) {
    if(busy)return;restoreView=questionViewPosition();opener = button;
    form.reset();
    form.querySelectorAll('.form-error,.field-error').forEach(el => el.remove());
    form.querySelectorAll('[aria-invalid]').forEach(el => el.removeAttribute('aria-invalid'));
    for (const key of ['id','title','section','help','supplement','sort']) form.elements[key].value = data[key] ?? '';
    const values = JSON.parse(data.options_json || '[]');
    type.value = values.length ? 'select' : 'text';
    options.value = values.join('\n');
    form.elements.enabled.checked = Number(data.enabled) === 1;
    form.querySelector('[data-save-continue]').hidden = Number(data.id) > 0;
    dialog.querySelector('h2').textContent = Number(data.id) ? '编辑附录题目' : '新增附录题目';
    updateType();
    dialog.showModal();
    document.body.classList.add('appendix-dialog-open');
    dialog.querySelector('.appendix-modal-body').scrollTop = 0;
    form.elements.title.focus({preventScroll:true});
  }
  document.querySelectorAll('[data-appendix-create]').forEach(button => button.addEventListener('click', () => show({id:0,section:'',title:'',sort:'',enabled:0}, button)));
  bank.addEventListener('click',event=>{const button=event.target.closest('[data-appendix-edit]');if(button)show(JSON.parse(button.dataset.appendixEdit),button);});
  dialog.querySelectorAll('[data-appendix-close]').forEach(button => button.addEventListener('click', () => {if(!busy)dialog.close();}));
  dialog.addEventListener('close', () => {
    clearQuestionDraft(form); type.value = 'text'; updateType();
    const url = new URL(location.href); ['create','section','question'].forEach(key => url.searchParams.delete(key)); if(url.href!==location.href)history.replaceState(null, '', url);
    document.body.classList.remove('appendix-dialog-open');
    opener?.focus({preventScroll:true});restoreView();if(continueData){const data=continueData;continueData=null;show(data,null);}
  });
  dialog.addEventListener('cancel',event=>{if(busy)event.preventDefault();});
  function apply(result,id){updateQuestionBankRows(bank,result.html,'.appendix-library-row',row=>row.querySelector('input[name="id"]').value,id);bank.querySelector('header>span').textContent=`${result.count} 题`;}
  form.addEventListener('submit',async event=>{
    event.preventDefault();event.stopImmediatePropagation();if(busy||!form.reportValidity())return;
    busy=true;const buttons=[...form.querySelectorAll('button')],body=new FormData(form),again=event.submitter?.hasAttribute('data-save-continue');buttons.forEach(b=>b.disabled=true);
    try{apply(await questionBankRequest(form,body),body.get('id'));if(again)continueData={id:0,section:body.get('section'),title:'',sort:'',enabled:0};busy=false;dialog.close();showNotification('附录题目已保存');}
    catch(error){let notice=form.querySelector('.form-error');if(!notice){notice=document.createElement('p');notice.className='form-error';form.querySelector('.appendix-modal-body').prepend(notice);}notice.textContent=error.message;}
    finally{busy=false;buttons.forEach(b=>b.disabled=false);}
  },true);
  document.addEventListener('submit',event=>{
    const target=event.target;if(!target.closest('.appendix-row-actions'))return;
    event.preventDefault();event.stopImmediatePropagation();if(busy)return;
    const restore=questionViewPosition(),body=new FormData(target),deleting=target.action.includes('appendix_delete');
    const q=JSON.parse(target.closest('.appendix-library-row').querySelector('[data-appendix-edit]').dataset.appendixEdit);body.set('status',Number(q.enabled)===1?'0':'1');
    const run=async()=>{if(busy)return;busy=true;const buttons=[...bank.querySelectorAll('button')];buttons.forEach(b=>b.disabled=true);
      try{apply(await questionBankRequest(target,body),body.get('id'));showNotification(deleting?'附录题目已删除':'附录题目状态已更新');}catch(error){showNotification(error.message,'error');}finally{busy=false;buttons.forEach(b=>b.disabled=false);restore();}
    };
    if(deleting){if(document.querySelector('.confirm-overlay.open'))return;showConfirm({title:'删除附录题目',description:'确认删除此题？历史填写记录会保留。',actionLabel:'确认删除',onConfirm:run});}else run();
  },true);
  type.addEventListener('change', updateType);
  updateType();
  if (dialog.dataset.autoOpen === '1') {
    dialog.showModal();document.body.classList.add('appendix-dialog-open');
  }
  const preview = document.querySelector('.appendix-preview-modal');
  if (!preview) return;
  let previewOpener = null;
  const node = (tag, text, className) => {
    const element = document.createElement(tag);
    if (text !== undefined) element.textContent = text;
    if (className) element.className = className;
    return element;
  };
  bank.addEventListener('click',event=>{const button=event.target.closest('[data-appendix-preview]');if(!button)return;
    const question = JSON.parse(button.dataset.appendixPreview);
    const body = preview.querySelector('.appendix-preview-body');
    body.replaceChildren();
    body.append(node('h3', question.section, 'appendix-section'));
    if (Number(question.enabled) !== 1) body.append(node('p', '此题已停用，求职者当前不会看到。', 'appendix-preview-status'));
    const field = node('fieldset', undefined, 'appendix-item');
    const legend = node('legend', question.title);
    legend.append(node('small', '必填'));
    field.append(legend);
    if (question.help) field.append(node('p', question.help));
    const values = JSON.parse(question.options_json || '[]');
    if (values.length) {
      const choices = node('div', undefined, 'appendix-options');
      values.forEach(value => {
        const label = node('label');
        const input = node('input');
        input.type = 'radio';input.required = true;input.name = 'appendix-preview-answer';input.value = value;
        label.append(input, node('span', value));choices.append(label);
      });
      field.append(choices);
    } else {
      const input = node('textarea'); input.setAttribute('data-appendix-text', '');
      input.rows = 3;input.maxLength = 2000;input.required = true;
      input.placeholder = '请填写您的回答';
      input.setAttribute('aria-label', question.title);
      field.append(input);
    }
    if (question.supplement) {
      const label = node('label', question.supplement, 'appendix-note');
      const input = node('textarea'); input.setAttribute('data-appendix-text', '');
      input.rows = 2;input.maxLength = 2000;input.placeholder = '补充说明（选填）';
      label.append(input);field.append(label);
    }
    body.append(field);
    previewOpener = button;
    preview.showModal();body.scrollTop = 0;
    document.body.classList.add('appendix-dialog-open');
  });
  preview.querySelectorAll('[data-appendix-preview-close]').forEach(button => button.addEventListener('click', () => preview.close()));
  preview.addEventListener('close', () => {
    document.body.classList.remove('appendix-dialog-open');
    previewOpener?.focus({preventScroll:true});
  });
})();
