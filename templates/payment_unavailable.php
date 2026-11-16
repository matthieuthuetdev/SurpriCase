<div class="row justify-content-center">
  <div class="col-lg-8">
    <section class="form-card payment-unavailable-card text-center">
      <p class="eyebrow">Commande <?= $e($order['order_reference']) ?></p>
      <h1 class="h2">Le paiement en ligne arrive bientôt</h1>
      <p class="text-secondary">Vos calendriers sont créés et restent disponibles dans votre compte. Le paiement en ligne sera bientôt disponible ; aucun débit ne sera effectué pour le moment.</p>
      <div class="payment-order-summary text-start">
        <?php foreach ($items as $item): ?>
          <div class="d-flex justify-content-between gap-3 py-2 border-bottom"><span><?= $e($item['description']) ?><?= (int) $item['quantity'] > 1 ? ' × '.(int) $item['quantity'] : '' ?></span><strong><?= number_format(((int) $item['total_cents']) / 100, 2, ',', ' ') ?> €</strong></div>
        <?php endforeach ?>
        <div class="d-flex justify-content-between gap-3 pt-3"><strong>Total</strong><strong><?= number_format(((int) $order['total_cents']) / 100, 2, ',', ' ') ?> €</strong></div>
      </div>
      <a class="btn btn-love mt-4" href="<?= $e($url('/tableau-de-bord')) ?>">Retour à mes calendriers</a>
    </section>
  </div>
</div>
