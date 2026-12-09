<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4"><div><p class="eyebrow">Administration SurpriCase</p><h1 class="h2 mb-1">Maintenance du site</h1><p class="text-secondary mb-0">Prévenez les visiteurs, indiquez une échéance et suivez l’intervention en direct.</p></div><a class="btn btn-outline-love" href="<?= $e($url('/administration')) ?>">Administration</a></div>
<?php include __DIR__.'/admin_nav.php' ?>
<?php if (!empty($notice)): ?><div class="alert alert-success" role="status"><?= $e($notice) ?></div><?php endif ?>
<?php if (!empty($error)): ?><div class="alert alert-danger" role="alert"><?= $e($error) ?></div><?php endif ?>

<div class="d-flex gap-2 border-bottom mb-4" role="tablist" aria-label="Gestion de la maintenance">
  <a class="btn rounded-bottom-0 <?= $activeTab === 'active' ? 'btn-love' : 'btn-outline-love border-bottom-0' ?>" href="<?= $e($url('/administration/maintenance?onglet=active')) ?>" role="tab" aria-selected="<?= $activeTab === 'active' ? 'true' : 'false' ?>">Maintenance en cours</a>
  <a class="btn rounded-bottom-0 <?= $activeTab === 'create' ? 'btn-love' : 'btn-outline-love border-bottom-0' ?>" href="<?= $e($url('/administration/maintenance?onglet=create')) ?>" role="tab" aria-selected="<?= $activeTab === 'create' ? 'true' : 'false' ?>">Créer une maintenance</a>
</div>

<?php if ($activeTab === 'active'): ?>
  <?php if (!empty($state['active'])): $endDate = (new DateTimeImmutable('@'.(int) $state['ends_at']))->setTimezone(new DateTimeZone('Europe/Paris')); ?>
    <section class="form-card mb-4" style="border-color:#e8c8cc"><div class="d-flex flex-wrap justify-content-between gap-3"><div><p class="eyebrow">Intervention en cours</p><h2 class="h4 mb-2"><?= $e($state['reason']) ?></h2><p class="text-secondary mb-1">Début : <?= $e((new DateTimeImmutable('@'.(int) $state['started_at']))->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m/Y à H\hi')) ?></p><p class="text-secondary mb-1">Fin prévue : <strong><?= $e($endDate->format('d/m/Y à H\hi')) ?></strong></p><p class="text-secondary mb-0">Les administrateurs gardent toujours l’accès. <?= ($state['access'] ?? 'block_recipients') === 'allow_recipients' ? 'Les destinataires peuvent consulter leur calendrier ; le reste du site est en maintenance.' : 'L’accès des destinataires à leur calendrier est bloqué pendant l’intervention.' ?></p></div><div class="text-center rounded-4 p-3" style="min-width:190px;background:#fff5f2"><div class="small text-secondary">Temps restant</div><strong class="fs-4 text-danger" id="admin-maintenance-countdown" data-ends="<?= (int) $state['ends_at'] ?>">Calcul…</strong></div></div></section>

    <section class="form-card mb-4"><h2 class="h5">Publier une mise à jour</h2><p class="text-secondary">Les messages ajoutés ici apparaissent sur la page de maintenance des visiteurs.</p><form method="post" action="<?= $e($url('/administration/maintenance?onglet=active')) ?>" class="row g-3"><input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="action" value="add_update"><div class="col-12"><label class="form-label" for="maintenance-update">Avancement de l’intervention</label><textarea class="form-control" id="maintenance-update" name="update" rows="3" maxlength="500" required placeholder="Ex. La mise à jour est installée, nous vérifions maintenant le site."></textarea></div><div class="col-12"><button class="btn btn-love" type="submit">Afficher la mise à jour aux visiteurs</button></div></form></section>

    <section class="form-card"><div class="d-flex flex-wrap justify-content-between align-items-center gap-3"><div><h2 class="h5 mb-1">Terminer la maintenance</h2><p class="text-secondary mb-0">Le site redevient accessible immédiatement. Les visiteurs sont redirigés vers leur page précédente.</p></div><form method="post" action="<?= $e($url('/administration/maintenance?onglet=active')) ?>" onsubmit="return window.confirm('Terminer la maintenance maintenant ? Le site redeviendra accessible aux visiteurs.')"><input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="action" value="stop"><button class="btn btn-success" type="submit">Terminer la maintenance</button></form></div></section>
    <script>
      (() => {
        const node = document.getElementById('admin-maintenance-countdown');
        if (!node) return;
        const end = Number(node.dataset.ends);
        const draw = () => {
          const seconds = Math.max(0, end - Math.floor(Date.now() / 1000));
          const days = Math.floor(seconds / 86400);
          const hours = Math.floor(seconds % 86400 / 3600);
          const minutes = Math.floor(seconds % 3600 / 60);
          const rest = seconds % 60;
          node.textContent = `${days ? `${days} j ` : ''}${String(hours).padStart(2, '0')} h ${String(minutes).padStart(2, '0')} min ${String(rest).padStart(2, '0')} s`;
        };
        draw(); window.setInterval(draw, 1000);
      })();
    </script>
    <?php if (!empty($state['updates'])): ?><section class="form-card mt-4"><h2 class="h5">Mises à jour publiées</h2><ol class="mb-0"><?php foreach (array_reverse($state['updates']) as $update): ?><li class="mb-2"><?= $e($update['message'] ?? '') ?> <span class="small text-secondary">· <?= $e($update['at'] ?? '') ?></span></li><?php endforeach ?></ol></section><?php endif ?>
  <?php else: ?>
    <section class="form-card"><p class="eyebrow">Tout fonctionne</p><h2 class="h4">Aucune maintenance en cours</h2><p class="text-secondary mb-0">Tu peux programmer une intervention dans l’onglet « Créer une maintenance ». Le site reste accessible jusqu’à son lancement.</p><a class="btn btn-love mt-3" href="<?= $e($url('/administration/maintenance?onglet=create')) ?>">Créer une maintenance</a></section>
  <?php endif ?>
<?php else: ?>
  <section class="form-card"><p class="eyebrow">Planification</p><h2 class="h4">Créer une maintenance</h2><p class="text-secondary">Les visiteurs verront l’heure de reprise, la raison et le compte à rebours. La fin prévue réactive le site automatiquement, même si tu ne reviens pas sur cette page.</p>
    <?php if (!empty($state['active'])): ?><div class="alert alert-warning">Une maintenance est déjà en cours. Termine-la avant d’en planifier une nouvelle.</div><?php else: ?>
    <form method="post" action="<?= $e($url('/administration/maintenance?onglet=active')) ?>" class="row g-3"><input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="action" value="start">
      <div class="col-md-6"><label class="form-label" for="maintenance-ends">Heure de fin prévue</label><input class="form-control" type="datetime-local" id="maintenance-ends" name="ends_at" required><div class="form-text">Fuseau horaire : Europe/Paris. Le site reprend automatiquement à cette heure.</div></div>
      <div class="col-12"><label class="form-label" for="maintenance-reason">Raison de la maintenance</label><textarea class="form-control" id="maintenance-reason" name="reason" rows="3" maxlength="500" required placeholder="Ex. Installation d’une mise à jour et vérifications du site"></textarea></div>
      <fieldset class="col-12"><legend class="form-label">Accès des destinataires à leur calendrier</legend><p class="form-text">Les administrateurs gardent toujours l’accès au site. Les autres pages restent en maintenance.</p><div class="form-check mb-2"><input class="form-check-input" type="radio" name="access" id="maintenance-block-recipients" value="block_recipients" checked required><label class="form-check-label" for="maintenance-block-recipients">Bloquer aussi l’accès aux calendriers des destinataires</label></div><div class="form-check"><input class="form-check-input" type="radio" name="access" id="maintenance-allow-recipients" value="allow_recipients"><label class="form-check-label" for="maintenance-allow-recipients">Laisser les destinataires consulter leur calendrier</label></div></fieldset>
      <div class="col-12"><button class="btn btn-love btn-lg" type="submit" onclick="return window.confirm('Lancer maintenant la maintenance ? Les visiteurs seront dirigés vers la page d’information.')">Lancer la maintenance</button></div>
    </form><?php endif ?>
  </section>
<?php endif ?>
