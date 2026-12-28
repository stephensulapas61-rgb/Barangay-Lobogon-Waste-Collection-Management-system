document.addEventListener('DOMContentLoaded', function () {
  const search = document.querySelector('[data-page-search], #sidebarPageSearch, #residentPageSearch');
  if (!search) {
    return;
  }

  const navigation = search.closest('.side-nav') || document.getElementById('sidebarNavList');
  if (!navigation) {
    return;
  }

  const links = navigation.querySelectorAll('.side-nav-link, .nav-link-item, .nav-item-link');
  const emptyMessage = navigation.querySelector('[data-page-search-empty]');

  search.addEventListener('input', function () {
    const query = search.value.trim().toLowerCase();
    let visibleLinks = 0;

    links.forEach(function (link) {
      const matches = link.textContent.trim().toLowerCase().includes(query);
      const item = link.closest('li') || link;
      item.style.display = matches ? '' : 'none';
      if (matches) {
        visibleLinks += 1;
      }
    });

    if (emptyMessage) {
      emptyMessage.hidden = visibleLinks > 0;
    }
  });
});
