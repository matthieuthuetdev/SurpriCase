<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4"><div><p class="eyebrow">Administration SurpriCase</p><h1 class="h2 mb-1">Codes promotionnels</h1><p class="text-secondary mb-0">Les réductions sont appliquées par SurpriCase avant l’envoi du montant final à Stripe.</p></div><a class="btn btn-outline-love" href="<?= $e($url('/administration')) ?>">Administration</a></div>
<?php include __DIR__.'/admin_nav.php' ?>
<?php if (!empty($notice)): ?><div class="alert alert-success"><?= $e($notice) ?></div><?php endif ?>
<?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e($error) ?></div><?php endif ?>

<section class="form-card mb-4">
  <h2 class="h4">Créer un code</h2>
  <form method="post" action="<?= $e($url('/administration/codes-promo')) ?>" class="row g-3">
    <input type="hidden" name="_token" value="<?= $e($token) ?>">
    <input type="hidden" name="action" value="create">
    <div class="col-md-4"><label class="form-label" for="promo-code">Code promotionnel</label><input class="form-control text-uppercase" id="promo-code" name="code" required maxlength="60" pattern="[A-Za-z0-9_-]{3,60}" placeholder="NOEL2026"></div>
    <div class="col-md-2"><label class="form-label" for="promo-percent">Réduction (%)</label><input class="form-control" id="promo-percent" name="discount_percent" type="number" min="1" max="100" required value="10"></div>
    <div class="col-md-3"><label class="form-label" for="promo-expiry">Expiration du code</label><input class="form-control" id="promo-expiry" name="expires_at" type="date" required><div class="form-text">Date de fin de validité.</div></div><div class="col-md-3"><label class="form-label" for="promo-scope">Application de la réduction</label><select class="form-select" id="promo-scope" name="applies_to" required><option value="cheapest_calendar">Sur le calendrier le moins cher</option><option value="order_total">Sur le montant total de la commande</option><option value="cheapest_product">Sur un seul nouveau produit éligible</option></select></div>
    <div class="col-12 d-flex flex-wrap gap-4"><div class="form-check"><input class="form-check-input" id="promo-single" type="checkbox" name="single_use" value="1"><label class="form-check-label" for="promo-single">Une seule utilisation au total (première personne)</label></div><div class="form-check"><input class="form-check-input" id="promo-per-account" type="checkbox" name="per_account" value="1" checked disabled><label class="form-check-label" for="promo-per-account">Une utilisation par compte</label></div><div class="form-check"><input class="form-check-input" id="promo-beta" type="checkbox" name="beta_only" value="1"><label class="form-check-label" for="promo-beta">Réservé aux bêta-testeurs acceptés</label></div><p class="small text-secondary mb-0">La limite par compte empêche de réutiliser le code sur une autre commande du même compte. Si les deux limites sont cochées, la limite globale s’applique aussi.</p></div>
    <div class="col-12"><button class="btn btn-love" type="submit">Cr&eacute;er le code promotionnel</button><p class="small text-secondary mt-2 mb-0">Les codes &agrave; usage unique sont r&eacute;serv&eacute;s 30 minutes apr&egrave;s leur application, puis jusqu'&agrave; 48 heures pendant le paiement Stripe. Ils sont consomm&eacute;s uniquement si Stripe confirme le paiement.</p></div>
  </form>
</section>
<script>
(() => {
  const scope = document.getElementById('promo-scope');
  const perAccount = document.getElementById('promo-per-account');
  if (!scope || !perAccount) return;
  let optionalChecked = false;
  const updateAccountLimit = () => {
    const calendarOnly = ['cheapest_calendar', 'cheapest_product'].includes(scope.value);
    perAccount.checked = calendarOnly || optionalChecked;
    perAccount.disabled = calendarOnly;
  };
  perAccount.addEventListener('change', () => { optionalChecked = perAccount.checked; });
  scope.addEventListener('change', updateAccountLimit);
  updateAccountLimit();
})();
</script>

<section class="form-card"><h2 class="h4">Codes existants</h2>
  <?php if (!$codes): ?><p class="text-secondary mb-0">Aucun code promotionnel créé pour le moment.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Code</th><th>Remise</th><th>Portée</th><th>Conditions</th><th>Utilisations</th><th>Début</th><th>Expiration</th><th>Statut</th><th></th></tr></thead><tbody>
    <?php foreach ($codes as $promo): ?><tr><td><strong><?= $e($promo['code']) ?></strong></td><td><?= (int) $promo['discount_percent'] ?> %</td><td><?= $promo['applies_to'] === 'cheapest_calendar' ? 'Calendrier le moins cher' : ($promo['applies_to'] === 'cheapest_product' ? 'Un seul produit' : 'Commande entière') ?></td><td><?= !empty($promo['single_use']) ? 'Une seule utilisation au total' : '' ?><?= !empty($promo['effective_per_account']) ? (!empty($promo['single_use']) ? ' · ' : '').'Une fois par compte' : (empty($promo['single_use']) ? 'Utilisable plusieurs fois' : '') ?><?= !empty($promo['beta_only']) ? ' · Bêta-testeurs' : '' ?><?= !empty($promo['first_order_only']) ? ' · Première commande uniquement' : '' ?></td><td><?= (int) $promo['redemption_count'] ?> utilisée(s)<?php if ((int) $promo['reservation_count']): ?>, <?= (int) $promo['reservation_count'] ?> en attente<?php endif ?></td><td><?= !empty($promo['valid_from']) ? $e($promo['valid_from']) : 'Immédiat' ?></td><td><?= !empty($promo['expires_at']) ? $e($promo['expires_at']) : 'Aucune' ?></td><td><?= !empty($promo['is_active']) ? 'Actif' : 'Désactivé' ?></td><td><form method="post" action="<?= $e($url('/administration/codes-promo')) ?>"><input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="promo_id" value="<?= (int) $promo['id'] ?>"><button class="btn btn-sm btn-outline-love" type="submit"><?= !empty($promo['is_active']) ? 'Désactiver' : 'Activer' ?></button></form></td></tr><?php endforeach ?>
  </tbody></table></div><?php endif ?>
</section>
