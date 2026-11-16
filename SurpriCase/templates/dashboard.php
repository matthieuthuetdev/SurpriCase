<div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-4">
  <div><p class="eyebrow">Votre espace</p><h1 class="h2 mb-1">Mes calendriers</h1><p class="text-secondary mb-0">Bonjour <?= $e($user['first_name']) ?>, retrouvez ici les calendriers que vous avez créés.</p></div>
  <a class="btn btn-love" href="<?= $e($url('/offres')) ?>">Acheter un calendrier</a>
</div>
<?php if (!empty($_GET['created'])): ?><div class="alert alert-success"><?= (int) $_GET['created'] ?> calendrier(s) créé(s). Vous pouvez ajouter les messages et les photos dès maintenant ; le paiement sera bientôt disponible.</div><?php endif ?>
<?php if (!empty($unpaidOrders)): ?>
  <section class="unpaid-orders mb-4" aria-labelledby="unpaid-heading">
    <div class="alert alert-warning" role="status"><strong>Rappel :</strong> vos calendriers restent en attente de paiement. Vous pourrez régler cette commande dès que le paiement en ligne sera disponible.</div>
    <h2 class="h4" id="unpaid-heading">Commandes à régler</h2>
    <?php foreach ($unpaidOrders as $order): ?>
      <article class="unpaid-order-card d-flex flex-wrap align-items-center justify-content-between gap-3 mb-2">
        <div><strong>Commande <?= $e($order['order_reference']) ?></strong><div class="small text-secondary"><?= (int) $order['item_count'] ?> calendrier(s) · <?= number_format(((int) $order['total_cents']) / 100, 2, ',', ' ') ?> € · Paiement en attente</div></div>
        <a class="btn btn-outline-love" href="<?= $e($url('/commandes/'.(int) $order['id'].'/paiement')) ?>">Paiement bientôt disponible</a>
      </article>
    <?php endforeach ?>
    <p class="small text-secondary mb-0">Le paiement en ligne n’est pas encore activé. Aucun montant ne sera prélevé depuis ce bouton.</p>
  </section>
<?php endif ?>
<?php if (!$calendars): ?>
  <section class="form-card empty-calendars text-center py-5"><p class="eyebrow">Votre collection commence ici</p><h2 class="h3">Vous n’avez pas encore de calendrier</h2><p class="text-secondary">Choisissez une formule, indiquez les coordonnées de chaque destinataire et créez vos calendriers.</p><a class="btn btn-love btn-lg" href="<?= $e($url('/offres')) ?>">Acheter un calendrier de l’Avent</a></section>
<?php else: ?>
  <div class="row g-3">
    <?php foreach ($calendars as $calendar): ?>
      <div class="col-md-6 col-xl-4"><article class="calendar-list-card h-100" data-copy-group>
        <p class="eyebrow mb-2"><?= $e($calendar['recipient_first_name'].' '.$calendar['recipient_last_name']) ?></p>
        <h2 class="h5">Calendrier de l’Avent <?= $e($calendar['recipient_first_name']) ?></h2>
        <p class="small text-secondary mb-3"><?= $e($calendar['recipient_email']) ?> · Formule <?= $e(ucfirst($calendar['plan'])) ?></p>
        <label class="form-label small" for="share-<?= (int) $calendar['id'] ?>">Lien du destinataire</label>
        <div class="input-group mb-2"><input id="share-<?= (int) $calendar['id'] ?>" class="form-control" data-share-link readonly value="<?= $e($calendar['share_link']) ?>"><button class="btn btn-outline-love" type="button" data-copy-link>Copier</button><a class="btn btn-love" href="<?= $e($calendar['share_link']) ?>">Voir l’aperçu</a></div>
        <span class="small text-success d-block mb-3" data-copy-status aria-live="polite"></span>
        <a class="btn btn-love" href="<?= $e($url('/tableau-de-bord/calendrier/'.(int) $calendar['id'])) ?>">Modifier ce calendrier</a>
      </article></div>
    <?php endforeach ?>
  </div>
<?php endif ?>
