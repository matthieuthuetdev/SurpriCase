<div class="row justify-content-center">
  <div class="col-lg-8">
    <section class="form-card payment-unavailable-card text-center">
      <p class="eyebrow">Commande <?= $e($order['order_reference']) ?></p>
      <h1 class="h2">Régler ma commande</h1>
      <?php if (!empty($paymentError)): ?><div class="alert alert-danger text-start"><?= $e($paymentError) ?></div><?php endif ?>
      <?php if (!empty($_GET['annule'])): ?><div class="alert alert-info text-start">Le paiement a été annulé. Votre commande est toujours disponible et vous pourrez réessayer.</div><?php endif ?>
      <?php if (!empty($paymentsConfigured)): ?>
        <p class="text-secondary">Le paiement est traité sur la page sécurisée de Stripe. <?= ($paymentMode ?? 'test') === 'test' ? 'Le mode test ne débite pas de vrai argent.' : '' ?></p>
      <?php else: ?>
        <p class="text-secondary">Le paiement Stripe n’est pas encore configuré sur ce serveur. Aucun débit ne sera effectué. Une fois les clés Stripe de test et le webhook configurés, ce bouton ouvrira la page de paiement sécurisée.</p>
      <?php endif ?>
      <div class="payment-order-summary text-start">
        <?php foreach ($items as $item): ?>
          <div class="d-flex justify-content-between gap-3 py-2 border-bottom"><span><?= $e($item['description']) ?><?= (int) $item['quantity'] > 1 ? ' × '.(int) $item['quantity'] : '' ?></span><strong><?= number_format(((int) $item['total_cents']) / 100, 2, ',', ' ') ?> €</strong></div>
        <?php endforeach ?>
        <div class="d-flex justify-content-between gap-3 pt-3"><strong>Total</strong><strong><?= number_format(((int) $order['total_cents']) / 100, 2, ',', ' ') ?> €</strong></div>
      </div>
      <?php if (!empty($paymentsConfigured)): ?>
        <form class="mt-4" method="post" action="<?= $e($url('/commandes/'.(int) $order['id'].'/paiement')) ?>"><input type="hidden" name="_token" value="<?= $e($token) ?>"><button class="btn btn-love btn-lg" type="submit">Continuer vers le paiement Stripe <?= ($paymentMode ?? 'test') === 'test' ? '(test)' : '' ?></button></form>
      <?php else: ?>
        <button class="btn btn-love btn-lg mt-4" type="button" disabled>Paiement temporairement indisponible</button>
      <?php endif ?>
      <p class="mt-3 mb-0"><a class="link-love" href="<?= $e($url('/tableau-de-bord')) ?>">Retour à mes calendriers</a></p>
    </section>
  </div>
</div>
