<div class="text-center mb-4"><p class="eyebrow">Composez votre commande</p><h1 class="h2">Acheter des calendriers de l’Avent</h1><p class="text-secondary">Choisissez une formule et une quantité pour chaque type de calendrier.</p></div>
<?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e($error) ?></div><?php endif ?>
<form method="post" action="<?= $e($url('/offres/coordonnees')) ?>" data-cart-form>
  <input type="hidden" name="_token" value="<?= $e($token) ?>">
  <div class="row g-4 align-items-stretch">
    <?php foreach ($plans as $key => $plan): ?>
      <div class="col-md-4"><article class="plan-card <?= $key === 'standard' ? 'plan-recommended' : '' ?> h-100">
        <?php if ($key === 'standard'): ?><span class="recommended-label">Recommandé</span><?php endif ?>
        <h2 class="h4"><?= $e($plan['name']) ?></h2><p class="price-tag"><?= number_format($plan['price'], 2, ',', ' ') ?> € <span>par calendrier</span></p>
        <ul class="list-unstyled plan-features"><li><span>Oui</span> Texte dans les cases</li><li><span><?= $plan['image'] ? 'Oui' : 'Non' ?></span> Image dans les cases</li><?php if ($plan['ai']): ?><li><span>Oui</span> Correction du texte par IA</li><?php endif ?></ul>
        <div class="quantity-picker"><span class="form-label mb-0">Quantité</span><div class="input-group"><button class="btn btn-outline-love" type="button" data-quantity-change="-1" data-plan="<?= $e($key) ?>" aria-label="Retirer un calendrier <?= $e($plan['name']) ?>">−</button><input class="form-control text-center" type="number" min="0" max="20" step="1" name="quantities[<?= $e($key) ?>]" value="<?= (int) ($quantities[$key] ?? 0) ?>" data-quantity="<?= $e($key) ?>" data-price="<?= $e($plan['price']) ?>" readonly aria-label="Quantité <?= $e($plan['name']) ?>"><button class="btn btn-outline-love" type="button" data-quantity-change="1" data-plan="<?= $e($key) ?>" aria-label="Ajouter un calendrier <?= $e($plan['name']) ?>">+</button></div></div>
      </article></div>
    <?php endforeach ?>
  </div>
  <section class="cart-summary mt-4"><div><p class="eyebrow mb-1">Votre sélection</p><p class="mb-0"><span data-cart-count>0</span> calendrier(s) · Total <strong data-cart-total>0,00 €</strong></p></div><button class="btn btn-love btn-lg" type="submit" data-cart-submit disabled>Continuer et ajouter les destinataires</button></section>
  <p class="small text-secondary mt-3">Pour cette démonstration, la commande est créée sans paiement. Les coordonnées de chaque destinataire seront demandées avant la création des calendriers.</p>
</form>
