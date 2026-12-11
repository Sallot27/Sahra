<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="description" content="سهرة: ألعاب جماعية بالعربي. الشاشة الكبيرة للعرض، والجوالات للتحكم.">
<meta name="theme-color" content="#170f38">
<title>سهرة: ألعاب جماعية بالعربي</title>
<link rel="manifest" href="/manifest.webmanifest">
<link rel="apple-touch-icon" href="/img/app/apple-touch-icon.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="سهرة">
<meta property="og:type" content="website">
<meta property="og:site_name" content="سهرة">
<meta property="og:title" content="سهرة: ألعاب جماعية بالعربي 🎉">
<meta property="og:description" content="شاشة كبيرة للعرض، وكل واحد يلعب من جواله. افتح الرابط وادخل بالرمز.">
<meta property="og:image" content="{{ url('/img/app/og.jpg') }}">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:locale" content="ar_SA">
<meta name="twitter:card" content="summary_large_image">
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🎉</text></svg>">
<link rel="preload" href="/fonts/baloo-bhaijaan-2-arabic-700-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/fonts/lalezar-arabic-400-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/css/fonts.css?v={{ filemtime(public_path('css/fonts.css')) }}">
<link rel="stylesheet" href="/css/sahra.css?v={{ filemtime(public_path('css/sahra.css')) }}">
<link rel="stylesheet" href="/css/sahra-calm.css?v={{ filemtime(public_path('css/sahra-calm.css')) }}">
</head>
<body>
<div class="stagebg"></div>
<div id="themebg"></div>
<canvas id="fx"></canvas>
<div id="app"><div class="wrap narrow" id="root"></div></div>

<script nonce="{{ Vite::cspNonce() }}">
// a test bot (opened by the big screen with ?bot=1) keeps its own storage, so it never mixes with the big screen's
if (/[?&]bot=1(&|$)/.test(location.search)) {
  const mem = () => { const m = new Map(); return { getItem: k => m.has(k) ? m.get(k) : null, setItem: (k, v) => m.set(k, String(v)),
    removeItem: k => m.delete(k), clear: () => m.clear(), key: i => [...m.keys()][i] ?? null, get length() { return m.size } } };
  try { Object.defineProperty(window, 'localStorage', { value: mem(), configurable: true });
        Object.defineProperty(window, 'sessionStorage', { value: mem(), configurable: true }); } catch (e) {}
  window.__BOT = true;
}
</script>
<script nonce="{{ Vite::cspNonce() }}">window.SAHRA = @json($config);</script>
<script src="{{ \App\Support\Asset::js('sahra-art.js') }}"></script>
<script src="/js/vendor/pusher-8.4.0.min.js"></script>
<script src="/js/vendor/qrcode-1.4.4.js"></script>
<script src="{{ \App\Support\Asset::js('shakli-data.js') }}"></script>
<script src="/js/vendor/dicebear-lorelei.js"></script>
<script src="{{ \App\Support\Asset::js('pics-bank.js') }}"></script>
<script src="{{ \App\Support\Asset::js('pointless-bank.js') }}"></script>
<script src="{{ \App\Support\Asset::js('wheel-bank.js') }}"></script>
<script src="{{ \App\Support\Asset::js('taleb-bank.js') }}"></script>
<script src="{{ \App\Support\Asset::js('ikhtabir-bank.js') }}"></script>
<script src="{{ \App\Support\Asset::js('sahra-beta.js') }}"></script>
<script src="{{ \App\Support\Asset::js('sahra.js') }}"></script>
</body>
</html>
