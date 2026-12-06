<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div><p class="eyebrow mb-1">Les attentions qu’on vous offre</p><h1 class="h2 mb-1">Mes calendriers reçus</h1><p class="text-secondary mb-0">Retrouvez ici les calendriers qui vous ont été partagés sur SurpriCase.</p></div>
  <a class="btn btn-outline-love" href="<?= $e($url('/tableau-de-bord')) ?>">Mes calendriers créés</a>
</div>
<?php if (!empty($_GET['ajoute'])): ?><div class="alert alert-success">Ce calendrier a été ajouté à vos calendriers reçus.</div><?php endif ?>
<?php if (!empty($_GET['claim_error'])): ?><div class="alert alert-warning">Ce calendrier n’a pas pu être ajouté. Connectez-vous avec l’adresse e-mail à laquelle l’invitation a été envoyée.</div><?php endif ?>
<?php if (!$receivedCalendars): ?>
  <section class="form-card text-center py-5"><h2 class="h4">Aucun calendrier reçu pour le moment</h2><p class="text-secondary mb-0">Lorsqu’un proche partagera un calendrier avec votre compte, vous le retrouverez ici.</p></section>
<?php else: ?>
  <div class="vstack gap-3">
    <?php foreach ($receivedCalendars as $received): ?>
      <article class="form-card received-calendar-card">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
          <div><p class="eyebrow mb-1">Un cadeau de <?= $e(trim($received['owner_first'].' '.$received['owner_last'])) ?></p><h2 class="h4 mb-1">Un calendrier vous attend, <?= $e($user['first_name']) ?>&nbsp;!</h2><p class="text-secondary mb-2"><?= $e(trim($received['owner_first'].' '.$received['owner_last'])) ?> vous a préparé un calendrier de l’Avent.</p></div>
          <?php if ($received['status'] === 'accepted'): ?><span class="badge text-bg-success">Ajouté à votre compte</span><?php else: ?><span class="badge text-bg-warning">Invitation reçue</span><?php endif ?>
        </div>
        <?php if (trim((string) $received['personal_message']) !== ''): ?><div class="received-calendar-message mb-3"><?= nl2br($e($received['personal_message'])) ?></div><?php endif ?>
        <?php if (($received['payment_status'] ?? '') !== 'paid'): ?><p class="small text-secondary">L’accès aux cases peut être limité tant que la commande du créateur n’est pas réglée.</p><?php endif ?>
        <div class="d-flex flex-wrap gap-2">
          <a class="btn btn-love" href="<?= $e($received['share_link']) ?>">Ouvrir le calendrier</a>
          <?php if ($received['status'] !== 'accepted'): ?><form method="post" action="<?= $e($url('/calendriers-recus/'.$received['token'].'/ajouter')) ?>"><input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="return_to" value="list"><button class="btn btn-outline-love" type="submit">Ajouter à mes calendriers reçus</button></form><?php endif ?>
        </div>
      </article>
    <?php endforeach ?>
  </div>
<?php endif ?>
