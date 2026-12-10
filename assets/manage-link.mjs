export function redeemManagementLink({ hash, pathname, search, href, history, fetch, replace }) {
  const match = hash.match(/^#manage=([A-Za-z0-9_-]+)$/);
  if (!match) return false;

  const token = match[1];
  history.replaceState(null, '', pathname + search);
  const form = new URLSearchParams({ action: 'redeem', token });
  const redeemPath = new URL('index.php', href).pathname;

  fetch(redeemPath, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
    body: form.toString(),
  })
    .then((response) => {
      if (!response.ok) throw new Error('Link ungültig');
      return response.json();
    })
    .then((data) => {
      if (!data.ok) throw new Error('Link konnte nicht bestätigt werden');
      replace(new URL('manage.php', href).pathname);
    })
    .catch(() => {
      replace(new URL('manage.php', href).pathname + '?invalid=1');
    });

  return true;
}

if (typeof window !== 'undefined') {
  redeemManagementLink({
    hash: window.location.hash,
    pathname: window.location.pathname,
    search: window.location.search,
    href: window.location.href,
    history,
    fetch,
    replace: (url) => window.location.replace(url),
  });
}
