<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#9e3447">
  <title><?= isset($title) ? $e($title).' · ' : '' ?>SurpriCase</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="<?= $e($url('/styles/app.css')) ?>" rel="stylesheet">
  <link href="<?= $e($url('/styles/shop.css')) ?>" rel="stylesheet">
  <link href="<?= $e($url('/styles/recipient.css')) ?>" rel="stylesheet">
  <link href="<?= $e($url('/styles/orders.css')) ?>" rel="stylesheet">
  <link href="<?= $e($url('/styles/lottery.css')) ?>?v=<?= $e($appVersion) ?>" rel="stylesheet">
</head>
<body>
<?php if (!empty($supportControl)): ?><div class="alert alert-danger rounded-0 mb-0 d-flex flex-wrap justify-content-between align-items-center gap-2"><div><strong>Mode contrôle de compte actif</strong> · vous consultez le compte de <?= $e($supportControl['target_first_name'].' '.$supportControl['target_last_name']) ?>. Les pages et actions sont journalisées, sans enregistrer le contenu des champs.</div><form method="post" action="<?= $e($url('/administration/controle/arreter')) ?>"><input type="hidden" name="_token" value="<?= $e($token) ?>"><button class="btn btn-sm btn-dark" type="submit">Arrêter le contrôle</button></form></div><?php endif ?>
<?php if (empty($hideSiteChrome)): ?>
<nav class="navbar navbar-expand-lg navbar-dark site-nav">
  <div class="container">
    <a class="navbar-brand" href="<?= $e($url('/')) ?>" aria-label="SurpriCase — accueil"><img class="site-logo" src="<?= $e($url('/images/logo.png')) ?>" alt="SurpriCase"></a>
    <button class="navbar-toggler text-white" type="button" data-bs-toggle="collapse" data-bs-target="#mainMenu" aria-controls="mainMenu" aria-expanded="false" aria-label="Ouvrir le menu">Menu</button>
    <div class="collapse navbar-collapse" id="mainMenu">
      <ul class="navbar-nav ms-auto align-items-lg-center gap-lg-2">
        <li class="nav-item"><a class="nav-link" href="<?= $e($url('/')) ?>">Accueil</a></li>
        <?php if ($loggedIn): ?>
          <li class="nav-item"><a class="nav-link" href="<?= $e($url('/tableau-de-bord')) ?>">Mes calendriers</a></li>
          <li class="nav-item"><a class="nav-link" href="<?= $e($url('/calendriers-recus')) ?>">Mes calendriers reçus</a></li>
          <li class="nav-item"><a class="nav-link" href="<?= $e($url('/mon-compte')) ?>">Mon compte</a></li>
          <?php if ($layoutIsNewsletterAdmin): ?><li class="nav-item"><a class="nav-link" href="<?= $e($url('/administration/newsletter')) ?>">Administration</a></li><?php endif ?>
          <li class="nav-item"><a class="nav-link" href="<?= $e($url('/offres')) ?>">Acheter un calendrier</a></li>
          <li class="nav-item"><form action="<?= $e($url('/deconnexion')) ?>" method="post" class="d-inline"><input type="hidden" name="_token" value="<?= $e($token) ?>"><button class="nav-link btn btn-link border-0" type="submit">Se déconnecter</button></form></li>
        <?php else: ?>
          <li class="nav-item"><a class="nav-link" href="<?= $e($url('/inscription')) ?>">S’inscrire</a></li>
          <li class="nav-item"><a class="nav-link" href="<?= $e($url('/connexion')) ?>">Se connecter</a></li>
        <?php endif ?>
      </ul>
    </div>
  </div>
</nav>
<?php endif ?>
<main class="container py-5"><?= $body ?>
<?php if ($loggedIn): ?>
  <div data-lottery-event data-status-url="<?= $e($url('/loterie/boite')) ?>" data-claim-url="<?= $e($url('/loterie/boite/{id}/recuperer')) ?>" data-token="<?= $e($token) ?>" data-lottery-preview="<?= $layoutIsNewsletterAdmin ? '1' : '0' ?>" hidden></div>
  <span class="lottery-box-stage" data-lottery-stage hidden><button class="lottery-ticket-sticker" type="button" data-lottery-open aria-label="Ticket de loterie"><span class="lottery-ticket-icon" aria-hidden="true">&#127915;</span><span>Ticket de loterie</span></button><span class="lottery-sticker-hint" data-lottery-sticker-hint hidden></span></span>
  <div class="lottery-confetti" data-lottery-confetti aria-hidden="true" hidden></div>
  <div class="modal fade" id="lotteryWinModal" tabindex="-1" aria-labelledby="lotteryWinTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content lottery-win-modal"><div class="modal-header border-0"><button type="button" class="btn-close ms-auto" data-bs-dismiss="modal" aria-label="Fermer"></button></div><div class="modal-body text-center px-4 pb-4"><div class="lottery-win-icon" aria-hidden="true">&#127915;</div><p class="eyebrow mb-2">Une petite chance en plus</p><h2 class="h3" id="lotteryWinTitle">Bravo, vous avez remport&eacute; un ticket de loterie !</h2><p class="text-secondary mt-3"><span data-lottery-chance-copy>&Agrave; chaque nouvelle page, vos chances de trouver un ticket diminuent au fil de vos gains.</span> Certains sont bien coll&eacute;s : maintenez votre doigt ou le clic quelques instants pour les d&eacute;coller. Vous pouvez gagner jusqu&#39;&agrave; cinq tickets. Le 25 d&eacute;cembre, une personne tir&eacute;e au sort gagnera une belle surprise !</p><p class="small text-secondary" data-lottery-preview-note hidden>Aper&ccedil;u administrateur : aucun ticket ne sera ajout&eacute; au compte.</p><button class="btn btn-love btn-lg mt-2" type="button" data-lottery-confirm>R&eacute;cup&eacute;rer mon ticket</button><p class="small text-danger mt-3 mb-0" data-lottery-error hidden></p></div></div></div></div>
<?php endif ?>
</main>
<?php if (empty($hideSiteChrome)): ?>
<footer class="border-top py-4 mt-5"><div class="container"><div class="row g-4 align-items-end"><div class="col-lg-4"><p class="eyebrow mb-1">SurpriCase</p><p class="small text-secondary mb-0">Un calendrier à partager, une attention chaque jour.</p></div><div class="col-lg-3"><h2 class="h6">Besoin d’aide&nbsp;?</h2><a href="<?= $e($url('/comment-ca-marche')) ?>">Comment ça marche&nbsp;?</a></div><div class="col-lg-5"><h2 class="h6">Recevoir les nouvelles de SurpriCase</h2>
<?php if ($loggedIn && $layoutNewsletterSubscribed): ?>
  <span class="small text-secondary">Vous êtes inscrit(e) avec <?= $e($layoutEmail) ?> · <a class="link-secondary" href="<?= $e($url('/mon-compte#newsletter')) ?>">Gérer mes préférences</a></span>
<?php elseif ($loggedIn): ?>
  <form method="post" action="<?= $e($url('/newsletter')) ?>" class="d-flex flex-wrap gap-2"><input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="email" value="<?= $e($layoutEmail) ?>"><button class="btn btn-sm btn-love" type="submit">M’inscrire à la newsletter</button></form>
<?php else: ?>
  <form method="post" action="<?= $e($url('/newsletter')) ?>" class="d-flex flex-wrap gap-2"><input type="hidden" name="_token" value="<?= $e($token) ?>"><label class="visually-hidden" for="footer-newsletter-email">Adresse e-mail</label><input class="form-control form-control-sm" style="max-width:280px" id="footer-newsletter-email" type="email" name="email" placeholder="Votre adresse e-mail" required><button class="btn btn-sm btn-love" type="submit">M’inscrire</button></form>
<?php endif ?></div></div><div class="d-flex flex-wrap justify-content-end align-items-center gap-2 mt-4 pt-3 border-top"><a class="small text-secondary text-decoration-none" href="<?= $e($url('/changelog')) ?>">v<?= $e($appVersion) ?> · Journal des modifications</a></div></div></footer>
<?php endif ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= $e($url('/scripts/app.js')) ?>?v=<?= $e($appVersion) ?>" defer></script>
<script>
(() => {
  const endpoint = <?= json_encode($url('/maintenance/status'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  const recipientPrefix = <?= json_encode($url('/cadeau/'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  let navigating = false;
  async function checkMaintenance() {
    try {
      const response = await fetch(endpoint, {cache: 'no-store', headers: {'Accept': 'application/json'}});
      const status = await response.json();
      const viewingRecipientCalendar = window.location.pathname.startsWith(recipientPrefix);
      if (status.maintenance && !status.bypassed && !(status.allowRecipients && viewingRecipientCalendar) && !navigating) {
        navigating = true;
        window.location.reload();
        return;
      }
    } catch (error) {}
    window.setTimeout(checkMaintenance, 5000);
  }
  window.setTimeout(checkMaintenance, 2500);
})();
</script>
</body>
</html>
