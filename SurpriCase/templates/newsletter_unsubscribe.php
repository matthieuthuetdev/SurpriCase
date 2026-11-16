<div class="row justify-content-center"><div class="col-md-8 col-lg-6"><section class="form-card text-center">
  <p class="eyebrow">Newsletter SuurpriCase</p>
  <?php if (empty($subscriber['is_active'])): ?><h1 class="h2">Désabonnement confirmé</h1><p class="text-secondary">L’adresse <?= $e($subscriber['email']) ?> ne recevra plus nos newsletters.</p>
  <?php else: ?><h1 class="h2">Se désabonner</h1><p class="text-secondary">Confirmez le désabonnement de l’adresse <?= $e($subscriber['email']) ?>.</p><form method="post" action="<?= $e($url('/newsletter/desabonnement/'.$unsubscribeToken)) ?>"><input type="hidden" name="_token" value="<?= $e($token) ?>"><button class="btn btn-outline-love" type="submit">Confirmer le désabonnement</button></form><?php endif ?>
</section></div></div>
