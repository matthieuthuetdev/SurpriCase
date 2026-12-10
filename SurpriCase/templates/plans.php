<div class="text-center mb-4"><p class="eyebrow">Composez votre commande</p><h1 class="h2">Acheter des calendriers de l’Avent</h1><p class="text-secondary">Choisissez une formule et le nombre de destinataires. Le prix est calculé par personne.</p></div>
<?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e($error) ?></div><?php endif ?>
<form method="post" action="<?= $e($url('/offres/coordonnees')) ?>" data-cart-form>
  <input type="hidden" name="_token" value="<?= $e($token) ?>">
  <div class="row g-4 align-items-stretch">
    <?php foreach ($plans as $key => $plan): ?>
      <div class="col-md-4"><article class="plan-card <?= $key === 'standard' ? 'plan-recommended' : '' ?> h-100">
        <?php if ($key === 'standard'): ?><span class="recommended-label">Recommandé</span><?php endif ?>
        <h2 class="h4"><?= $e($plan['name']) ?></h2><p class="price-tag"><?= number_format($plan['price'], 2, ',', ' ') ?> € <span>par destinataire</span></p>
        <ul class="list-unstyled plan-features"><li><span>Oui</span> Texte dans les cases</li><li><span><?= $plan['image'] ? 'Oui' : 'Non' ?></span> Image dans les cases</li><?php if ($plan['ai']): ?><li><span>Oui</span> Correction et reformulation par IA</li><li><span>Oui</span> Génération d’illustrations par IA</li><li><span>5 €</span> de crédits IA par calendrier Pro, même avant paiement</li><?php endif ?></ul>
        <div class="quantity-picker"><label class="form-label mb-0" for="quantity-<?= $e($key) ?>">Nombre de destinataires</label><div class="input-group"><button class="btn btn-outline-love" type="button" data-quantity-change="-1" data-plan="<?= $e($key) ?>" aria-label="Retirer un destinataire de la formule <?= $e($plan['name']) ?>">−</button><input class="form-control text-center" id="quantity-<?= $e($key) ?>" type="number" min="0" max="20" step="1" name="quantities[<?= $e($key) ?>]" value="<?= (int) ($quantities[$key] ?? 0) ?>" data-quantity="<?= $e($key) ?>" data-price="<?= $e($plan['price']) ?>" readonly aria-label="Destinataires pour la formule <?= $e($plan['name']) ?>"><button class="btn btn-outline-love" type="button" data-quantity-change="1" data-plan="<?= $e($key) ?>" aria-label="Ajouter un destinataire à la formule <?= $e($plan['name']) ?>">+</button></div></div>
      </article></div>
    <?php endforeach ?>
  </div>

  <section class="form-card mt-4"><p class="eyebrow mb-1">Organisation des calendriers</p><h2 class="h5">Comment souhaitez-vous les partager&nbsp;?</h2><p class="text-secondary">Pour chaque formule choisie, vous pouvez faire un calendrier commun ou un calendrier par personne. Chaque destinataire reçoit son propre lien et le tarif reste dû pour chacun.</p>
    <div class="row g-3"><div class="col-md-6"><label class="choice-card h-100"><input class="form-check-input me-2" type="radio" name="calendar_mode" value="shared" <?= ($calendarMode ?? 'separate') === 'shared' ? 'checked' : '' ?>><span><strong>Un calendrier partagé</strong><br><span class="small text-secondary">Les destinataires voient les mêmes surprises dans le même calendrier, avec un lien privé chacun.</span></span></label></div><div class="col-md-6"><label class="choice-card h-100"><input class="form-check-input me-2" type="radio" name="calendar_mode" value="separate" <?= ($calendarMode ?? 'separate') === 'separate' ? 'checked' : '' ?>><span><strong>Un calendrier par personne</strong><br><span class="small text-secondary">Chaque destinataire a son calendrier et ses surprises indépendantes.</span></span></label></div></div>
    <p class="small text-secondary mt-3 mb-0">Exemple : 3 personnes en formule Standard coûtent 14,97 €. Vous pouvez les réunir sur un calendrier partagé, ou créer 3 calendriers séparés.</p>
  </section>
  <section class="cart-summary mt-4"><div><p class="eyebrow mb-1">Votre sélection</p><p class="mb-0"><span data-cart-count>0</span> destinataire(s) · Total <strong data-cart-total>0,00 €</strong></p></div><button class="btn btn-love btn-lg" type="submit" data-cart-submit disabled>Continuer et renseigner les destinataires</button></section>
  <p class="small text-secondary mt-3">Les calendriers seront créés immédiatement pour que vous puissiez les préparer. Vous pourrez ensuite régler vos commandes en ligne par carte bancaire via Stripe.</p>
</form>
