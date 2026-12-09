document.addEventListener('DOMContentLoaded', () => {
  const dialog = document.getElementById('professional-preview-dialog');
  if (!dialog) return;
  const frame = dialog.querySelector('[data-professional-preview-content]');
  let trigger, observer;
  document.addEventListener('click', event => {
    const button = event.target.closest('[data-professional-preview]');
    if (!button) return;
    event.preventDefault();
    const template = document.getElementById(`professional-preview-${button.dataset.professionalPreview}`);
    if (!template) return;
    trigger = button;
    dialog.querySelector('[data-preview-post]').textContent = template.dataset.post;
    dialog.querySelector('[data-preview-type]').textContent = template.dataset.type;
    dialog.querySelector('[data-preview-score]').textContent = `${template.dataset.score} 分`;
    observer?.disconnect();
    const styles = [...document.querySelectorAll('link[rel="stylesheet"]')].filter(link => /\/(app|extra)\.css/.test(link.href)).map(link => link.outerHTML).join('');
    frame.srcdoc = `<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${styles}<style>html,body{margin:0;background:#f5f7fb}.h5-body .h5{min-height:0;box-shadow:none;display:flow-root}.h5-card{margin-top:16px}</style></head><body class="h5-body"><main class="h5"><section class="h5-card h5-form">${template.innerHTML}</section></main></body></html>`;
    dialog.showModal();
    document.body.classList.add('professional-preview-open');
    dialog.querySelector('.professional-preview-body').scrollTop = 0;
    dialog.querySelector('[data-professional-preview-close]').focus();
  });
  frame.addEventListener('load', () => {
    if (!dialog.open) return;
    const doc = frame.contentDocument, main = doc?.querySelector('main');
    if (!main) return;
    observer?.disconnect();
    observer = new ResizeObserver(() => { frame.style.height = `${Math.ceil(main.getBoundingClientRect().height) + 2}px`; });
    observer.observe(main);
    doc.addEventListener('keydown', event => { if (event.key === 'Escape') { event.preventDefault(); dialog.close(); } });
    doc.addEventListener('change', event => {
      const group = event.target.closest('.rating-stars');
      if (!group) return;
      const inputs = [...group.querySelectorAll('input')], selected = inputs.findIndex(input => input.checked);
      inputs.forEach((input, i) => input.closest('.rating-star').classList.toggle('lit', selected >= 0 && i <= selected));
      const answer = main.querySelector('.rating-star-answer');
      answer.classList.add('selected');answer.replaceChildren();
      const prefix=doc.createElement('span');prefix.textContent='当前选择：';
      const value=doc.createElement('strong');value.textContent=inputs[selected].value;answer.append(prefix,value);
    });
  });
  dialog.querySelectorAll('[data-professional-preview-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
  dialog.addEventListener('close', () => {
    observer?.disconnect();frame.srcdoc='';frame.style.height='';
    document.body.classList.remove('professional-preview-open');trigger?.focus();
  });
});
