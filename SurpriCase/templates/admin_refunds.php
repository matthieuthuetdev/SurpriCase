<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4"><div><p class="eyebrow">Administration · Paiements</p><h1 class="h2 mb-1">Remboursements à effectuer</h1><p class="text-secondary mb-0">Suivez les demandes, leur échéance et l’information envoyée au client.</p></div><a class="btn btn-outline-love" href="<?= $e($url('/administration/paiements')) ?>">Historique des paiements</a></div>
<?php include __DIR__.'/admin_nav.php' ?>
<?php if (!empty($notice)): ?><div class="alert alert-success"><?= $e($notice) ?></div><?php endif ?>
<?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e($error) ?></div><?php endif ?>

<section class="form-card mb-4">
  <h2 class="h5">Planifier un remboursement</h2>
  <p class="text-secondary">La date de demande est enregistrée automatiquement. Choisissez la date prévue et le montant à rembourser. Cette page suit le traitement ; effectuez d’abord le remboursement dans Stripe, puis utilisez le bouton d’envoi pour informer le client.</p>
  <?php if (!$orders): ?><p class="mb-0">Aucune commande payée par Stripe n’a de montant remboursable disponible.</p><?php else: ?>
  <form method="post" action="<?= $e($url('/administration/remboursements')) ?>" class="row g-3">
    <input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="action" value="create"><input type="hidden" name="payment_id" id="refund-payment-id" value="<?= (int) $orders[0]['payment_id'] ?>">
    <div class="col-12"><label class="form-label" for="refund-order">Commande et client</label><select class="form-select" name="order_id" id="refund-order" required><?php foreach ($orders as $payment): $remaining = min((int) $payment['order_paid_cents'] - (int) $payment['reserved_order_cents'], (int) $payment['amount_cents'] - (int) $payment['refunded_cents'] - (int) $payment['reserved_payment_cents']); ?><option value="<?= (int) $payment['order_id'] ?>" data-payment-id="<?= (int) $payment['payment_id'] ?>" data-max="<?= number_format($remaining / 100, 2, '.', '') ?>"><?= $e($payment['order_reference'].' · '.$payment['buyer_first_name'].' '.$payment['buyer_last_name'].' · '.$payment['buyer_email'].' · jusqu’à '.number_format($remaining / 100, 2, ',', ' ').' €') ?></option><?php endforeach ?></select></div>
    <div class="col-md-6"><label class="form-label" for="refund-amount">Montant à rembourser (€)</label><input class="form-control" type="number" id="refund-amount" name="amount" min="0.01" max="<?= number_format(min((int) $orders[0]['order_paid_cents'] - (int) $orders[0]['reserved_order_cents'], (int) $orders[0]['amount_cents'] - (int) $orders[0]['refunded_cents'] - (int) $orders[0]['reserved_payment_cents']) / 100, 2, '.', '') ?>" step="0.01" required></div>
    <div class="col-md-6"><label class="form-label" for="refund-date">Date prévue du remboursement</label><input class="form-control" type="date" id="refund-date" name="scheduled_for" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required></div>
    <div class="col-12"><button class="btn btn-love" type="submit">Ajouter aux remboursements à effectuer</button></div>
  </form>
  <script>
    (() => {
      const order = document.getElementById('refund-order');
      const paymentId = document.getElementById('refund-payment-id');
      const amount = document.getElementById('refund-amount');
      const sync = () => {
        const option = order.selectedOptions[0];
        paymentId.value = option.dataset.paymentId;
        amount.max = option.dataset.max;
      };
      order.addEventListener('change', sync);
      sync();
    })();
  </script>
  <?php endif ?>
</section>

<section class="form-card">
  <h2 class="h5">Suivi des demandes</h2>
  <?php if (!$refunds): ?><p class="text-secondary mb-0">Aucune demande de remboursement enregistrée.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Commande / client</th><th>Montant</th><th>Date de demande</th><th>Remboursement prévu</th><th>État</th><th>Action</th></tr></thead><tbody>
  <?php foreach ($refunds as $refund): ?><tr><td><strong><?= $e($refund['order_reference']) ?></strong><div><?= $e($refund['buyer_first_name'].' '.$refund['buyer_last_name']) ?></div><div class="small text-secondary"><?= $e($refund['buyer_email']) ?></div></td><td><?= number_format(((int) $refund['amount_cents']) / 100, 2, ',', ' ') ?> €</td><td><?= $e($refund['requested_at']) ?></td><td><?= $e($refund['scheduled_for']) ?></td><td><?php if ($refund['status'] === 'pending'): ?><span class="badge text-bg-warning">À effectuer</span><?php elseif ($refund['status'] === 'sending'): ?><span class="badge text-bg-info">Envoi de l’e-mail en cours</span><?php elseif ($refund['status'] === 'initiated'): ?><span class="badge text-bg-success">Déclenché · e-mail envoyé</span><div class="small text-secondary"><?= $e($refund['notification_sent_at']) ?></div><?php else: ?><span class="badge text-bg-secondary"><?= $e($refund['status']) ?></span><?php endif ?></td><td><?php if ($refund['status'] === 'pending'): ?><form method="post" action="<?= $e($url('/administration/remboursements')) ?>" onsubmit="return window.confirm('Confirme que le remboursement a déjà été déclenché dans Stripe. Envoyer l’e-mail au client ?')"><input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="action" value="notify_initiated"><input type="hidden" name="refund_id" value="<?= (int) $refund['id'] ?>"><button class="btn btn-sm btn-outline-love" type="submit">Remboursement déclenché : informer le client</button></form><?php else: ?><span class="small text-secondary">Aucune action</span><?php endif ?></td></tr><?php endforeach ?>
  </tbody></table></div><?php endif ?>
</section>
