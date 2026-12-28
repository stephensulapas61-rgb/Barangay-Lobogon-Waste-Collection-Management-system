(function () {
  const script = document.currentScript;
  if (!script) {
    return;
  }

  const endpoint = script.dataset.syncUrl;
  let revision = script.dataset.syncRevision;
  let hasUnsavedChanges = false;

  if (!endpoint || !revision) {
    return;
  }

  document.addEventListener('input', function (event) {
    if (event.target.closest('form')) {
      hasUnsavedChanges = true;
    }
  });
  document.addEventListener('change', function (event) {
    if (event.target.closest('form')) {
      hasUnsavedChanges = true;
    }
  });
  document.addEventListener('submit', function () {
    hasUnsavedChanges = false;
  });

  async function checkForUpdates() {
    if (document.hidden) {
      return;
    }

    try {
      const response = await fetch(endpoint, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        cache: 'no-store'
      });
      if (!response.ok) {
        throw new Error('Live update check failed with HTTP ' + response.status);
      }

      const data = await response.json();
      if (String(data.revision) !== revision) {
        if (!hasUnsavedChanges && !document.querySelector('.modal.show, dialog[open]')) {
          window.location.reload();
          return;
        }
      }
    } catch (error) {
      console.error(error);
    }
  }

  window.setInterval(checkForUpdates, 15000);
})();
