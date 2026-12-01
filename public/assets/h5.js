(() => {
  const mobiles = Array.isArray(window.__displayMobiles) ? window.__displayMobiles.map(String) : [];
  if (mobiles.length) {
    const resolve = (prefix, suffix) => mobiles.find(mobile => mobile.startsWith(prefix) && mobile.endsWith(suffix)) || '';
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT), nodes = []; let node;
    while ((node = walker.nextNode())) nodes.push(node);
    nodes.forEach(textNode => { const value = textNode.nodeValue; if (/\d{3}\s*\*{4}\s*\d{4}/.test(value)) textNode.nodeValue = value.replace(/(\d{3})\s*\*{4}\s*(\d{4})/g, (matched, prefix, suffix) => resolve(prefix, suffix) || matched); });
  }
  const brandIcon = document.querySelector('.h5-brand i'), brandName = document.querySelector('.h5-brand b');
  if (brandIcon) {
    const logo = document.createElement('img');
    logo.className = 'h5-wordmark'; logo.src = '/assets/sanqi-logo-alpha.png'; logo.alt = '3Q 三奇';
    brandIcon.replaceWith(logo);
  }
  if (brandName) brandName.textContent = '任职管理系统';
  document.querySelectorAll('.h5-form .checkline').forEach(field => field.remove());
  {
    const workYearLabels = {
      group_co_years: '集团公司工作年限',
      listed_co_years: '上市公司工作年限',
      private_co_years: '非上市公司工作年限'
    };
    Object.entries(workYearLabels).forEach(([field, text]) => {
      const label = document.querySelector(`.h5-form input[name="${field}"]`)?.closest('label');
      if (label?.firstChild?.nodeType === Node.TEXT_NODE) label.firstChild.nodeValue = text;
    });
  }

  const query = new URLSearchParams(window.location.search);
  const token = query.get('t');
  if (!token) return;

  if (query.get('m') === 'interview') {
    const loginForm = document.querySelector('form.interviewer.verify');
    if (loginForm && !loginForm.elements.mobile) {
      const description = loginForm.querySelector('h2 + p');
      if (description) description.textContent = '请输入您在本场面试名单中登记的姓名和手机号码';
      const mobileLabel = document.createElement('label');
      mobileLabel.textContent = '手机号码';
      const mobile = document.createElement('input');
      mobile.name = 'mobile';
      mobile.inputMode = 'numeric';
      mobile.pattern = '1[3-9]\\d{9}';
      mobile.maxLength = 11;
      mobile.autocomplete = 'tel';
      mobile.placeholder = '请输入 11 位手机号码';
      mobile.required = true;
      mobileLabel.append(mobile);
      loginForm.querySelector('.safe')?.before(mobileLabel);
      loginForm.querySelector('.safe').textContent = '✓ 姓名和手机号码将与本场面试官名单匹配';
      loginForm.querySelector('em')?.remove();
    }
  }

  // Only scoring fields use configured options; new profile fields remain free text.
  const assessmentForm = document.querySelector('form.h5-form');
  if (!assessmentForm) return;
  fetch(`/h5.php?m=condition_options&t=${encodeURIComponent(token)}`, { credentials: 'same-origin' })
    .then(response => response.ok ? response.json() : {})
    .then(options => {
      Object.entries(options || {}).forEach(([field, values]) => {
        if (!Array.isArray(values) || values.length === 0) return;
        let select = assessmentForm.querySelector(`select[name="${field}"]`);
        const input = assessmentForm.querySelector(`input[name="${field}"]`);
        if (!select && input) {
          select = document.createElement('select');
          select.name = input.name;
          select.required = input.required;
          select.setAttribute('aria-label', input.closest('label')?.firstChild?.textContent?.trim() || field);
          input.replaceWith(select);
        }
        if (!select) return;
        const selected = input?.value || select.value;
        select.replaceChildren();
        values.forEach(value => {
          const option = document.createElement('option');
          option.value = value;
          option.textContent = value;
          select.append(option);
        });
        if (values.includes(selected)) select.value = selected;
      });
    })
    .catch(() => {});
})();

(() => {
  const groups = document.querySelectorAll('.rating-stars');
  const refresh = group => {
    const radios = [...group.querySelectorAll('input[type="radio"]')];
    const selected = radios.findIndex(input => input.checked);
    radios.forEach((input, index) => input.closest('.rating-star').classList.toggle('lit', selected >= 0 && index <= selected));
    const answer = group.closest('.self-rating-question').querySelector('.rating-star-answer');
    answer.replaceChildren();answer.classList.toggle('selected', selected >= 0);
    if (selected < 0) { answer.textContent = '请选择符合程度'; return; }
    const prefix = document.createElement('span');prefix.textContent = '当前选择：';
    const value = document.createElement('strong');value.textContent = radios[selected].value;
    answer.append(prefix, value);
  };
  groups.forEach(group => { group.addEventListener('change', () => refresh(group)); refresh(group); });
  window.addEventListener('pageshow', () => groups.forEach(refresh));
})();

// Follow-up questions depend only on the selected scoring tier.
document.querySelectorAll('[data-condition-text]').forEach(box => {
  const form = box.closest('form'), select = form.elements.namedItem(`conditions[${box.dataset.conditionText}]`), input = box.querySelector('textarea');
  const config = JSON.parse(box.dataset.config);
  const sync = (clear = false) => {
    const key=config.ranges&&select.value!==''?(config.ranges.find(r=>Number(select.value)>=r.min&&(r.max==null||Number(select.value)<r.max))?.label||''):select.value;
    const question = config.tiers ? (config.tiers[key] || {}) : (key ? config : {});
    if (clear) { input.value = ''; input.setCustomValidity(''); box.querySelectorAll('.field-error').forEach(el => el.remove()); input.removeAttribute('aria-invalid'); }
    box.hidden = !question.question; input.disabled = !question.question; input.required = !!question.question && !!question.required;
    box.querySelector('[data-text-title]').textContent = question.question || '';
    box.querySelector('[data-text-hint]').textContent = question.required ? '必填' : '选填';
    box.querySelector('[data-text-required]').hidden = !question.required;
    box.classList.toggle('is-required', !!question.required);
  };
  select.addEventListener('change', () => sync(true)); sync();
});

// Bonus follow-ups belong to each checked bonus, independently of tier questions.
document.querySelectorAll('[data-bonus-choice]').forEach(choice=>{
 const box=choice.closest('.bonus-answer-item').querySelector('.bonus-text-answer');if(!box)return;
 const input=box.querySelector('textarea');
 const sync=()=>{box.hidden=!choice.checked;input.disabled=!choice.checked;input.required=choice.checked&&input.dataset.required==='1';if(!choice.checked){input.value='';input.setCustomValidity('');input.removeAttribute('aria-invalid');box.querySelectorAll('.field-error').forEach(el=>el.remove());}};
 choice.addEventListener('change',sync);sync();
});
