const root = document.documentElement;
let saved;
try { saved = localStorage.getItem('kimia-theme'); } catch {}
if (saved) root.dataset.theme = saved;
document.getElementById('theme')?.addEventListener('click', () => {
  root.dataset.theme = root.dataset.theme === 'dark' ? 'light' : 'dark';
  try { localStorage.setItem('kimia-theme', root.dataset.theme); } catch {}
});
if (document.querySelector('[data-refresh]')) {
  setInterval(() => {
    if (!document.hidden && !document.querySelector('form:focus-within,details[open]')) location.reload();
  }, document.querySelector('[data-jobs]') ? 5000 : 60000);
}
document.querySelector('#scan')?.addEventListener('input', event => {
  const code = /^KD-([0-9]+)$/.exec(event.target.value.trim());
  if (!code) return;
  document.querySelectorAll('select[name="id"]').forEach(select => {
    if ([...select.options].some(option => option.value === code[1])) select.value = code[1];
  });
});

document.querySelectorAll('.price-editor').forEach(editor => {
  const mode = editor.querySelector('[name=price_mode]');
  const retail = editor.querySelector('[name=retail]');
  const text = editor.querySelector('[name=price_text]');
  function syncPriceFields() {
    const custom = mode.value === 'text';
    editor.querySelector('[data-amounts]').hidden = custom;
    editor.querySelector('[data-caption]').hidden = !custom;
    editor.querySelectorAll('[data-amounts] input').forEach(input => input.disabled = custom);
    retail.min = '1';
    retail.required = !custom;
    text.disabled = !custom;
    text.required = custom;
  }
  mode.addEventListener('change', syncPriceFields);
  syncPriceFields();
});
