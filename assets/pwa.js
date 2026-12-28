if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
  });
}

let stavoInstallPrompt = null;
window.addEventListener('beforeinstallprompt', (event) => {
  event.preventDefault();
  stavoInstallPrompt = event;
  const button = document.getElementById('pwaInstallButton');
  if (button) button.hidden = false;
});

window.addEventListener('appinstalled', () => {
  stavoInstallPrompt = null;
  const button = document.getElementById('pwaInstallButton');
  if (button) button.hidden = true;
});

document.addEventListener('click', (event) => {
  const offlineReload = event.target instanceof Element ? event.target.closest('#offlineReloadButton') : null;
  if (offlineReload) window.location.reload();
  const target = event.target instanceof Element ? event.target.closest('#pwaInstallButton') : null;
  if (!target || !stavoInstallPrompt) return;
  stavoInstallPrompt.prompt();
  stavoInstallPrompt.userChoice.finally(() => {
    stavoInstallPrompt = null;
  });
});
