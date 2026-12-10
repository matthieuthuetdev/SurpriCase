<?php if (!empty($newsletterNotice)): ?><div class="alert alert-success" role="status"><?= $e($newsletterNotice) ?></div><?php endif ?>
<?php if (!empty($newsletterError)): ?><div class="alert alert-danger" role="alert"><?= $e($newsletterError) ?></div><?php endif ?>
<?php $introDays = range(1, 25); shuffle($introDays); ?>
<section class="hero-card p-4 p-md-5">
  <div class="row align-items-center g-4">
    <div class="col-lg-7">
      <p class="eyebrow">Une surprise à découvrir chaque jour</p>
      <h1 class="display-5 fw-bold mb-3">Transformez décembre en 25 petites attentions.</h1>
      <p class="lead text-secondary mb-4">SurpriCase vous permet de créer un calendrier de l’Avent numérique personnalisé. Écrivez un mot, ajoutez une photo dans les formules qui le permettent, puis partagez un lien privé avec la personne à qui vous l’offrez.</p>
      <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-love btn-lg" href="<?= $e($url('/inscription')) ?>">Créer mon calendrier</a>
        <a class="btn btn-outline-love btn-lg" href="<?= $e($url('/comment-ca-marche')) ?>">Découvrir le fonctionnement</a>
      </div>
      <p class="small text-secondary mt-3 mb-0">La création est disponible dès maintenant. Le paiement en ligne arrivera plus tard ; aucun débit n’est effectué.</p>
    </div>
    <div class="col-lg-5"><div class="intro-grid" aria-label="Aperçu d’un calendrier de l’Avent"><?php foreach ($introDays as $dayNumber): ?><div class="intro-tile <?= $dayNumber === 25 ? 'tile-star' : 'tile-'.(($dayNumber%5)+1) ?>"><?= $dayNumber === 25 ? '★' : $dayNumber ?></div><?php endforeach ?></div></div>
  </div>
</section>

<section class="mt-5" aria-labelledby="concept-title">
  <div class="text-center mx-auto mb-4" style="max-width:720px"><p class="eyebrow">Le concept</p><h2 class="h2" id="concept-title">Un cadeau personnel, préparé à votre rythme</h2><p class="text-secondary">Au lieu d’un cadeau à ouvrir d’un seul coup, votre proche découvre une attention à la fois. Vous préparez les cases, et le calendrier les dévoile au fil du mois de décembre.</p></div>
  <div class="row g-3">
    <div class="col-md-4"><article class="info-card h-100"><p class="eyebrow">01 · Composez</p><h2>Choisissez votre formule</h2><p>Définissez le nombre de calendriers, sélectionnez les options et indiquez les coordonnées de chaque destinataire.</p></article></div>
    <div class="col-md-4"><article class="info-card h-100"><p class="eyebrow">02 · Personnalisez</p><h2>Remplissez les cases</h2><p>Ajoutez vos messages et, selon la formule choisie, vos photos. Le cadeau du 25 décembre reste facultatif.</p></article></div>
    <div class="col-md-4"><article class="info-card h-100"><p class="eyebrow">03 · Offrez</p><h2>Partagez le lien privé</h2><p>Envoyez le lien unique à votre proche. Il pourra ouvrir les cases remplies au bon moment, depuis son téléphone ou son ordinateur.</p></article></div>
  </div>
</section>

<section class="hero-card p-4 p-md-5 mt-5">
  <div class="row align-items-center g-4"><div class="col-lg-8"><p class="eyebrow">Pour commencer</p><h2 class="h3">Créez votre premier calendrier</h2><p class="text-secondary mb-0">Inscrivez-vous avec votre adresse e-mail, choisissez une formule et retrouvez ensuite vos créations dans « Mes calendriers ».</p></div><div class="col-lg-4 text-lg-end"><a class="btn btn-love btn-lg" href="<?= $e($url('/offres')) ?>">Voir les formules</a></div></div>
</section>
