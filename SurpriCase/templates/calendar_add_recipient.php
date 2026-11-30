<?php $dashboardUrl = '/tableau-de-bord/calendrier/'.(int) $calendar['id']; ?>
<a href="<?= $e($url($dashboardUrl)) ?>" class="link-love">← Retour au calendrier</a>
<div class="mt-3 mb-4">
  <p class="eyebrow mb-1">Destinataires du calendrier</p>
  <h1 class="h2">Ajouter une personne</h1>
  <p class="text-secondary mb-0">Cette personne recevra son propre lien privé et verra les mêmes surprises que les autres destinataires.</p>
</div>
<?php if (!empty($_GET['message'])): ?><div class="alert alert-warning"><?= $e($_GET['message']) ?></div><?php endif ?>
<section class="form-card mb-4">
  <p class="eyebrow mb-1">Formule <?= $e(ucfirst($calendar['plan'])) ?></p>
  <h2 class="h5">Un destinataire supplémentaire</h2>
  <p>Le tarif est de <strong><?= number_format($calendar['recipient_price'], 2, ',', ' ') ?> € par personne</strong>. Une commande distincte sera enregistrée. Le paiement en ligne n’étant pas encore disponible, aucun montant ne sera prélevé maintenant.</p>
  <form action="<?= $e($url($dashboardUrl.'/destinataires/ajouter')) ?>" method="post" class="row g-3">
    <input type="hidden" name="_token" value="<?= $e($token) ?>">
    <div class="col-md-6"><label class="form-label" for="new-recipient-first">Prénom</label><input class="form-control" id="new-recipient-first" name="first_name" maxlength="120" autocomplete="given-name" required></div>
    <div class="col-md-6"><label class="form-label" for="new-recipient-last">Nom</label><input class="form-control" id="new-recipient-last" name="last_name" maxlength="120" autocomplete="family-name" required></div>
    <div class="col-md-8"><label class="form-label" for="new-recipient-email">Adresse e-mail</label><input class="form-control" id="new-recipient-email" type="email" name="email" maxlength="254" autocomplete="email" required></div>
    <div class="col-12 d-flex flex-wrap gap-2"><button class="btn btn-love" type="submit">Ajouter à la commande · <?= number_format($calendar['recipient_price'], 2, ',', ' ') ?> €</button><a class="btn btn-outline-love" href="<?= $e($url($dashboardUrl)) ?>">Annuler</a></div>
  </form>
</section>
