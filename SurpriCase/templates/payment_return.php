<div class="row justify-content-center"><div class="col-lg-8"><section class="form-card payment-unavailable-card text-center">
  <p class="eyebrow">Commande <?= $e($order['order_reference']) ?></p>
  <?php if ($order['payment_status'] === 'paid'): ?>
    <h1 class="h2">Paiement confirmé</h1>
    <p class="text-secondary">Merci ! Le règlement de <?= number_format(((int) $order['total_cents']) / 100, 2, ',', ' ') ?> € a été confirmé par Stripe. Vos calendriers sont disponibles dans votre compte.</p>
  <?php else: ?>
    <h1 class="h2">Confirmation du paiement en cours</h1>
    <p class="text-secondary">Stripe nous transmet la confirmation sécurisée. Cette page ne confirme pas le paiement à elle seule. Actualisez-la dans quelques instants ou consultez vos commandes.</p>
    <a class="btn btn-outline-love" href="<?= $e($url('/commandes/'.(int) $orderId.'/retour')) ?>">Actualiser</a>
  <?php endif ?>
  <div class="mt-4"><a class="btn btn-love" href="<?= $e($url('/mon-compte')) ?>">Voir mes commandes</a> <a class="btn btn-outline-love" href="<?= $e($url('/tableau-de-bord')) ?>">Mes calendriers</a></div>
</section></div></div>
