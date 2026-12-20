<div class="row justify-content-center"><div class="col-lg-8"><section class="form-card payment-unavailable-card text-center">
  <p class="eyebrow">Commande <?= $e($order['order_reference']) ?></p>
  <?php if ($order['payment_status'] === 'paid'): ?>
    <div class="display-5 text-success mb-2" aria-hidden="true">&#10003;</div><h1 class="h2"><?= !empty($ownerComplimentary) ? 'Commande valid&eacute;e !' : 'Paiement r&eacute;ussi !' ?></h1>
    <p class="lead"><?= (int) ($paymentOrderCount ?? 1) > 1 ? 'Vous pouvez maintenant profiter de vos '.(int) $paymentOrderCount.' calendriers.' : 'Vous pouvez maintenant profiter de votre calendrier.' ?></p>
    <?php if (!empty($ownerComplimentary)): ?><p class="text-secondary">Ces calendriers sont pris en charge par SurpriCase. Aucun paiement Stripe n&rsquo;a &eacute;t&eacute; effectu&eacute;.</p><?php elseif (((int) ($paymentAmountCents ?? 0)) === 0): ?><p class="text-secondary">Votre code promotionnel couvre le montant de la commande. Aucun paiement Stripe n&rsquo;est n&eacute;cessaire.</p><?php else: ?><p class="text-secondary">Stripe a confirm&eacute; le paiement de <?= number_format(((int) ($paymentAmountCents ?? $order['total_cents'])) / 100, 2, ',', ' ') ?> &euro;. La confirmation ne d&eacute;pend pas du d&eacute;lai de versement des fonds &agrave; votre banque.</p><?php endif ?>
    <?php if (empty($ownerComplimentary) && ((int) ($paymentAmountCents ?? 0)) > 0 && ($paymentMode ?? 'test') === 'test'): ?><p class="small text-secondary">Paiement de test : aucun argent r&eacute;el n&rsquo;a &eacute;t&eacute; pr&eacute;lev&eacute;.</p><?php elseif (empty($ownerComplimentary)): ?><p class="small text-secondary">Votre facture sera envoy&eacute;e par e-mail sous 24 &agrave; 48 h.</p><?php endif ?>
    <a class="btn btn-love btn-lg mt-3" href="<?= $e($url('/tableau-de-bord')) ?>">Découvrir mes calendriers</a>
    <script>sessionStorage.removeItem('surpricase-payment-check-<?= (int) $orderId ?>');</script>
  <?php elseif (!empty($cancelled)): ?>
    <h1 class="h2">Paiement annulé</h1><p class="text-secondary">Le paiement n’a pas été finalisé. Votre commande reste enregistrée et aucun calendrier n’a été activé par ce paiement.</p><a class="btn btn-love btn-lg mt-3" href="<?= $e($url('/commandes/'.(int) $orderId.'/paiement')) ?>">Reprendre le paiement</a>
  <?php elseif (in_array($order['payment_status'], ['failed', 'expired'], true)): ?>
    <h1 class="h2">Le paiement n’a pas abouti</h1><p class="text-secondary">Stripe n’a pas confirmé le règlement. Vérifiez votre moyen de paiement, puis réessayez. Une confirmation par e-mail est envoyée après l’échec signalé par Stripe.</p><a class="btn btn-love btn-lg mt-3" href="<?= $e($url('/commandes/'.(int) $orderId.'/paiement')) ?>">Réessayer le paiement</a>
  <?php else: ?>
    <h1 class="h2">Confirmation du paiement en cours</h1><p class="text-secondary">Nous attendons la confirmation sécurisée de Stripe. Cette étape peut prendre quelques secondes.</p>
    <a class="btn btn-outline-love" href="<?= $e($url('/commandes/'.(int) $orderId.'/retour')) ?>">Actualiser la confirmation</a>
    <p class="small text-secondary" data-pending-note>La page vérifiera automatiquement la confirmation pendant quelques instants.</p>
    <script>const key='surpricase-payment-check-<?= (int) $orderId ?>';const checks=Number(sessionStorage.getItem(key)||0);if(checks<8){sessionStorage.setItem(key,String(checks+1));window.setTimeout(()=>window.location.reload(),3500);}else{document.querySelector('[data-pending-note]').textContent='La confirmation prend plus de temps que prévu. Consultez vos commandes ou actualisez cette page plus tard.';}</script>
  <?php endif ?>
  <div class="mt-4"><a class="btn btn-outline-love" href="<?= $e($url('/mon-compte')) ?>">Voir mes commandes</a></div>
</section></div></div>
