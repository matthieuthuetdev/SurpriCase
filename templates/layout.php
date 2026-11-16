<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#9e3447">
  <title><?= isset($title) ? $e($title).' · ' : '' ?>SuurpriCase</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="<?= $e($url('/styles/app.css')) ?>" rel="stylesheet">
  <link href="<?= $e($url('/styles/shop.css')) ?>" rel="stylesheet">
  <link href="<?= $e($url('/styles/recipient.css')) ?>" rel="stylesheet">
  <link href="<?= $e($url('/styles/orders.css')) ?>" rel="stylesheet">
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark site-nav">
  <div class="container">
    <a class="navbar-brand fw-semibold" href="<?= $e($url('/')) ?>">SuurpriCase</a>
    <button class="navbar-toggler text-white" type="button" data-bs-toggle="collapse" data-bs-target="#mainMenu" aria-controls="mainMenu" aria-expanded="false" aria-label="Ouvrir le menu">Menu</button>
    <div class="collapse navbar-collapse" id="mainMenu">
      <ul class="navbar-nav ms-auto align-items-lg-center gap-lg-2">
        <li class="nav-item"><a class="nav-link" href="<?= $e($url('/')) ?>">Accueil</a></li>
        <?php if ($loggedIn): ?>
          <li class="nav-item"><a class="nav-link" href="<?= $e($url('/tableau-de-bord')) ?>">Mes calendriers</a></li>
          <li class="nav-item"><a class="nav-link" href="<?= $e($url('/offres')) ?>">Acheter un calendrier</a></li>
          <li class="nav-item"><form action="<?= $e($url('/deconnexion')) ?>" method="post" class="d-inline"><input type="hidden" name="_token" value="<?= $e($token) ?>"><button class="nav-link btn btn-link border-0">Se déconnecter</button></form></li>
        <?php else: ?>
          <li class="nav-item"><a class="nav-link" href="<?= $e($url('/inscription')) ?>">S’inscrire</a></li>
          <li class="nav-item"><a class="nav-link" href="<?= $e($url('/connexion')) ?>">Se connecter</a></li>
          <li class="nav-item"><a class="nav-link" href="<?= $e($url('/newsletter')) ?>">Newsletter</a></li>
        <?php endif; ?>
      </ul>
    </div>
  </div>
</nav>
<main class="container py-5"><?= $body ?></main>
<footer class="border-top py-4 mt-5"><div class="container small text-secondary">Un calendrier à partager, une attention chaque jour.</div></footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= $e($url('/scripts/app.js')) ?>" defer></script>
</body>
</html>
