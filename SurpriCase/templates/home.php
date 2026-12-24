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
      <p class="small text-secondary mt-3 mb-0">La création est disponible dès maintenant et le paiement en ligne est actif.</p>
    </div>
    <div class="col-lg-5"><div class="intro-grid" aria-label="Aperçu d’un calendrier de l’Avent"><?php foreach ($introDays as $dayNumber): ?><div class="intro-tile <?= $dayNumber === 25 ? 'tile-star' : 'tile-'.(($dayNumber%5)+1) ?>"><?= $dayNumber === 25 ? '★' : $dayNumber ?></div><?php endforeach ?></div></div>
  </div>
</section>

<section class="lottery-event mt-4" data-lottery-draw data-state-url="<?= $e($url('/loterie/tirage').'?v='.$appVersion) ?>" data-status="<?= $e($lotteryDrawState['status'] ?? 'upcoming') ?>" data-scheduled-at="<?= $e($lotteryDrawState['scheduledAtIso'] ?? '') ?>" aria-labelledby="lottery-draw-title">
  <div class="lottery-event-copy">
    <p class="eyebrow mb-1">Grand tirage SurpriCase</p>
    <h2 class="h3 mb-2" id="lottery-draw-title">La grande roue du tirage</h2>
    <p class="mb-0" data-lottery-message>
      <?php if (($lotteryDrawState['status'] ?? 'upcoming') === 'finished'): ?>Le tirage est terminé.<?php else: ?>Le tirage commence dans <strong data-lottery-countdown>--:--:--</strong><?php endif ?>
    </p>
  </div>
  <div class="lottery-wheel-wrap" data-lottery-wheel-wrap <?= ($lotteryDrawState['status'] ?? 'upcoming') === 'upcoming' ? 'hidden' : '' ?> aria-live="polite">
    <div class="lottery-wheel-pointer" aria-hidden="true"></div>
    <div class="lottery-wheel" data-lottery-wheel role="img" aria-label="Roue du tirage au sort"></div>
    <div class="lottery-wheel-hub" aria-hidden="true">★</div>
  </div>
  <p class="lottery-wheel-result mb-0" data-lottery-result <?= ($lotteryDrawState['status'] ?? 'upcoming') !== 'finished' ? 'hidden' : '' ?>></p>
</section>

<section class="chest-card mt-4" id="coffre" data-chest data-start-url="<?= $e($url('/coffre/tenter')) ?>" data-submit-url="<?= $e($url('/coffre/verifier')) ?>" data-token="<?= $e($token) ?>" data-logged-in="<?= !empty($chestState['isLoggedIn']) ? '1' : '0' ?>" data-excluded="<?= !empty($chestState['excluded']) ? '1' : '0' ?>" data-failed="<?= (int) ($chestState['failedAttempts'] ?? 0) ?>" data-attempt-seconds="<?= (int) ($chestState['attemptSeconds'] ?? 0) ?>" data-lock-seconds="<?= (int) ($chestState['lockSeconds'] ?? 0) ?>" data-solved="<?= !empty($chestState['solved']) ? '1' : '0' ?>">
  <div class="chest-illustration" aria-hidden="true"><div class="chest-lid"></div><div class="chest-body"><span class="chest-lock"></span></div><span class="chest-glow"></span></div>
  <div class="chest-content"><p class="eyebrow">Nouvelle énigme</p><h2 class="h3">Un coffre mystérieux est apparu</h2><p class="text-secondary">Des petits papiers peuvent apparaître au fil de votre visite. Ouvrez-les pour découvrir le code complet, puis tentez d’ouvrir le coffre.</p>
    <?php if (!empty($chestState['drawn'])): ?><p class="alert alert-secondary mb-0">Le tirage est terminé. Merci d’avoir participé !</p>
    <?php elseif (!empty($chestState['solved'])): ?><p class="alert alert-info mb-0"><?= !empty($chestState['excluded']) ? 'Code reconnu. Ce compte ne participe pas au tirage.' : 'Vous avez déjà ouvert le coffre avec ce compte.' ?></p>
    <?php elseif (!empty($chestState['lockSeconds'])): ?><p class="alert alert-warning mb-0" data-chest-lock>Le coffre est verrouillé pour ce compte pendant <strong data-chest-lock-time></strong>.</p>
    <?php elseif (empty($chestState['isLoggedIn'])): ?><a class="btn btn-love btn-lg" href="<?= $e($url('/connexion')) ?>">Connectez-vous pour tenter d’ouvrir le coffre</a>
    <?php else: ?><button class="btn btn-love btn-lg" type="button" data-chest-start <?= !empty($chestState['attemptSeconds']) ? 'hidden' : '' ?>>Tenter d’ouvrir le coffre</button><div class="mt-3" data-chest-form-wrap <?= empty($chestState['attemptSeconds']) ? 'hidden' : '' ?>><p class="mb-2">Il vous reste <strong data-chest-timer><?= (int) ($chestState['attemptSeconds'] ?? 30) ?></strong> secondes pour saisir le code.</p><form class="d-flex flex-wrap gap-2" data-chest-form><label class="visually-hidden" for="chest-code">Code à quatre chiffres</label><input class="form-control chest-code-input" id="chest-code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{4}" maxlength="4" placeholder="Code à 4 chiffres" required><button class="btn btn-love" type="submit">Ouvrir</button></form></div><p class="small text-danger mt-2 mb-0" data-chest-message aria-live="polite"></p><?php endif ?>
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
