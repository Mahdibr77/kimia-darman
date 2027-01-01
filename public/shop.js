const root = document.documentElement;
const saved = localStorage.getItem('kimia-theme');
if (saved) root.dataset.theme = saved;
document.getElementById('theme')?.addEventListener('click', () => {
  root.dataset.theme = root.dataset.theme === 'dark' ? 'light' : 'dark';
  localStorage.setItem('kimia-theme', root.dataset.theme);
});
if (document.querySelector('[data-refresh]')) {
  setInterval(() => {
    if (!document.hidden && !document.querySelector('form:focus-within,details[open]')) location.reload();
  }, 60000);
}
