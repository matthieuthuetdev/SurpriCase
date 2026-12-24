<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#9e3447">
  <title>404 · Cette page s’est cachée · SurpriCase</title>
  <style>
    :root{color-scheme:light;--red:#9e3447;--red-dark:#762638;--gold:#d9a441;--ink:#30282a;--muted:#70686a;--cream:#fffaf5;--line:#eadfe1}
    *{box-sizing:border-box}
    body{margin:0;min-height:100vh;display:grid;place-items:center;padding:1.25rem;background:radial-gradient(ellipse at 50% 0,#f8e8eb 0,transparent 55%),#fff;color:var(--ink);font-family:system-ui,-apple-system,"Segoe UI",sans-serif}
    .page{width:min(100%,760px);overflow:hidden;border:1px solid var(--line);border-radius:1.5rem;background:#fff;box-shadow:0 1.5rem 4rem #4a1d2917;text-align:center}
    .brand{display:flex;justify-content:center;align-items:center;min-height:94px;padding:1rem;background:var(--red)}
    .brand img{display:block;width:min(230px,70vw);max-height:72px;object-fit:contain}
    .content{padding:clamp(1.5rem,6vw,3.5rem)}
    .eyebrow{margin:0 0 .6rem;color:var(--red);font-size:.78rem;font-weight:800;letter-spacing:.13em;text-transform:uppercase}
    h1{max-width:610px;margin:0 auto 1rem;font-size:clamp(2rem,6vw,3.3rem);line-height:1.08;letter-spacing:-.04em}
    .copy{max-width:520px;margin:0 auto;color:var(--muted);font-size:1.08rem;line-height:1.7}
    .scene{position:relative;width:min(100%,400px);height:160px;margin:2rem auto 1.7rem;display:flex;align-items:flex-end;justify-content:center;gap:.65rem;padding-bottom:1rem}
    .scene:before{content:"";position:absolute;left:5%;right:5%;bottom:1rem;height:24px;border-radius:50%;background:#f8e8eb}
    .gift{position:relative;z-index:1;width:76px;height:80px;border:2px solid #fff;border-radius:.65rem .65rem .8rem .8rem;background:linear-gradient(145deg,#c44f60,var(--red));box-shadow:0 7px 15px #7626382e;animation:bob 2.8s ease-in-out infinite}
    .gift:nth-child(2){height:105px;background:linear-gradient(145deg,#e7bd68,#c48a27);animation-delay:.25s}
    .gift:nth-child(3){height:68px;background:linear-gradient(145deg,#e38b74,#b94c50);animation-delay:.5s}
    .gift:before{content:"";position:absolute;left:calc(50% - 5px);top:-2px;width:10px;height:calc(100% + 4px);background:#fff0d0;border-radius:4px}
    .gift:after{content:"";position:absolute;left:50%;top:-13px;width:35px;height:18px;transform:translateX(-50%);border:5px solid var(--gold);border-bottom:0;border-radius:25px 25px 0 0}
    .missing{position:absolute;z-index:2;left:50%;top:2px;transform:translateX(-50%) rotate(-5deg);padding:.48rem .9rem;border:1px dashed var(--red);border-radius:.75rem;background:#fff;color:var(--red);font-size:1.05rem;font-weight:900;box-shadow:0 5px 14px #30282a18}
    .actions{display:flex;flex-wrap:wrap;justify-content:center;align-items:center;gap:.8rem}
    .home{display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:.75rem 1.3rem;border:1px solid var(--red);border-radius:.75rem;background:var(--red);color:#fff;font-weight:750;text-decoration:none;transition:background .15s,transform .15s}
    .home:hover{transform:translateY(-2px);background:var(--red-dark)}
    .egg{width:44px;height:44px;border:1px solid #ead7b0;border-radius:50%;background:#fffaf0;color:#a87519;font-size:1.25rem;cursor:pointer;transition:transform .2s,box-shadow .2s}
    .egg:hover{transform:rotate(18deg) scale(1.1);box-shadow:0 0 0 5px #d9a44120}
    .secret{max-width:450px;margin:1rem auto 0;padding:.85rem 1rem;border:1px dashed #dfc079;border-radius:.8rem;background:#fffaf0;color:#76551a;line-height:1.55}
    .secret[hidden]{display:none}
    .footer{padding:1rem;border-top:1px solid var(--line);color:#8b8082;font-size:.82rem}
    @keyframes bob{0%,100%{translate:0 0}50%{translate:0 -7px}}
    @media(prefers-reduced-motion:reduce){*,*:before,*:after{animation-duration:.01ms!important;transition-duration:.01ms!important}}
  </style>
</head>
<body>
  <main class="page">
    <div class="brand"><img src="<?= $escape($logoUrl) ?>" alt="SurpriCase"></div>
    <section class="content" aria-labelledby="error-title">
      <p class="eyebrow">Erreur 404 · case introuvable</p>
      <h1 id="error-title">Oups… cette page s’est cachée dans le calendrier&nbsp;!</h1>
      <p class="copy">On a fouillé derrière le sapin, sous les rubans et même dans la boîte de chocolats. Rien&nbsp;! Le lutin a sûrement rangé cette adresse dans la mauvaise case.</p>
      <div class="scene" aria-hidden="true"><span class="missing">404</span><span class="gift"></span><span class="gift"></span><span class="gift"></span></div>
      <div class="actions">
        <a class="home" href="<?= $escape($homeUrl) ?>">Retour à l’accueil</a>
        <button class="egg" type="button" aria-label="Découvrir le petit secret" aria-expanded="false" title="Un petit secret se cache ici">✦</button>
      </div>
      <p class="secret" data-easter-egg hidden>Le lutin avoue qu’il a suivi l’odeur des biscuits. Il est perdu lui aussi. Ramenez-le à l’accueil&nbsp;!</p>
    </section>
    <footer class="footer">SurpriCase · v<?= $escape($appVersion) ?></footer>
  </main>
  <script>
    const egg = document.querySelector('.egg');
    const secret = document.querySelector('[data-easter-egg]');
    egg?.addEventListener('click', () => {
      const isOpen = egg.getAttribute('aria-expanded') === 'true';
      egg.setAttribute('aria-expanded', String(!isOpen));
      secret.hidden = isOpen;
    });
  </script>
</body>
</html>
