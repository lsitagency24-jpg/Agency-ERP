// Applies the saved theme before first paint (served from our own origin; CSP forbids inline scripts).
try {
  var t = localStorage.getItem('lsit.theme');
  if (t === 'dark' || t === 'light') document.documentElement.setAttribute('data-theme', t);
  var l = localStorage.getItem('lsit.locale');
  if (l === 'bn' || l === 'en') document.documentElement.setAttribute('lang', l);
} catch (e) {}
