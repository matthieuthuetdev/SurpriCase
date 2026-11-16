<section class="hero-card p-4 p-md-5">
  <div class="row align-items-center g-4">
    <div class="col-lg-7">
      <p class="eyebrow">25 jours de petites attentions</p>
      <h1 class="display-5 fw-bold mb-3">Offrez un mois de beaux souvenirs.</h1>
      <p class="lead text-secondary mb-4">Créez un calendrier de l’Avent numérique avec un mot et une photo pour chaque jour, puis partagez votre lien privé avec la personne que vous aimez.</p>
      <a class="btn btn-love btn-lg" href="<?= $e($url('/inscription')) ?>">Créer mon calendrier</a>
      <a class="btn btn-outline-love btn-lg ms-sm-2 mt-2 mt-sm-0" href="<?= $e($url('/connexion')) ?>">J’ai déjà un compte</a>
    </div>
    <div class="col-lg-5"><div class="intro-grid" aria-label="Aperçu d’un calendrier de l’Avent"><?php for($i=1;$i<=25;$i++): ?><div class="intro-tile <?= $i === 25 ? 'tile-star' : 'tile-'.(($i%5)+1) ?>"><?= $i ?></div><?php endfor ?></div></div>
  </div>
</section>
<section class="row g-4 mt-4">
  <div class="col-md-4"><article class="info-card"><h2>Écrivez</h2><p>Ajoutez une phrase personnelle à chacune des 25 cases.</p></article></div>
  <div class="col-md-4"><article class="info-card"><h2>Illustrez</h2><p>Glissez une photo pour accompagner vos mots.</p></article></div>
  <div class="col-md-4"><article class="info-card"><h2>Partagez</h2><p>Envoyez un lien unique et laissez la magie opérer, jour après jour.</p></article></div>
</section>
