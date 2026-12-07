<div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-4">
  <div><p class="eyebrow">Espace personnel</p><h1 class="h2 mb-1">Mon compte</h1><p class="text-secondary mb-0">Gérez votre compte, vos commandes et vos préférences.</p></div>
  <a class="btn btn-outline-love" href="<?= $e($url('/tableau-de-bord')) ?>">Mes calendriers</a>
</div>
<?php if (($_GET['newsletter'] ?? '') === 'subscribe'): ?><div class="alert alert-success">Votre inscription à la newsletter est enregistrée.</div><?php elseif (($_GET['newsletter'] ?? '') === 'unsubscribe'): ?><div class="alert alert-info">Vous êtes désabonné(e) de la newsletter.</div><?php endif ?>
<div class="row g-3 mb-4">
  <div class="col-md-6"><section class="form-card h-100"><p class="eyebrow">Profil</p><h2 class="h5"><?= $e($user['first_name'].' '.$user['last_name']) ?></h2><p class="text-secondary mb-0"><?= $e($user['email']) ?></p></section></div>
  <div class="col-md-6"><section class="form-card h-100"><p class="eyebrow">Ma collection</p><h2 class="h5"><?= $calendarCount ?> calendrier(s)</h2><p class="mb-0"><a href="<?= $e($url('/tableau-de-bord')) ?>">Gérer mes calendriers</a></p></section></div>
</div>
<section class="form-card mb-4" id="newsletter">
  <p class="eyebrow">Préférences e-mail</p><h2 class="h5">Newsletter SurpriCase</h2>
  <p class="text-secondary">Recevez les nouveautés, les idées de calendriers et les annonces de SurpriCase par e-mail.</p>
  <form method="post" action="<?= $e($url('/mon-compte/newsletter')) ?>"><input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="subscribe" value="<?= $newsletterSubscribed ? '0' : '1' ?>"><button class="btn <?= $newsletterSubscribed ? 'btn-outline-love' : 'btn-love' ?>" type="submit"><?= $newsletterSubscribed ? 'Se désabonner de la newsletter' : 'M’inscrire à la newsletter' ?></button></form>
</section>
<section class="form-card mb-4"><div class="d-flex justify-content-between align-items-center gap-3 mb-3"><div><p class="eyebrow mb-1">Achats et paiements</p><h2 class="h5 mb-0">Mes commandes</h2></div><a class="btn btn-outline-love" href="<?= $e($url('/offres')) ?>">Acheter un calendrier</a></div>
<?php if (!$orders): ?><p class="text-secondary mb-0">Aucune commande pour le moment.</p><?php else: ?>
  <div class="vstack gap-2"><?php foreach ($orders as $order): ?><article class="unpaid-order-card d-flex flex-wrap justify-content-between align-items-center gap-3"><div><strong>Commande <?= $e($order['order_reference']) ?></strong><div class="small text-secondary"><?= (int) $order['item_count'] ?> destinataire(s) · <?= number_format(((int) $order['total_cents']) / 100, 2, ',', ' ') ?> € · <?= $order['payment_status'] === 'paid' ? 'Payée' : 'Paiement en attente' ?></div></div><?php if ($order['payment_status'] !== 'paid'): ?><?php if (!empty($paymentAccessAllowed)): ?><a class="btn btn-outline-love" href="<?= $e($url('/commandes/'.(int) $order['id'].'/paiement')) ?>">Régler la commande</a><?php else: ?><span class="small text-secondary">Paiement de test réservé aux bêta-testeurs.</span><?php endif ?><?php endif ?></article><?php endforeach ?></div>
<?php endif ?></section>
<?php if ($isNewsletterAdmin): ?><section class="form-card"><p class="eyebrow">Espace réservé</p><h2 class="h5">Administration SurpriCase</h2><p class="text-secondary">Statistiques, paiements et gestion du site.</p><a class="btn btn-love" href="<?= $e($url('/administration')) ?>">Passer en mode administrateur</a></section><?php endif ?>
