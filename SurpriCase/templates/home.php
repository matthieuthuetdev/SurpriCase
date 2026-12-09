<?php if (!empty($newsletterNotice)): ?><div class="alert alert-success" role="status"><?= $e($newsletterNotice) ?></div><?php endif ?>
<?php if (!empty($newsletterError)): ?><div class="alert alert-danger" role="alert"><?= $e($newsletterError) ?></div><?php endif ?>
<section class="lottery-event my-4" data-lottery-event data-status-url="<?= $e($url('/loterie/boite')) ?>" data-claim-url="<?= $e($url('/loterie/boite/{id}/recuperer')) ?>" data-token="<?= $e($token) ?>" aria-live="polite" hidden>
  <div class="lottery-event-copy">
    <p class="eyebrow mb-1">Le jeu des tickets de No&euml;l</p>
    <h2 class="h4 mb-2">Une bo&icirc;te surprise peut tomber !</h2>
    <p class="mb-0">Pour les comptes connect&eacute;s, le compte &agrave; rebours d&eacute;marre en arrivant sur cette page : la premi&egrave;re bo&icirc;te appara&icirc;t au hasard entre 22 min 30 s et 23 min apr&egrave;s votre arriv&eacute;e. Apr&egrave;s avoir actualis&eacute; la page, restez sur l'accueil jusqu'&agrave; la chute : si vous le quittez avant, cette bo&icirc;te sera perdue. Une bo&icirc;te d&eacute;j&agrave; apparue reste en bas de l'&eacute;cran jusqu'&agrave; ce que vous la r&eacute;cup&eacute;riez. Une nouvelle bo&icirc;te peut ensuite appara&icirc;tre chaque heure, jusqu'&agrave; cinq tickets. Le 25 d&eacute;cembre, un tirage au sort d&eacute;signera la personne qui gagnera le remboursement d'un calendrier.</p>
    <p class="small text-secondary mt-2 mb-0" data-lottery-progress></p>
  </div>
  <div class="lottery-box-stage" data-lottery-stage hidden>
    <div class="lottery-parachute" aria-hidden="true"><span></span><i></i><i></i><i></i><i></i><i></i></div>
    <button class="lottery-crate" type="button" data-lottery-open aria-label="Ouvrir la bo&icirc;te surprise"><span class="lottery-crate-mark">*</span><strong>?</strong><small>SurpriCase</small><span class="lottery-box-ticket-count" data-lottery-box-count>5 tickets</span></button>
  </div>
  <p class="lottery-login-hint" data-lottery-login hidden>Connectez-vous pour participer et conserver vos tickets jusqu&#39;au tirage. <a class="link-love" href="<?= $e($url('/connexion')) ?>">Se connecter</a> | <a class="link-love" href="<?= $e($url('/inscription')) ?>">Cr&eacute;er un compte</a></p>
</section>
<div class="lottery-confetti" data-lottery-confetti aria-hidden="true" hidden></div>
<div class="modal fade" id="lotteryWinModal" tabindex="-1" aria-labelledby="lotteryWinTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content lottery-win-modal"><div class="modal-header border-0"><button type="button" class="btn-close ms-auto" data-bs-dismiss="modal" aria-label="Fermer"></button></div><div class="modal-body text-center px-4 pb-4"><div class="lottery-win-icon" aria-hidden="true">&#127915;</div><p class="eyebrow mb-2">Une petite chance en plus</p><h2 class="h3" id="lotteryWinTitle">Bravo, vous avez remport&eacute; un ticket de loterie !</h2><p class="text-secondary mt-3">Conservez jusqu&#39;&agrave; cinq tickets. Le 25 d&eacute;cembre, un tirage au sort d&eacute;signera une personne qui gagnera le remboursement d&#39;un de ses calendriers.</p><button class="btn btn-love btn-lg mt-2" type="button" data-lottery-confirm>R&eacute;cup&eacute;rer mon ticket</button><p class="small text-danger mt-3 mb-0" data-lottery-error hidden></p></div></div></div></div>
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
