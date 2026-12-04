<?php $register = $mode === 'register'; ?>
<div class="row justify-content-center"><div class="col-md-7 col-lg-5"><section class="form-card">
  <p class="eyebrow"><?= $register ? 'Votre calendrier commence ici' : 'Ravi de vous revoir' ?></p>
  <h1 class="h2 mb-3"><?= $register ? 'Créer un compte' : 'Se connecter' ?></h1>
  <p class="text-secondary">Un code temporaire vous sera envoyé par e-mail. Aucun mot de passe à retenir.</p>
  <?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e($error) ?></div><?php endif ?>
  <?php if (!empty($notice)): ?><div class="alert alert-success"><?= $e($notice) ?></div><?php endif ?>
  <form method="post" action="<?= $e($url(!empty($sent) ? '/connexion' : ($register ? '/inscription' : '/connexion'))) ?>" class="vstack gap-3">
    <input type="hidden" name="_token" value="<?= $e($token) ?>">
    <?php if ($register && empty($sent)): ?>
      <div><label class="form-label" for="first">Prénom</label><input class="form-control" id="first" name="first_name" autocomplete="given-name" required></div>
      <div><label class="form-label" for="last">Nom</label><input class="form-control" id="last" name="last_name" autocomplete="family-name" required></div>
      <div class="form-check"><input class="form-check-input" type="checkbox" id="newsletter-opt-in" name="newsletter_opt_in" value="1"><label class="form-check-label" for="newsletter-opt-in">Recevoir les nouveautés de SurpriCase par e-mail.</label></div>
    <?php endif ?>
    <?php if (!empty($sent)): ?>
      <p class="small text-secondary mb-0">Code envoyé à <strong><?= $e($email ?? '') ?></strong>.</p>
      <input type="hidden" name="email" value="<?= $e($email ?? '') ?>">
      <div><label class="form-label" for="code">Code à 6 chiffres</label><input class="form-control" id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus></div>
    <?php else: ?>
      <div><label class="form-label" for="email">Adresse e-mail</label><input class="form-control" id="email" type="email" name="email" value="<?= $e($email ?? '') ?>" autocomplete="email" required></div>
      <?php if (!$register): ?><div class="form-check"><input class="form-check-input" type="checkbox" id="remember-me" name="remember_me" value="1" <?= !empty($rememberMe) ? 'checked' : '' ?>><label class="form-check-label" for="remember-me">Rester connecté à mon compte pendant 5 jours</label></div><?php endif ?>
    <?php endif ?>
    <button class="btn btn-love w-100" type="submit"><?= !empty($sent) ? 'Valider le code' : ($register ? 'Recevoir mon code' : 'M’envoyer un code') ?></button>
  </form>
  <p class="small mt-3 mb-0"><?php if ($register): ?>Déjà inscrit·e ? <a href="<?= $e($url('/connexion')) ?>">Se connecter</a><?php else: ?>Pas encore de compte ? <a href="<?= $e($url('/inscription')) ?>">S’inscrire</a><?php endif ?></p>
</section></div></div>
<?php if (!empty($sent)): ?>
<script>
(() => {
  const codeInput = document.getElementById('code');
  const form = codeInput?.form;
  if (!codeInput || !form) return;
  let submitting = false;
  const submitWhenComplete = () => {
    const digits = codeInput.value.replace(/\D/g, '').slice(0, 6);
    if (codeInput.value !== digits) codeInput.value = digits;
    if (digits.length !== 6 || submitting) return;
    submitting = true;
    form.requestSubmit();
  };
  codeInput.addEventListener('input', submitWhenComplete);
  codeInput.addEventListener('change', submitWhenComplete);
})();
</script>
<?php endif ?>
